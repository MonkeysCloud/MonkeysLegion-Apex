<?php

declare(strict_types=1);

namespace MonkeysLegion\Apex\Testing\Evaluation;

use Closure;
use InvalidArgumentException;
use MonkeysLegion\Apex\DTO\Response;
use MonkeysLegion\Apex\DTO\Usage;
use MonkeysLegion\Apex\Enum\FinishReason;
use UnexpectedValueException;

final readonly class EvaluationRunner
{
    /** @param (Closure(EvaluationCase, Response): bool)|null $judge Explicitly supplied; no default model or provider. */
    public function __construct(private ?Closure $judge = null) {}

    /**
     * @param list<EvaluationCase> $dataset Cases in report order.
     * @param array<array-key, string|Response> $recordings Recorded responses keyed by case ID.
     */
    public function run(array $dataset, #[\SensitiveParameter] array $recordings): EvaluationReport
    {
        if ($dataset === [] || !array_is_list($dataset)) {
            throw new InvalidArgumentException('Evaluation dataset must be a non-empty list.');
        }

        $seen = [];
        foreach ($dataset as $case) {
            if (!$case instanceof EvaluationCase || isset($seen[$case->id])) {
                throw new InvalidArgumentException('Evaluation dataset must contain cases with unique IDs.');
            }
            $seen[$case->id] = true;
        }
        foreach ($recordings as $id => $response) {
            if (!isset($seen[$id]) || (!is_string($response) && !$response instanceof Response)) {
                throw new InvalidArgumentException('Each recording must be text or an Apex Response for a known case.');
            }
        }

        $results = [];
        foreach ($dataset as $case) {
            $checks = $this->evaluate($case, $recordings[$case->id] ?? null);
            $results[] = [
                'id' => $case->id,
                'passed' => !in_array(false, array_column($checks, 'passed'), true),
                'checks' => $checks,
            ];
        }

        return new EvaluationReport($results);
    }

    /** @return list<array{name: string, passed: bool, reason: ?string}> */
    private function evaluate(EvaluationCase $case, #[\SensitiveParameter] string|Response|null $recording): array
    {
        if ($recording === null) {
            return [['name' => 'recording', 'passed' => false, 'reason' => 'missing_recording']];
        }

        $response = is_string($recording)
            ? new Response($recording, FinishReason::Stop, new Usage(0, 0))
            : $recording;
        $checks = [];
        foreach ($case->assertions as $name => $assertion) {
            $checks[] = self::check($name, $assertion($response));
        }
        if ($case->rubric !== null) {
            $checks[] = $this->judge === null
                ? ['name' => 'judge', 'passed' => false, 'reason' => 'missing_judge']
                : self::check('judge', ($this->judge)($case, $response));
        }

        return $checks;
    }

    /** @return array{name: string, passed: bool, reason: ?string} */
    private static function check(string $name, mixed $verdict): array
    {
        if (!is_bool($verdict)) {
            throw new UnexpectedValueException('Evaluation assertions and judges must return a boolean.');
        }

        return ['name' => $name, 'passed' => $verdict, 'reason' => $verdict ? null : 'rejected'];
    }
}
