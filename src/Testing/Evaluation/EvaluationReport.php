<?php

declare(strict_types=1);

namespace MonkeysLegion\Apex\Testing\Evaluation;

final readonly class EvaluationReport
{
    public int $failedCount;
    public int $passedCount;

    /**
     * @internal Created by EvaluationRunner.
     * @param list<array{id: string, passed: bool, checks: list<array{name: string, passed: bool, reason: ?string}>}> $cases
     */
    public function __construct(public array $cases)
    {
        $this->failedCount = count(array_filter($cases, static fn (array $case): bool => !$case['passed']));
        $this->passedCount = count($cases) - $this->failedCount;
    }

    public function passed(): bool
    {
        return $this->failedCount === 0;
    }

    /** @return array<string, mixed> A stable summary without prompts, response text, or timestamps. */
    public function toArray(): array
    {
        return [
            'passed' => $this->passed(),
            'passed_count' => $this->passedCount,
            'failed_count' => $this->failedCount,
            'cases' => $this->cases,
        ];
    }
}
