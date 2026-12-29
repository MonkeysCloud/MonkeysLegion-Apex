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

namespace MonkeysLegion\Apex\Tool;

use MonkeysLegion\Apex\DTO\ToolCall;
use MonkeysLegion\Apex\DTO\ToolResult;
use MonkeysLegion\Apex\Exception\ToolExecutionException;
use MonkeysLegion\Apex\Internal\ForkResultChannel;

/**
 * Executes tool calls against registered tool objects.
 */
final class ToolExecutor
{
    /** @var array<string, list<array{name: string, hasDefault: bool, default: mixed}>> */
    private array $paramCache = [];

    public function __construct(
        private readonly ToolRegistry $registry,
        private readonly float $timeout = 30.0,
        private readonly ?ToolPolicy $policy = null,
    ) {}

    /**
     * Execute a single tool call.
     */
    public function execute(ToolCall $toolCall): ToolResult
    {
        $tool = $this->registry->get($toolCall->name);
        if ($tool === null) {
            return new ToolResult(
                toolCallId: $toolCall->id,
                output: null,
                success: false,
                error: "Unknown tool: {$toolCall->name}",
            );
        }

        try {
            $method = $tool['method'];
            if ($this->policy !== null) {
                if ($this->policy->decision($toolCall->name) === ToolDecision::Deny) {
                    return new ToolResult($toolCall->id, null, false, 'Tool denied by policy.');
                }
                if (!ToolArgumentValidator::accepts($toolCall->arguments, $this->registry->argumentSchema($toolCall->name))) {
                    return new ToolResult($toolCall->id, null, false, 'Tool arguments do not match the schema.');
                }
            }
            $args = $this->resolveArguments($method, $toolCall->arguments);
            if ($this->policy !== null) {
                try {
                    $approved = $this->policy->approves($toolCall);
                } catch (\Throwable) {
                    $approved = false;
                }
                if (!$approved) {
                    return new ToolResult($toolCall->id, null, false, 'Tool confirmation was not granted.');
                }
            }
            $output = $method->invokeArgs($tool['object'], $args);

            return new ToolResult(
                toolCallId: $toolCall->id,
                output: $output,
                success: true,
            );
        } catch (\Throwable $e) {
            return new ToolResult(
                toolCallId: $toolCall->id,
                output: null,
                success: false,
                error: $e->getMessage(),
            );
        }
    }

    /**
     * Execute multiple tool calls.
     *
     * Forked execution requires PCNTL, POSIX and stream socket pairs. Forked
     * results are limited to arrays and JSON scalars within the IPC limits;
     * unsupported outputs return a failed ToolResult without a retry.
     *
     * @param list<ToolCall> $toolCalls
     * @return list<ToolResult>
     */
    public function executeAll(array $toolCalls): array
    {
        // Keep policy-bound calls on the caller thread so reviewers can use
        // application state and approval is never requested in a fork.
        if ($this->policy === null && count($toolCalls) > 1 && ForkResultChannel::available()) {
            return $this->executeParallel($toolCalls);
        }

        return array_map(fn(ToolCall $tc) => $this->execute($tc), $toolCalls);
    }

    /**
     * Execute tool calls in parallel using pcntl_fork.
     *
     * @param list<ToolCall> $toolCalls
     * @return list<ToolResult>
     */
    private function executeParallel(array $toolCalls): array
    {
        $results = [];
        $worker = function (ToolCall $call): array {
            $result = $this->execute($call);
            return ['output' => $result->output, 'success' => $result->success, 'error' => $result->error];
        };

        foreach (ForkResultChannel::map($toolCalls, $worker, $this->timeout) as $index => $data) {
            $call = $toolCalls[$index];
            if ($data === null) {
                $results[] = $this->execute($call);
            } elseif (is_array($data) && count($data) === 3 && array_key_exists('output', $data)
                && is_bool($data['success'] ?? null) && array_key_exists('error', $data)
                && ($data['error'] === null || is_string($data['error']))) {
                $results[] = new ToolResult($call->id, $data['output'], $data['success'], $data['error']);
            } else {
                $results[] = new ToolResult(
                    toolCallId: $call->id,
                    output: null,
                    success: false,
                    error: $data instanceof \RuntimeException ? $data->getMessage() : 'Invalid tool IPC result',
                );
            }
        }
        return $results;
    }

    /**
     * Resolve method arguments from tool call arguments.
     * Uses cached parameter metadata to avoid repeated reflection.
     *
     * @param array<string, mixed> $arguments
     * @return list<mixed>
     */
    private function resolveArguments(\ReflectionMethod $method, array $arguments): array
    {
        $cacheKey = $method->getDeclaringClass()->getName() . '::' . $method->getName();

        if (!isset($this->paramCache[$cacheKey])) {
            $params = [];
            foreach ($method->getParameters() as $param) {
                $params[] = [
                    'name'       => $param->getName(),
                    'hasDefault' => $param->isDefaultValueAvailable(),
                    'default'    => $param->isDefaultValueAvailable() ? $param->getDefaultValue() : null,
                ];
            }
            $this->paramCache[$cacheKey] = $params;
        }

        $resolved = [];
        foreach ($this->paramCache[$cacheKey] as $paramInfo) {
            $name = $paramInfo['name'];
            if (array_key_exists($name, $arguments)) {
                $resolved[] = $arguments[$name];
            } elseif ($paramInfo['hasDefault']) {
                $resolved[] = $paramInfo['default'];
            } else {
                throw new ToolExecutionException(
                    $method->getName(),
                    "Missing argument: {$name}",
                );
            }
        }

        return $resolved;
    }
}
