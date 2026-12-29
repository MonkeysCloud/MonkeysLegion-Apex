<?php

declare(strict_types=1);

namespace MonkeysLegion\Apex\Tests;

use MonkeysLegion\Apex\AI;
use MonkeysLegion\Apex\Agent\Agent;
use MonkeysLegion\Apex\Agent\Orchestration\ParallelOrchestrator;
use MonkeysLegion\Apex\DTO\{Response, ToolCall, Usage};
use MonkeysLegion\Apex\Enum\FinishReason;
use MonkeysLegion\Apex\Pipeline\PipelineContext;
use MonkeysLegion\Apex\Pipeline\Step\HumanInLoopStep;
use MonkeysLegion\Apex\Testing\FakeProvider;
use MonkeysLegion\Apex\Tool\Attribute\{Tool, ToolParam};
use MonkeysLegion\Apex\Tool\{ToolDecision, ToolExecutor, ToolPolicy, ToolRegistry};
use PHPUnit\Framework\TestCase;

final class ToolPolicyTest extends TestCase
{
    public function testValidatesBeforeReviewAndExecutesOnlyAuthorizedCalls(): void
    {
        $reviews = [];
        $review = new HumanInLoopStep(static function (PipelineContext $context) use (&$reviews): bool {
            $call = $context->get('tool_call');
            $reviews[] = $call->id;
            return $call->id === 'approved';
        });
        [$registry, $fixture] = $this->fixture();
        $executor = new ToolExecutor($registry, policy: new ToolPolicy([
            'lookup' => ToolDecision::Allow,
            'record' => ToolDecision::Confirm,
        ], $review));
        $results = $executor->executeAll([
            new ToolCall('lookup', 'lookup'),
            new ToolCall('unlisted', 'unlisted'),
            new ToolCall('type', 'record', ['count' => '2']),
            new ToolCall('bounds', 'record', ['count' => 12]),
            new ToolCall('enum', 'record', ['count' => 2, 'kind' => 'invalid']),
            new ToolCall('extra', 'record', ['count' => 2, 'extra' => true]),
            new ToolCall('missing', 'record'),
            new ToolCall('declined', 'record', ['count' => 2]),
            new ToolCall('approved', 'record', ['count' => 2, 'kind' => 'draft']),
        ]);
        self::assertSame([true, false, false, false, false, false, false, false, true], array_column($results, 'success'));
        self::assertSame(['declined', 'approved'], $reviews);
        self::assertSame([[2, 'draft']], $fixture->writes);
    }

    public function testNullableArgumentsReachAllowedAndConfirmedTools(): void
    {
        $registry = new ToolRegistry();
        $registry->register([new class {
            #[Tool]
            public function nullable(?string $value): string { return $value ?? 'explicit null'; }

            #[Tool]
            public function strict(string $value): string { return $value; }
        }]);
        $call = new ToolCall('nullable', 'nullable', ['value' => null]);
        $reviews = 0;
        $review = new HumanInLoopStep(static function (PipelineContext $context) use (&$reviews): bool {
            ++$reviews;
            self::assertSame(['value' => null], $context->get('tool_call')->arguments);
            return true;
        });

        foreach ([ToolDecision::Allow, ToolDecision::Confirm] as $decision) {
            $executor = new ToolExecutor($registry, policy: new ToolPolicy([
                'nullable' => $decision, 'strict' => ToolDecision::Confirm,
            ], $review));
            self::assertSame('explicit null', $executor->execute($call)->output);
            self::assertFalse($executor->execute(new ToolCall('wrong', 'nullable', ['value' => 42]))->success);
            self::assertFalse($executor->execute(new ToolCall('missing', 'nullable'))->success);
            self::assertFalse($executor->execute(new ToolCall('strict', 'strict', ['value' => null]))->success);
        }
        self::assertSame(1, $reviews);
        self::assertSame(['type' => 'string'], $registry->compile()[0]['function']['parameters']['properties']['value']);
    }

    public function testMissingOrFailingConfirmationFailsClosed(): void
    {
        [$registry, $fixture] = $this->fixture();
        foreach ([null, new HumanInLoopStep(), new HumanInLoopStep(static fn () => 'edited'),
            new HumanInLoopStep(static fn () => throw new \RuntimeException('private diagnostic'))] as $review) {
            $executor = new ToolExecutor($registry, policy: new ToolPolicy(['record' => ToolDecision::Confirm], $review));
            $result = $executor->execute(new ToolCall('record', 'record', ['count' => 2]));
            self::assertFalse($result->success);
            self::assertSame('Tool confirmation was not granted.', $result->error);
        }
        self::assertSame([], $fixture->writes);
    }

    public function testAgentsKeepPoliciesLocalAndReviewInCallerDuringOrchestration(): void
    {
        [, $fixture] = $this->fixture();
        $response = new Response('', FinishReason::ToolCall, new Usage(0, 0),
            toolCalls: [new ToolCall('record', 'record', ['count' => 2])]);
        $provider = FakeProvider::create()->respondWith($response)->respondWith('done')
            ->respondWith($response)->respondWith('denied');
        $ai = new AI($provider);
        $reviews = 0;
        $approval = new HumanInLoopStep(static function () use (&$reviews): bool {
            ++$reviews;
            return true;
        });
        (new ParallelOrchestrator())->run([
            new Agent('tenant-a', 'Recorder', $ai, tools: [$fixture],
                toolPolicy: new ToolPolicy(['record' => ToolDecision::Confirm], $approval)),
            new Agent('tenant-b', 'Reader', $ai, tools: [$fixture], toolPolicy: new ToolPolicy([])),
        ], 'Review a draft');

        self::assertSame(1, $reviews);
        self::assertSame([[2, 'draft']], $fixture->writes);
        $calls = $provider->getCalls();
        self::assertSame(['record'], array_column(array_column($calls[0]['options']['tools'], 'function'), 'name'));
        self::assertArrayNotHasKey('tools', $calls[2]['options']);
    }

    private function fixture(): array
    {
        $fixture = new class {
            public array $writes = [];

            #[Tool]
            public function lookup(): string { return 'draft'; }

            #[Tool]
            public function unlisted(): string { return 'unlisted'; }

            #[Tool]
            public function record(#[ToolParam(min: 1, max: 10)] int $count,
                #[ToolParam(enum: ['draft'])] string $kind = 'draft'): string
            {
                $this->writes[] = [$count, $kind];
                return 'recorded';
            }
        };
        $registry = new ToolRegistry();
        $registry->register([$fixture]);
        return [$registry, $fixture];
    }
}
