<?php

declare(strict_types=1);

namespace MonkeysLegion\Apex\Tests;

use MonkeysLegion\Apex\AI;
use MonkeysLegion\Apex\Agent\Agent;
use MonkeysLegion\Apex\DTO\Response;
use MonkeysLegion\Apex\DTO\ToolCall;
use MonkeysLegion\Apex\DTO\Usage;
use MonkeysLegion\Apex\Enum\FinishReason;
use MonkeysLegion\Apex\Testing\FakeProvider;
use MonkeysLegion\Apex\Tool\Attribute\Tool;
use PHPUnit\Framework\TestCase;

final class AgentToolScopeTest extends TestCase
{
    public function testAgentsSharingAiOnlyRunTheirOwnTools(): void
    {
        $tool = new class {
            public int $calls = 0;

            #[Tool]
            public function lookup(): string
            {
                ++$this->calls;
                return 'catalog record';
            }
        };
        $request = new Response('', FinishReason::ToolCall, new Usage(0, 0),
            toolCalls: [new ToolCall('lookup-1', 'lookup')], model: 'fixture', provider: 'fake');
        $provider = FakeProvider::create()
            ->respondWith($request)->respondWith('done')
            ->respondWith($request)->respondWith('no catalog access');
        $ai = new AI($provider);

        (new Agent('catalog', 'Catalog lookup', $ai, tools: [$tool]))->run('Find a product');
        (new Agent('guest', 'Guest assistant', $ai))->run('Find a product');

        self::assertSame(1, $tool->calls);
        $calls = $provider->getCalls();
        self::assertSame('catalog record', $calls[1]['messages'][3]->content);
        self::assertArrayNotHasKey('tools', $calls[2]['options']);
        self::assertSame('Tool execution failed.', $calls[3]['messages'][3]->content);
    }
}
