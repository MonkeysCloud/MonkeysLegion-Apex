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

namespace MonkeysLegion\Apex\Agent\Orchestration;

use MonkeysLegion\Apex\Agent\Agent;
use MonkeysLegion\Apex\DTO\Cost;
use MonkeysLegion\Apex\DTO\Message;
use MonkeysLegion\Apex\DTO\Response;
use MonkeysLegion\Apex\DTO\ToolCall;
use MonkeysLegion\Apex\DTO\Usage;
use MonkeysLegion\Apex\Enum\FinishReason;
use MonkeysLegion\Apex\Exception\AIException;
use MonkeysLegion\Apex\Internal\ForkResultChannel;
use MonkeysLegion\Apex\Memory\ConversationMemory;
use MonkeysLegion\Apex\Memory\SlidingWindowMemory;

/**
 * Parallel orchestration — all agents receive the same input.
 *
 * Uses forked workers with replayable in-memory conversation state. Other
 * memory backends and tool approval policies run sequentially on the caller.
 * Worker or IPC failures are reported without re-running the agent.
 */
final class ParallelOrchestrator implements OrchestratorInterface
{
    private const float IPC_TIMEOUT_SECONDS = 30.0;

    /**
     * @param list<Agent> $agents
     * @return list<array{agent: string, response: Response}>
     */
    public function run(array $agents, string $task, array $options = []): array
    {
        if (!($options['parallel'] ?? true) || count($agents) < 2 || !ForkResultChannel::available()) {
            return $this->runSequentialFallback($agents, $task);
        }

        $seen = [];
        foreach ($agents as $agent) {
            $memory = $agent->memory();
            $id = spl_object_id($memory);
            if ((!($memory instanceof SlidingWindowMemory) && !($memory instanceof ConversationMemory))
                || isset($seen[$id]) || $agent->hasToolPolicy()) {
                return $this->runSequentialFallback($agents, $task);
            }
            $seen[$id] = true;
        }

        return $this->runForked($agents, $task);
    }

    /**
     * Fork-based parallel execution.
     *
     * @param list<Agent> $agents
     * @return list<array{agent: string, response: Response}>
     */
    private function runForked(array $agents, string $task): array
    {
        $results = [];
        $worker = static function (Agent $agent) use ($task): array {
            $tracker = $agent->costTracker();
            $offset = count($tracker?->all() ?? []);
            $response = $agent->run($task);

            return [
                'response' => self::packResponse($response),
                'costs' => array_map(self::packCost(...), array_slice($tracker?->all() ?? [], $offset)),
            ];
        };
        foreach (ForkResultChannel::map($agents, $worker, self::IPC_TIMEOUT_SECONDS) as $index => $data) {
            $agent = $agents[$index];
            if ($data === null) {
                $response = $agent->run($task);
            } else {
                try {
                    if ($data instanceof \RuntimeException) {
                        throw $data;
                    }
                    if (!is_array($data['response'] ?? null) || !is_array($data['costs'] ?? null)
                        || !array_is_list($data['costs'])) {
                        throw new \RuntimeException('Invalid agent IPC result');
                    }
                    $response = self::unpackResponse($data['response']);
                    $costs = array_map(static fn(mixed $cost): Cost => self::unpackCost($cost)
                        ?? throw new \RuntimeException('Missing agent IPC cost'), $data['costs']);
                } catch (\RuntimeException $e) {
                    throw new AIException("Parallel agent {$agent->name} failed: {$e->getMessage()}", previous: $e);
                }
                $tracker = $agent->costTracker();
                foreach ($costs as $cost) {
                    $tracker?->appendRecordedCost($cost);
                }
                $agent->memory()->add(Message::user($task));
                $agent->memory()->add(Message::assistant($response->content));
            }
            $results[] = ['agent' => $agent->name, 'response' => $response];
        }
        return $results;
    }

    private static function packResponse(Response $response): array
    {
        if ($response->toolCalls !== null && !array_is_list($response->toolCalls)) {
            throw new \RuntimeException('Unsupported worker IPC result: tool calls must be a list');
        }

        return [
            'content' => $response->content,
            'finish_reason' => $response->finishReason->value,
            'prompt_tokens' => $response->usage->promptTokens,
            'completion_tokens' => $response->usage->completionTokens,
            'tool_calls' => $response->toolCalls === null ? null : array_map(
                static fn(ToolCall $call): array => $call->toArray(),
                $response->toolCalls,
            ),
            'reasoning' => $response->reasoning,
            'model' => $response->model,
            'provider' => $response->provider,
            'latency_ms' => $response->latencyMs,
            'cost' => $response->cost === null ? null : self::packCost($response->cost),
            'metadata' => $response->metadata,
        ];
    }

