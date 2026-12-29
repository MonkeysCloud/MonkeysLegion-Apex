<?php

declare(strict_types=1);

namespace MonkeysLegion\Apex\Tests;

use MonkeysLegion\Apex\Cost\{CostTracker, PricingRegistry};
use MonkeysLegion\Apex\DTO\{Response, Usage};
use MonkeysLegion\Apex\Enum\FinishReason;
use MonkeysLegion\Apex\Guard\DiagnosticScrubber;
use MonkeysLegion\Apex\Guard\Validator\PIIDetectorValidator;
use MonkeysLegion\Apex\Middleware\Impl\TelemetryMiddleware;
use MonkeysLegion\Apex\Middleware\MiddlewareContext;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class Phase4C2DiagnosticScrubbingTest extends TestCase
{
    public function testConfiguredCostScrubbingLeavesNumbersAndMasksSensitiveMetadata(): void
    {
        $pricing = new PricingRegistry();
        $scrubber = new DiagnosticScrubber(new PIIDetectorValidator(entities: ['email'], mask: '$0'));
        $tracker = new CostTracker($pricing, $scrubber);
        $usage = new Usage(1_000_000, 10);
        $cost = $tracker->record('claude-opus-4', $usage, ['owner' => 'person@example.test',
            'nested' => ['apiKey' => 'secret fixture', 'count' => 5, 'opaque' => new \stdClass()]]);
        self::assertSame(['owner' => '$0',
            'nested' => ['apiKey' => '[REDACTED]', 'count' => 5, 'opaque' => '[REDACTED]']], $cost->metadata);
        self::assertSame((new CostTracker($pricing))->record('claude-opus-4', $usage)->total, $cost->total);
        self::assertSame($cost, $tracker->all()[0]);
    }

    public function testTelemetryUsesOnlyScrubbedLabelsWithoutChangingTheResponse(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('info')->with('AI request completed', self::callback(
            static fn (array $data): bool => $data['model'] === 'model:[REDACTED]'
                && $data['provider'] === '[REDACTED]' && $data['tokens_total'] === 3,
        ));
        $response = new Response('original response', FinishReason::Stop, new Usage(1, 2), provider: 'person@example.test');
        $context = new MiddlewareContext([], 'model:person@example.test', []);
        self::assertSame($response, (new TelemetryMiddleware($logger, new DiagnosticScrubber()))
            ->handle($context, static fn () => $response));
        self::assertSame('model:[REDACTED]', $context->metadata['telemetry']['model']);
        self::assertSame('model:person@example.test', $context->model);
    }
}
