<?php

declare(strict_types=1);

namespace MonkeysLegion\Apex\Tests;

use MonkeysLegion\Apex\Cost\BudgetManager;
use MonkeysLegion\Apex\Cost\CostTracker;
use MonkeysLegion\Apex\Cost\PricingRegistry;
use MonkeysLegion\Apex\DTO\Message;
use MonkeysLegion\Apex\DTO\Response;
use MonkeysLegion\Apex\DTO\Usage;
use MonkeysLegion\Apex\Enum\FinishReason;
use MonkeysLegion\Apex\Exception\BudgetExceededException;
use MonkeysLegion\Apex\Exception\ProviderException;
use MonkeysLegion\Apex\Exception\TimeoutException;
use MonkeysLegion\Apex\Middleware\Impl\CostBudgetMiddleware;
use MonkeysLegion\Apex\Middleware\MiddlewareContext;
use MonkeysLegion\Apex\Router\FallbackChain;
use MonkeysLegion\Apex\Router\ProviderCircuitBreaker;
use MonkeysLegion\Apex\Testing\FakeProvider;
use PHPUnit\Framework\TestCase;

final class Phase4C3BudgetResilienceTest extends TestCase
{
    public function testMultiScopeChargeIsAtomicAndDeduplicated(): void
    {
        $budgets = new BudgetManager();
        $budgets->setBudget('tenant:1', 10.0);
        $budgets->setBudget('user:1', 2.0);
        $usage = new Usage(1_000_000, 0);

        self::assertSame(2.0, $budgets->chargeScopes(['tenant:1', 'user:1', 'tenant:1', 'unknown'], 'gpt-4.1', $usage));
        self::assertSame(2.0, $budgets->spent('tenant:1'));
        self::assertSame(2.0, $budgets->spent('user:1'));
        self::assertNull($budgets->remaining('unknown'));

        try {
            $budgets->chargeScopes(['tenant:1', 'user:1'], 'gpt-4.1', $usage);
            self::fail('Expected strict charge to reject the overrun');
        } catch (BudgetExceededException $error) {
            self::assertSame('user:1', $error->context['scope']);
            self::assertSame(4.0, $error->spent);
        }
        self::assertSame(2.0, $budgets->spent('tenant:1'));
        self::assertSame(2.0, $budgets->spent('user:1'));
    }

    public function testMiddlewareRecordsOverrunOnceAtServingModelPriceThenBlocksNewCalls(): void
    {
        $pricing = new PricingRegistry();
        $tracker = new CostTracker($pricing);
        $budgets = new BudgetManager($pricing);
        $budgets->setBudget('tenant:1', 20.0);
        $budgets->setBudget('user:1', 1.0);
        $middleware = new CostBudgetMiddleware(
            $tracker,
            maxBudget: 100.0,
            budgets: $budgets,
            resolveScopes: static fn (MiddlewareContext $context): array => ['tenant:1', 'user:1', 'tenant:1'],
        );
        $response = new Response('ok', FinishReason::Stop, new Usage(1_000_000, 0), model: 'gpt-4.1');
        $primary = FakeProvider::create()->failWith(new ProviderException('busy', 'fake', 503));
        $backup = FakeProvider::create()->respondWith($response);
        $chain = FallbackChain::create(new ProviderCircuitBreaker())
            ->add($primary, 'claude-opus-4')
            ->add($backup, 'gpt-4.1');
        $context = new MiddlewareContext([Message::user('hi')], 'claude-opus-4', []);
        $chat = static fn (MiddlewareContext $ctx): Response => $chain->execute($ctx->messages, $ctx->options)['response'];

        self::assertSame($response, $middleware->handle($context, $chat));
        self::assertSame(2.0, $budgets->spent('tenant:1'));
        self::assertSame(2.0, $budgets->spent('user:1'));
        self::assertSame(0.0, $budgets->remaining('user:1'));
        self::assertSame(2.0, $context->metadata['cost_total']);
        self::assertSame(98.0, $context->metadata['cost_remaining']);
        self::assertCount(1, $tracker->all());

        try {
            $middleware->handle($context, $chat);
            self::fail('Expected preflight to reject the exhausted user scope');
        } catch (BudgetExceededException $error) {
            self::assertSame('user:1', $error->context['scope']);
        }
        self::assertSame(1, $primary->calledTimes());
        self::assertSame(1, $backup->calledTimes());
    }

