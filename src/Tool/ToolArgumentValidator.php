<?php

declare(strict_types=1);

namespace MonkeysLegion\Apex\Tool;

/** @internal Validates the JSON Schema subset emitted by ToolRegistry. */
final class ToolArgumentValidator
{
    public static function accepts(array $arguments, array $schema): bool
    {
        $properties = $schema['properties'];
        foreach ($schema['required'] as $name) {
            if (!array_key_exists($name, $arguments)) {
                return false;
            }
        }
        foreach ($arguments as $name => $value) {
            if (!isset($properties[$name])) {
                return false;
            }
            $rule = $properties[$name];
            $valid = match ($rule['type']) {
                'string' => is_string($value),
                'integer' => is_int($value),
                'number' => (is_int($value) || is_float($value)) && is_finite($value),
                'boolean' => is_bool($value),
                'array' => is_array($value) && array_is_list($value),
                default => false,
            };
            $valid = $valid || ($value === null && ($rule['nullable'] ?? false) === true);
            if (!$valid || (isset($rule['enum']) && !in_array($value, $rule['enum'], true))) {
                return false;
            }
            if ((is_int($value) || is_float($value))
                && ((isset($rule['minimum']) && $value < $rule['minimum'])
                    || (isset($rule['maximum']) && $value > $rule['maximum']))) {
                return false;
            }
        }
        return true;
    }
}
