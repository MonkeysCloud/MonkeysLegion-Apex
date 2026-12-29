<?php

declare(strict_types=1);

namespace MonkeysLegion\Apex\Tests;

use MonkeysLegion\Apex\DTO\GuardResult;
use MonkeysLegion\Apex\Guard\Action\WarnAction;
use MonkeysLegion\Apex\Middleware\Impl\TelemetryMiddleware;
use MonkeysLegion\Apex\Middleware\MiddlewareContext;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class DiagnosticLoggingTest extends TestCase
{
    public function testTelemetryLogsFailureMetadataWithoutExceptionContents(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error')->with('AI request failed', $this->callback(
            static fn (array $context): bool => array_keys($context) === ['model', 'latency_ms', 'exception']
                && $context['model'] === 'fixture-model' && $context['exception'] === \RuntimeException::class,
        ));
        $exception = new \RuntimeException('Fixture exception with customer data');
        try {
            (new TelemetryMiddleware($logger))->handle(new MiddlewareContext([], 'fixture-model', []),
                static fn () => throw $exception);
            $this->fail('Expected the original failure to propagate.');
        } catch (\RuntimeException $actual) {
            $this->assertSame($exception, $actual);
        }
    }

    public function testGuardLogsCountsWithoutMatchedContent(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning')->with('Guard warning', [
            'validator' => 'fixture', 'violation_count' => 1,
        ]);
        $result = new GuardResult(false, 'customer data', violations: ['match' => 'customer data'], validator: 'fixture');
        $this->assertSame($result, (new WarnAction($logger))->execute($result));
    }
}
