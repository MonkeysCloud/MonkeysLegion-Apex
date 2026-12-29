<?php

declare(strict_types=1);

namespace MonkeysLegion\Apex\Testing\Evaluation;

use Closure;
use InvalidArgumentException;
use MonkeysLegion\Apex\DTO\Response;

final readonly class EvaluationCase
{
    /**
     * @param array<string, Closure(Response): bool> $assertions Named checks, run in declaration order.
     */
    public function __construct(
        public string $id,
        public string $input,
        public array $assertions = [],
        public ?string $rubric = null,
    ) {
        if (trim($id) === '') {
            throw new InvalidArgumentException('Evaluation case ID must not be blank.');
        }
        if ($rubric !== null && trim($rubric) === '') {
            throw new InvalidArgumentException('Evaluation rubric must not be blank.');
        }
        if ($assertions === [] && $rubric === null) {
            throw new InvalidArgumentException('Evaluation case needs at least one assertion or a judge rubric.');
        }
        foreach ($assertions as $name => $assertion) {
            if (!is_string($name) || trim($name) === '' || in_array($name, ['recording', 'judge'], true)
                || !$assertion instanceof Closure) {
                throw new InvalidArgumentException('Assertions must be closures with non-blank, non-reserved names.');
            }
        }
    }
}
