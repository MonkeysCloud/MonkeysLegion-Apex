<?php

declare(strict_types=1);

namespace MonkeysLegion\Apex\Testing\Evaluation;

use Closure;
use InvalidArgumentException;
use MonkeysLegion\Apex\DTO\Response;

final class Assertions
{
    /** @return Closure(Response): bool */
    public static function exact(string $expected): Closure
    {
        return static fn (Response $actual): bool => $actual->content === $expected;
    }

    /** @return Closure(Response): bool */
    public static function contains(string $needle): Closure
    {
        if ($needle === '') {
            throw new InvalidArgumentException('Evaluation substring must not be empty.');
        }

        return static fn (Response $actual): bool => str_contains($actual->content, $needle);
    }
}
