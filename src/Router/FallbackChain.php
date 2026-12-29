<?php

declare(strict_types=1);

/**
 * MonkeysLegion Apex
 *
 * @package   MonkeysLegion\Apex
 * @author    MonkeysCloud <jorge@monkeys.cloud>
 * @license   MIT
 *
 * @requires  PHP 8.4
 */

namespace MonkeysLegion\Apex\Router;

use MonkeysLegion\Apex\Contract\ProviderInterface;
use MonkeysLegion\Apex\DTO\Message;
use MonkeysLegion\Apex\Exception\ProviderException;
use MonkeysLegion\Apex\Exception\TimeoutException;

/**
 * Fallback chain — tries providers in order until one succeeds.
 */
final class FallbackChain
{
    /** @var list<array{provider: ProviderInterface, model: string, circuitKey: ?string}> */
    private array $chain = [];

    public function __construct(private readonly ?ProviderCircuitBreaker $breaker = null) {}

    public static function create(?ProviderCircuitBreaker $breaker = null): self
    {
        return new self($breaker);
    }

    /**
     * Add a provider/model pair. Circuits share state by provider name unless given a separate key.
     */
    public function add(ProviderInterface $provider, string $model, ?string $circuitKey = null): self
    {
        $this->chain[] = ['provider' => $provider, 'model' => $model, 'circuitKey' => $circuitKey];
        return $this;
    }

    /**
     * Execute the chain — returns first successful response.
     *
     * @param list<Message>        $messages
     * @param array<string, mixed> $options
     * @return array{response: \MonkeysLegion\Apex\DTO\Response, provider: string, model: string}
     * @throws ProviderException When all providers fail.
     */
    public function execute(array $messages, array $options = []): array
    {
        if ($this->breaker !== null) {
            return $this->executeResilient($messages, $options, $this->breaker);
        }

        $errors = [];

        foreach ($this->chain as ['provider' => $provider, 'model' => $model]) {
            try {
                $opts = array_merge($options, ['model' => $model]);
                $response = $provider->chat($messages, $opts);

                return [
                    'response' => $response,
                    'provider' => $provider->name(),
                    'model'    => $model,
                ];
            } catch (\Throwable $e) {
                $errors[] = "{$provider->name()}/{$model}: {$e->getMessage()}";
                continue;
            }
        }

        throw new ProviderException(
            'All providers in fallback chain failed: ' . implode('; ', $errors),
            'fallback_chain',
        );
    }

    /**
     * @param list<Message> $messages
     * @param array<string, mixed> $options
     * @return array{response: \MonkeysLegion\Apex\DTO\Response, provider: string, model: string}
     */
    private function executeResilient(array $messages, array $options, ProviderCircuitBreaker $breaker): array
    {
        $attempts = [];
        $lastError = null;

        foreach ($this->chain as ['provider' => $provider, 'model' => $model, 'circuitKey' => $circuitKey]) {
            $name = $provider->name();
            $opts = array_replace($options, ['model' => $model]);
            try {
                $response = $breaker->attempt($circuitKey ?? $name, fn () => $provider->chat($messages, $opts));
            } catch (ProviderException|TimeoutException $error) {
                if (!ProviderCircuitBreaker::isTransient($error)) {
                    throw $error;
                }
                $lastError = $error;
                $attempts[] = [
                    'provider' => $name, 'model' => $model, 'outcome' => 'transient_failure',
                    'status' => $error instanceof ProviderException ? $error->httpStatus : null,
                ];
                continue;
            }

            if ($response !== null) {
                return ['response' => $response, 'provider' => $name, 'model' => $model];
            }
            $attempts[] = ['provider' => $name, 'model' => $model, 'outcome' => 'circuit_unavailable'];
        }

        throw new ProviderException(
            'No provider in the fallback chain was available or succeeded',
            'fallback_chain',
            context: ['attempts' => $attempts],
            previous: $lastError,
        );
    }

    /**
     * Get chain length.
     */
    public function count(): int
    {
        return count($this->chain);
    }
}
