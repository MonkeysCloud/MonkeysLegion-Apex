<?php

declare(strict_types=1);

namespace MonkeysLegion\Apex\Schema;

use MonkeysLegion\Apex\Exception\SchemaValidationException;

/** @internal Supported inline schema keywords shared by the DTO prompt and validator. */
final class DtoConstraints
{
    private const ANNOTATIONS = ['title', 'description', 'format', 'example', 'examples', 'default'];
    private const BOUNDS = [
        'string' => ['minLength', 'maxLength'],
        'array' => ['minItems', 'maxItems'],
        'integer' => ['minimum', 'maximum'],
        'number' => ['minimum', 'maximum'],
    ];
    public const KEYWORDS = [...self::ANNOTATIONS, 'minLength', 'maxLength', 'minItems', 'maxItems',
        'minimum', 'maximum', 'pattern', 'enum'];

    /** @return array<string, mixed> */
    public static function metadata(array $metadata, string $type, string $path): array
    {
        $schema = [];
        foreach (self::ANNOTATIONS as $key) {
            if (array_key_exists($key, $metadata)) {
                $schema[$key] = $metadata[$key];
            }
        }
        foreach (['minLength', 'maxLength', 'minItems', 'maxItems', 'minimum', 'maximum', 'pattern', 'enum'] as $key) {
            if (!array_key_exists($key, $metadata)) {
                continue;
            }
            $value = $metadata[$key];
            $valid = match ($key) {
                'pattern' => $type === 'string' && is_string($value) && !str_contains($value, "\x01")
                    && @preg_match(self::regex($value), '') !== false,
                'enum' => in_array($type, ['string', 'integer', 'number', 'boolean'], true)
                    && is_array($value) && array_is_list($value) && $value !== []
                    && array_all($value, static fn (mixed $item): bool => match ($type) {
                        'string' => is_string($item),
                        'integer' => is_int($item),
                        'number' => (is_int($item) || is_float($item)) && is_finite((float) $item),
                        'boolean' => is_bool($item),
                    }),
                default => in_array($key, self::BOUNDS[$type] ?? [], true)
                    && (in_array($type, ['integer', 'number'], true)
                        ? (is_int($value) || is_float($value)) && is_finite((float) $value)
                        : is_int($value) && $value >= 0),
            };
            if (!$valid) {
                throw new \InvalidArgumentException("{$path}: invalid {$key} for {$type}");
            }
            $schema[$key] = $value;
        }
        if (isset(self::BOUNDS[$type])) {
            [$min, $max] = self::BOUNDS[$type];
            if (isset($schema[$min], $schema[$max]) && $schema[$min] > $schema[$max]) {
                throw new \InvalidArgumentException("{$path}: {$min} must not exceed {$max}");
            }
        }
        return $schema;
    }

    public static function validate(mixed $value, array $schema, string $path): void
    {
        foreach ($schema as $keyword => $limit) {
            $valid = match ($keyword) {
                'minLength' => mb_strlen($value, 'UTF-8') >= $limit,
                'maxLength' => mb_strlen($value, 'UTF-8') <= $limit,
                'minItems' => count($value) >= $limit,
                'maxItems' => count($value) <= $limit,
                'minimum' => $value >= $limit,
                'maximum' => $value <= $limit,
                'pattern' => preg_match(self::regex($limit), $value) === 1,
                'enum' => in_array($value, $limit, true) || ($schema['type'] === 'number'
                    && array_any($limit, static fn (int|float $item): bool => $item == $value)),
                default => true,
            };
            if (!$valid) {
                $error = "{$path}: failed {$keyword} constraint";
                throw new SchemaValidationException($error, errors: [$error]);
            }
        }
    }

    private static function regex(string $pattern): string
    {
        return "\x01{$pattern}\x01u";
    }
}