    public function testCircuitSkipsOpenProviderAndRecoversAfterCooldown(): void
    {
        $now = 0.0;
        $breaker = new ProviderCircuitBreaker(2, 10.0, static function () use (&$now): float { return $now; });
        $primary = FakeProvider::create()
            ->failWith(new ProviderException('busy', 'fake', 503))
            ->failWith(new ProviderException('limited', 'fake', 429))
            ->failWith(new TimeoutException(1.0))
            ->respondWith('recovered')->respondWith('closed');
        $shared = FakeProvider::create();
        $backup = FakeProvider::create();
        $chain = FallbackChain::create($breaker)->add($primary, 'primary')->add($backup, 'backup', 'backup-endpoint');
        $sameProviderChain = FallbackChain::create($breaker)->add($shared, 'other-model');

        self::assertSame('backup', $chain->execute([])['model']);
        self::assertSame('backup', $chain->execute([], ['model' => 'ignored', 'temperature' => 0.5])['model']);
        self::assertSame(['model' => 'backup', 'temperature' => 0.5], $backup->lastCall()['options']);
        self::assertSame('backup', $chain->execute([])['model']);
        self::assertSame(2, $primary->calledTimes());
        try {
            $sameProviderChain->execute([]);
            self::fail('Expected another model on the same provider circuit to be skipped');
        } catch (ProviderException $error) {
            self::assertSame([['provider' => 'fake', 'model' => 'other-model', 'outcome' => 'circuit_unavailable']], $error->context['attempts']);
        }
        self::assertSame(0, $shared->calledTimes());

        $now = 10.0;
        self::assertSame('backup', $chain->execute([])['model']); // Probe fails and reopens.
        self::assertSame(3, $primary->calledTimes());
        $now = 19.999;
        self::assertSame('backup', $chain->execute([])['model']);
        self::assertSame(3, $primary->calledTimes());
        $now = 20.0;
        self::assertSame('recovered', $chain->execute([])['response']->content);
        self::assertSame('closed', $chain->execute([])['response']->content);
        self::assertSame(5, $primary->calledTimes());
    }

    public function testCircuitPermitsOnlyOneHalfOpenProbe(): void
    {
        $now = 0.0;
        $breaker = new ProviderCircuitBreaker(1, 5.0, static function () use (&$now): float { return $now; });
        $error = new TimeoutException(1.0);
        try {
            $breaker->attempt('endpoint', static fn () => throw $error);
            self::fail('Expected timeout');
        } catch (TimeoutException $caught) {
            self::assertSame($error, $caught);
        }
        $now = 5.0;
        $fake = FakeProvider::create()->respondWith('probe');
        $fiber = new \Fiber(static fn () => $breaker->attempt('endpoint', static function () use ($fake): Response {
            \Fiber::suspend();
            return $fake->chat([]);
        }));
        $fiber->start();
        self::assertNull($breaker->attempt('endpoint', static fn () => $fake->chat([])));
        self::assertSame(0, $fake->calledTimes());
        $fiber->resume();
        self::assertSame('probe', $fiber->getReturn()->content);
        self::assertNotNull($breaker->attempt('endpoint', static fn () => $fake->chat([])));
    }

    public function testResilientFallbackPropagatesNonTransientErrorsAndPreservesLegacyMode(): void
    {
        $denied = new ProviderException('denied', 'fake', 403);
        $bug = new \LogicException('bug');
        $primary = FakeProvider::create()->failWith($denied)->failWith($bug)->respondWith('ok');
        $backup = FakeProvider::create()->respondWith('legacy fallback');
        $resilient = FallbackChain::create(new ProviderCircuitBreaker(failureThreshold: 1))->add($primary, 'primary')->add($backup, 'backup');

        foreach ([$denied, $bug] as $expected) {
            try {
                $resilient->execute([]);
                self::fail('Expected error to propagate');
            } catch (ProviderException|\LogicException $error) {
                self::assertSame($expected, $error);
            }
        }
        self::assertSame('ok', $resilient->execute([])['response']->content);
        self::assertSame(0, $backup->calledTimes());
        $legacy = FallbackChain::create()->add(FakeProvider::create()->failWith($denied), 'primary')->add($backup, 'backup');
        self::assertSame('legacy fallback', $legacy->execute([])['response']->content);
    }

    public function testExhaustedChainReportsFailuresWithoutCopyingTheirMessages(): void
    {
        $error = new ProviderException('sensitive detail', 'fake', 500);
        $chain = FallbackChain::create(new ProviderCircuitBreaker())->add(FakeProvider::create()->failWith($error), 'primary');
        try {
            $chain->execute([]);
            self::fail('Expected aggregate provider error');
        } catch (ProviderException $aggregate) {
            self::assertSame('fallback_chain', $aggregate->providerName);
            self::assertSame($error, $aggregate->getPrevious());
            self::assertStringNotContainsString('sensitive detail', $aggregate->getMessage());
            self::assertSame([[
                'provider' => 'fake', 'model' => 'primary', 'outcome' => 'transient_failure', 'status' => 500,
            ]], $aggregate->context['attempts']);
        }
    }
}
