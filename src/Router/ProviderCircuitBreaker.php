<?php

declare(strict_types=1);

namespace MonkeysLegion\Apex\Router;

use MonkeysLegion\Apex\DTO\Response;
use MonkeysLegion\Apex\Exception\ProviderException;
use MonkeysLegion\Apex\Exception\TimeoutException;

/** An in-memory, per-key circuit breaker for synchronous provider chat calls. */
final class ProviderCircuitBreaker
{
    /** @var array<string, int> */
    private array $failures = [];
    /** @var array<string, float> */
    private array $retryAt = [];
    /** @var array<string, true> */
    private array $probing = [];
    /** @var array<string, int> Invalidates outcomes from calls predating a trip. */
    private array $generation = [];
    /** @var \Closure(): float Monotonic seconds. */
    private readonly \Closure $clock;

    /** @param (callable(): float)|null $clock Monotonic seconds. */
    public function __construct(
        private readonly int $failureThreshold = 3,
        private readonly float $cooldownSeconds = 30.0,
        ?callable $clock = null,
    ) {
        if ($failureThreshold < 1 || !is_finite($cooldownSeconds) || $cooldownSeconds <= 0.0) {
            throw new \InvalidArgumentException('Circuit breaker needs a positive threshold and finite positive cooldown.');
        }
        $this->clock = $clock === null ? static fn (): float => hrtime(true) / 1e9 : $clock(...);
    }

    /**
     * Run a provider call; return null if open or a half-open probe is in flight.
     * Successful calls reset the circuit. Non-transient failures leave it unchanged.
     *
     * @param callable(): Response $chat
     */
    public function attempt(string $key, callable $chat): ?Response
    {
        $probe = isset($this->retryAt[$key]);
        if ($probe) {
            if (isset($this->probing[$key]) || ($this->clock)() < $this->retryAt[$key]) {
                return null;
            }
            $this->probing[$key] = true;
        }
        $generation = $this->generation[$key] ?? 0;

        try {
            $response = $chat();
            if (($this->generation[$key] ?? 0) === $generation) {
                unset($this->failures[$key], $this->retryAt[$key]);
            }
            return $response;
        } catch (ProviderException|TimeoutException $error) {
            if (($this->generation[$key] ?? 0) === $generation && self::isTransient($error)) {
                $failures = ($this->failures[$key] ?? 0) + 1;
                if ($probe || $failures >= $this->failureThreshold) {
                    $this->retryAt[$key] = ($this->clock)() + $this->cooldownSeconds;
                    $this->generation[$key] = $generation + 1;
                    unset($this->failures[$key]);
                } else {
                    $this->failures[$key] = $failures;
                }
            }
            throw $error;
        } finally {
            if ($probe) {
                unset($this->probing[$key]);
            }
        }
    }

    public static function isTransient(ProviderException|TimeoutException $error): bool
    {
        if ($error instanceof TimeoutException) {
            return true;
        }

        $status = $error->httpStatus;
        return in_array($status, [0, 408, 429], true) || ($status >= 500 && $status <= 599);
    }
}
