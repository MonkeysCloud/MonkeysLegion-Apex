<?php

declare(strict_types=1);

namespace MonkeysLegion\Apex\Tests;

use MonkeysLegion\Apex\Agent\Agent;
use MonkeysLegion\Apex\Agent\Orchestration\ParallelOrchestrator;
use MonkeysLegion\Apex\AI;
use MonkeysLegion\Apex\Cost\{CostTracker, PricingRegistry};
use MonkeysLegion\Apex\DTO\Cost;
use MonkeysLegion\Apex\DTO\Response;
use MonkeysLegion\Apex\DTO\ToolCall;
use MonkeysLegion\Apex\DTO\Usage;
use MonkeysLegion\Apex\Enum\FinishReason;
use MonkeysLegion\Apex\Exception\AIException;
use MonkeysLegion\Apex\Internal\ForkResultChannel;
use MonkeysLegion\Apex\Memory\ConversationMemory;
use MonkeysLegion\Apex\Testing\FakeProvider;
use MonkeysLegion\Apex\Tool\Attribute\Tool;
use MonkeysLegion\Apex\Tool\ToolExecutor;
use MonkeysLegion\Apex\Tool\ToolRegistry;
use PHPUnit\Framework\TestCase;

final class ForkResultIpcTest extends TestCase
{
    protected function setUp(): void
    {
        if (!ForkResultChannel::available()) {
            self::markTestSkipped('Fork IPC requires PCNTL, POSIX and stream socket pairs');
        }
    }

    public function testToolResultsPreserveArrayKeysScalarTypesAndErrors(): void
    {
        $value = ['nested' => [null, true, 8.0, PHP_INT_MAX, 'é'], 4 => 'sparse', '01' => 'key'];
        $results = $this->executor()->executeAll([
            new ToolCall('one', 'returnValue', ['value' => $value]),
            new ToolCall('two', 'missing'),
            new ToolCall('three', 'returnValue', ['value' => null]),
        ]);

        self::assertSame(['one', 'two', 'three'], array_column($results, 'toolCallId'));
        self::assertSame([true, false, true], array_column($results, 'success'));
        self::assertSame($value, $results[0]->output);
        self::assertSame('Unknown tool: missing', $results[1]->error);
        self::assertNull($results[2]->output);
    }

    public function testUnsupportedToolValuesAreReportedWithoutAffectingOtherResults(): void
    {
        $deep = null;
        for ($i = 0; $i < 64; $i++) {
            $deep = [$deep];
        }
        $values = [
            new \stdClass(), INF, "\xFF", $deep,
            str_repeat('x', ForkResultChannel::MAX_BYTES),
            str_repeat("\n", intdiv(ForkResultChannel::MAX_BYTES, 2)),
            'ok',
        ];
        $calls = [];
        foreach ($values as $i => $value) {
            $calls[] = new ToolCall((string) $i, 'returnValue', ['value' => $value]);
        }

        $results = $this->executor()->executeAll($calls);
        foreach (['stdClass', 'float', 'UTF-8', 'nesting limit', 'byte limit', 'byte limit'] as $i => $message) {
            self::assertFalse($results[$i]->success);
            self::assertNull($results[$i]->output);
            self::assertStringContainsString($message, $results[$i]->error ?? '');
        }
        self::assertSame('ok', $results[6]->output);
    }

    public function testToolTimeoutDoesNotWaitForTheWorkerOrLoseTheNextResult(): void
    {
        $results = $this->executor(0.2)->executeAll([
            new ToolCall('slow', 'slow'),
            new ToolCall('fast', 'returnValue', ['value' => 'ok']),
        ]);

        self::assertFalse($results[0]->success);
        self::assertStringContainsString('timed out', $results[0]->error ?? '');
        self::assertSame('ok', $results[1]->output);
    }

    public function testAgentResponseAndMemoryAreReturnedWithoutRepeatingExecution(): void
    {
        $large = str_repeat('payload ', 75_000);
        $timestamp = new \DateTimeImmutable('2026-12-23 12:34:56.123456', new \DateTimeZone('America/New_York'));
        $expected = new Response(
            content: $large,
            finishReason: FinishReason::Length,
            usage: new Usage(17, 29),
            toolCalls: [],
            reasoning: 'reason',
            model: 'm',
            provider: 'p',
            latencyMs: 14.0,
            cost: new Cost(0.0000000123, 0.0000314159, 'cost-model', $timestamp, ['source' => 'test']),
            metadata: ['nested' => [4 => true], 'float' => 0.0],
        );
        $first = FakeProvider::create()->respondWith($expected);
        $second = FakeProvider::create()->respondWith('second');
        $a = new Agent('a', 'role', new AI($first), memory: new ConversationMemory());
        $b = new Agent('b', 'role', new AI($second));

        $results = (new ParallelOrchestrator())->run([$a, $b], 'task');

        self::assertSame(['a', 'b'], array_column($results, 'agent'));
        $response = $results[0]['response'];
        self::assertEquals($expected, $response);
        self::assertSame([], $response->toolCalls);
        self::assertSame($expected->metadata, $response->metadata);
        self::assertSame($timestamp->format('U.u e'), $response->cost?->timestamp->format('U.u e'));
        self::assertSame($expected->cost?->inputCost, $response->cost?->inputCost);
        self::assertSame('second', $results[1]['response']->content);
        self::assertNull($results[1]['response']->toolCalls);
        self::assertSame(['task', $large], array_column($a->memory()->messages(), 'content'));
        self::assertSame(['task', 'second'], array_column($b->memory()->messages(), 'content'));
        self::assertSame(0, $first->calledTimes());
        self::assertSame(0, $second->calledTimes());
    }