    private static function unpackResponse(array $data): Response
    {
        $reason = is_string($data['finish_reason'] ?? null) ? FinishReason::tryFrom($data['finish_reason']) : null;
        if (count($data) !== 11 || !is_string($data['content'] ?? null) || $reason === null
            || !is_int($data['prompt_tokens'] ?? null) || !is_int($data['completion_tokens'] ?? null)
            || !is_int($data['prompt_tokens'] + $data['completion_tokens'])
            || !array_key_exists('tool_calls', $data) || !array_key_exists('cost', $data)
            || !array_key_exists('reasoning', $data) || ($data['reasoning'] !== null && !is_string($data['reasoning']))
            || !is_string($data['model'] ?? null) || !is_string($data['provider'] ?? null)
            || !is_float($data['latency_ms'] ?? null) || !is_array($data['metadata'] ?? null)) {
            throw new \RuntimeException('Invalid agent IPC response');
        }

        $calls = null;
        if ($data['tool_calls'] !== null) {
            if (!is_array($data['tool_calls']) || !array_is_list($data['tool_calls'])) {
                throw new \RuntimeException('Invalid agent IPC tool calls');
            }
            $calls = [];
            foreach ($data['tool_calls'] as $call) {
                if (!is_array($call) || count($call) !== 3 || !is_string($call['id'] ?? null)
                    || !is_string($call['name'] ?? null) || !is_array($call['arguments'] ?? null)) {
                    throw new \RuntimeException('Invalid agent IPC tool call');
                }
                $calls[] = new ToolCall($call['id'], $call['name'], $call['arguments']);
            }
        }

        return new Response(
            content: $data['content'],
            finishReason: $reason,
            usage: new Usage($data['prompt_tokens'], $data['completion_tokens']),
            toolCalls: $calls,
            reasoning: $data['reasoning'],
            model: $data['model'],
            provider: $data['provider'],
            latencyMs: $data['latency_ms'],
            cost: self::unpackCost($data['cost']),
            metadata: $data['metadata'],
        );
    }

    private static function packCost(Cost $cost): array
    {
        return [
            'input' => $cost->inputCost,
            'output' => $cost->outputCost,
            'model' => $cost->model,
            'timestamp' => $cost->timestamp->format('U.u'),
            'timezone' => $cost->timestamp->getTimezone()->getName(),
            'metadata' => $cost->metadata,
        ];
    }

    private static function unpackCost(mixed $data): ?Cost
    {
        if ($data === null) {
            return null;
        }
        if (!is_array($data) || count($data) !== 6 || !is_float($data['input'] ?? null)
            || !is_float($data['output'] ?? null) || !is_string($data['model'] ?? null)
            || !is_string($data['timestamp'] ?? null) || !is_string($data['timezone'] ?? null)
            || !is_array($data['metadata'] ?? null)) {
            throw new \RuntimeException('Invalid agent IPC cost');
        }

        try {
            $timestamp = \DateTimeImmutable::createFromFormat('U.u', $data['timestamp']);
            if ($timestamp === false || $timestamp->format('U.u') !== $data['timestamp']) {
                throw new \RuntimeException('Invalid agent IPC cost timestamp');
            }
            $timestamp = $timestamp->setTimezone(new \DateTimeZone($data['timezone']));
        } catch (\ValueError | \DateException $e) {
            throw new \RuntimeException('Invalid agent IPC cost timestamp', previous: $e);
        }

        return new Cost($data['input'], $data['output'], $data['model'], $timestamp, $data['metadata']);
    }

    /**
     * Sequential fallback when pcntl is not available.
     *
     * @param list<Agent> $agents
     * @return list<array{agent: string, response: Response}>
     */
    private function runSequentialFallback(array $agents, string $task): array
    {
        $results = [];
        foreach ($agents as $agent) {
            $response  = $agent->run($task);
            $results[] = ['agent' => $agent->name, 'response' => $response];
        }
        return $results;
    }
}