    public function testForkedAgentsAppendOnlyNewCostsToTheirSharedTracker(): void
    {
        $pricing = new PricingRegistry();
        $pricing->register('billed-model', 2.0, 8.0);
        $tracker = new CostTracker($pricing);
        $existing = $tracker->record('billed-model', new Usage(5, 1), ['source' => 'parent']);
        $first = FakeProvider::create()->respondWith(new Response(
            'first', FinishReason::Stop, new Usage(100, 50), model: 'billed-model',
        ));
        $second = FakeProvider::create()->respondWith(new Response(
            'second', FinishReason::Stop, new Usage(200, 25), model: 'billed-model',
        ));
        $ai = new AI($first, costTracker: $tracker);
        $agents = [new Agent('a', 'role', $ai), new Agent('b', 'role', new AI($second, costTracker: $tracker))];

        $results = (new ParallelOrchestrator())->run($agents, 'task');

        self::assertSame(['a', 'b'], array_column($results, 'agent'));
        self::assertCount(3, $ai->costs()->all());
        self::assertSame($existing, $tracker->all()[0]);
        self::assertEqualsWithDelta(0.0006, $tracker->all()[1]->total, 1e-10);
        self::assertEqualsWithDelta(0.0006, $tracker->all()[2]->total, 1e-10);
        self::assertSame(3, $ai->stats()->summary['count']);
        self::assertEqualsWithDelta($existing->total + 0.0012, $ai->stats()->summary['total'], 1e-10);
        self::assertSame(0, $first->calledTimes());
        self::assertSame(0, $second->calledTimes());
    }

    public function testAgentResponsePreservesPendingToolCalls(): void
    {
        $call = new ToolCall('call-id', 'unknown', ['nested' => [false, 1.0]]);
        $response = new Response('pending', FinishReason::ToolCall, new Usage(5, 2), toolCalls: [$call]);
        $fake = FakeProvider::create();
        // Keep responding with tool calls until AI::generate reaches its step limit.
        for ($i = 0; $i <= 10; $i++) {
            $fake->respondWith($response);
        }
        $a = new Agent('pending', 'role', new AI($fake));
        $b = new Agent('other', 'role', new AI(FakeProvider::create()->respondWith('ok')));

        $results = (new ParallelOrchestrator())->run([$a, $b], 'task');

        self::assertSame(FinishReason::ToolCall, $results[0]['response']->finishReason);
        self::assertSame($call->toArray(), $results[0]['response']->toolCalls[0]->toArray());
    }

    public function testAgentsSharingMemoryRunSequentially(): void
    {
        $memory = new ConversationMemory();
        $fake = FakeProvider::create()->respondWith('first')->respondWith('second');
        $ai = new AI($fake);
        $a = new Agent('a', 'role', $ai, memory: $memory);
        $b = new Agent('b', 'role', $ai, memory: $memory);

        $results = (new ParallelOrchestrator())->run([$a, $b], 'task');

        self::assertSame(['first', 'second'], array_column(array_column($results, 'response'), 'content'));
        self::assertSame(['task', 'first', 'task', 'second'], array_column($memory->messages(), 'content'));
        self::assertSame(2, $fake->calledTimes());
    }

    public function testUnsupportedAgentResponseIsReportedWithoutParentRetry(): void
    {
        $fake = FakeProvider::create()->respondWith(new Response(
            'unsupported', FinishReason::Stop, new Usage(0, 0), metadata: ['object' => new \stdClass()],
        ));
        $a = new Agent('unsupported', 'role', new AI($fake));
        $b = new Agent('other', 'role', new AI(FakeProvider::create()->respondWith('ok')));

        try {
            (new ParallelOrchestrator())->run([$a, $b], 'task');
            self::fail('Expected an AIException for unsupported response metadata');
        } catch (AIException $e) {
            self::assertStringContainsString('Parallel agent unsupported failed', $e->getMessage());
            self::assertStringContainsString('stdClass', $e->getMessage());
            self::assertSame([], $a->memory()->messages());
            self::assertSame(0, $fake->calledTimes());
        }
    }

    private function executor(float $timeout = 30.0): ToolExecutor
    {
        $registry = new ToolRegistry();
        $registry->register([new class {
            #[Tool]
            public function returnValue(mixed $value): mixed
            {
                return $value;
            }

            #[Tool]
            public function slow(): string
            {
                sleep(3);
                return 'too late';
            }
        }]);
        return new ToolExecutor($registry, $timeout);
    }
}
