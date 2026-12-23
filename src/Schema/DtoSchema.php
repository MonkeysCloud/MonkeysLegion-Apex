<?php

declare(strict_types=1);

namespace MonkeysLegion\Apex\Schema;

use MonkeysLegion\Apex\Exception\SchemaValidationException;
use MonkeysLegion\Apex\Schema\Attribute\ArrayOf;
use MonkeysLegion\Apex\Schema\Attribute\Constrain;
use MonkeysLegion\Apex\Schema\Attribute\Description;
use MonkeysLegion\Apex\Schema\Attribute\Example;
use MonkeysLegion\Apex\Schema\Attribute\Optional;

/**
 * Compiles an opt-in constructor DTO to a prompt schema and a matching hydrator.
 *
 * @template T of object
 */
final class DtoSchema
{
    /**
     * @param array<string, mixed> $schema
     * @param \Closure(mixed, string): T $hydrate
     */
    private function __construct(
        private readonly array $schema,
        private readonly \Closure $hydrate,
    ) {}

    /**
     * @template U of object
     * @param class-string<U> $class
     * @param array<string, mixed> $openApiSchema Inline Schema Object, not a document or reference.
     * @return self<U>
     * @throws \InvalidArgumentException For unsupported DTOs or metadata.
     */
    public static function forClass(string $class, array $openApiSchema = []): self
    {
        [$schema, $hydrate] = self::objectPlan($class, $openApiSchema, '$', []);
        return new self($schema, $hydrate);
    }

    /** @return array<string, mixed> */
    public function toJsonSchema(): array
    {
        return $this->schema;
    }

    /** @return T */
    public function fromJson(string $json): object
    {
        // Keep JSON objects and lists distinct, including {} vs. [].
        return ($this->hydrate)(json_decode($json, false, 512, JSON_THROW_ON_ERROR), '$');
    }

    private static function objectPlan(string $class, array $metadata, string $path, array $parents): array
    {
        if (!class_exists($class)) {
            throw new \InvalidArgumentException("{$path}: expected a concrete DTO, got {$class}");
        }
        $ref = new \ReflectionClass($class);
        $class = $ref->getName();
        $constructor = $ref->getConstructor();
        if (!$ref->isInstantiable() || $ref->isInternal() || $ref->isSubclassOf(Schema::class) || $constructor === null) {
            throw new \InvalidArgumentException("{$path}: expected a concrete DTO with a public constructor, got {$class}");
        }
        if (isset($parents[$class])) {
            throw new \InvalidArgumentException("{$path}: recursive DTOs are not supported");
        }
        $parents[$class] = true;

        self::checkMetadata($metadata, ['properties', 'required', 'additionalProperties'], $path);
        if (array_key_exists('additionalProperties', $metadata) && $metadata['additionalProperties'] !== false) {
            throw new \InvalidArgumentException("{$path}: DTOs do not support additionalProperties");
        }
        $overrides = array_key_exists('properties', $metadata) ? $metadata['properties'] : [];
        if ($overrides instanceof \stdClass) {
            $overrides = get_object_vars($overrides);
        }
        $required = array_key_exists('required', $metadata) ? $metadata['required'] : [];
        if (!is_array($overrides) || !is_array($required) || !array_is_list($required)) {
            throw new \InvalidArgumentException("{$path}: invalid OpenAPI properties or required list");
        }

        $properties = $fields = [];
        foreach ($constructor->getParameters() as $parameter) {
            $name = $parameter->getName();
            $field = "{$path}.{$name}";
            $type = $parameter->getType();
            if (!$type instanceof \ReflectionNamedType || $parameter->isVariadic() || $parameter->isPassedByReference()) {
                throw new \InvalidArgumentException("{$field}: expected a named, non-variadic, by-value parameter");
            }
            $metadataForField = array_key_exists($name, $overrides) ? $overrides[$name] : [];
            if ($metadataForField instanceof \stdClass) {
                $metadataForField = get_object_vars($metadataForField);
            }
            if (!is_array($metadataForField)) {
                throw new \InvalidArgumentException("{$field}: expected an inline OpenAPI Schema Object");
            }

            // Apex attributes are targeted at properties, including promoted properties.
            $property = $parameter->isPromoted() ? $parameter->getDeclaringClass()?->getProperty($name) : null;
            $optional = self::attribute($property, Optional::class) !== null;
            $canOmit = $parameter->isDefaultValueAvailable() || $type->allowsNull();
            if ($optional && !$canOmit) {
                throw new \InvalidArgumentException("{$field}: Optional requires a PHP default or nullable type");
            }
            if (!$canOmit && !in_array($name, $required, true)) {
                $required[] = $name;
            }
            $apex = self::attribute($property, Constrain::class)?->toSchema() ?? [];
            if ($description = self::attribute($property, Description::class)) {
                $apex['description'] = $description->text;
            }
            if ($example = self::attribute($property, Example::class)) {
                $apex['examples'] = $example->values;
            }
            $typeName = $type->getName();
            if ($typeName === 'self') {
                $typeName = $constructor->getDeclaringClass()->getName();
            } elseif ($typeName === 'parent') {
                $parent = $constructor->getDeclaringClass()->getParentClass();
                if ($parent === false) {
                    throw new \InvalidArgumentException("{$field}: cannot resolve the parent type");
                }
                $typeName = $parent->getName();
            }
            [$properties[$name], $read] = self::valuePlan(
                $typeName,
                $type->allowsNull(),
                self::attribute($property, ArrayOf::class)?->type,
                array_replace($metadataForField, $apex),
                $field,
                $parents,
            );
            $fields[$name] = [$read, $parameter->isDefaultValueAvailable()];
        }
        foreach ([...array_keys($overrides), ...$required] as $field) {
            if (!is_string($field) || !isset($fields[$field])) {
                throw new \InvalidArgumentException("{$path}: OpenAPI names must match DTO constructor parameters");
            }
        }
        $required = array_values(array_unique($required));

        $schema = [
            'type' => 'object',
            'properties' => $properties === [] ? new \stdClass() : $properties,
            'required' => $required,
            'additionalProperties' => false,
        ];
        $hydrate = static function (mixed $value, string $at) use ($class, $fields, $required): object {
            if (!$value instanceof \stdClass) {
                self::invalid($at, 'expected a JSON object');
            }
            $data = get_object_vars($value);
            if (array_diff_key($data, $fields) !== []) {
                self::invalid($at, 'unexpected properties');
            }
            foreach ($required as $name) {
                if (!array_key_exists($name, $data)) {
                    self::invalid("{$at}.{$name}", 'required field is missing');
                }
            }
            $args = [];
            foreach ($fields as $name => [$read, $hasDefault]) {
                if (array_key_exists($name, $data)) {
                    $args[$name] = $read($data[$name], "{$at}.{$name}");
                } elseif (!$hasDefault) {
                    $args[$name] = null;
                }
            }

            // Invoke the real constructor with named arguments (preserves PHP defaults).
            return new $class(...$args);
        };
        self::checkType($metadata, 'object', false, $path);
        return [$schema + DtoConstraints::metadata($metadata, 'object', $path), $hydrate];
    }

    private static function valuePlan(
        string $phpType,
        bool $nullable,
        ?string $itemType,
        array $metadata,
        string $path,
        array $parents,
    ): array {
        $type = match ($phpType) {
            'string' => 'string',
            'int' => 'integer',
            'float' => 'number',
            'bool' => 'boolean',
            'array' => 'array',
            default => null,
        };
        $schema = [];
        $convert = static fn (mixed $value, string $at): mixed => $value;
        $structural = [];
        if ($itemType !== null && $type !== 'array') {
            throw new \InvalidArgumentException("{$path}: ArrayOf requires an array parameter");
        }
        if ($type === 'array') {
            $structural = ['items'];
            if ($itemType === null && array_key_exists('items', $metadata)) {
                throw new \InvalidArgumentException("{$path}: OpenAPI items require an Apex ArrayOf type");
            }
            if ($itemType !== null) {
                $items = array_key_exists('items', $metadata) ? $metadata['items'] : [];
                if ($items instanceof \stdClass) {
                    $items = get_object_vars($items);
                }
                if (!is_array($items)) {
                    throw new \InvalidArgumentException("{$path}: expected inline OpenAPI items");
                }
                [$schema['items'], $readItem] = self::valuePlan($itemType, false, null, $items, "{$path}[]", $parents);
                $convert = static function (array $value, string $at) use ($readItem): array {
                    $result = [];
                    foreach ($value as $index => $item) {
                        $result[] = $readItem($item, "{$at}[{$index}]");
                    }
                    return $result;
                };
            }
        } elseif (enum_exists($phpType)) {
            $enum = new \ReflectionEnum($phpType);
            $type = $enum->getBackingType()?->getName() === 'int' ? 'integer' : 'string';
            $cases = [];
            foreach ($phpType::cases() as $case) {
                $cases[$case instanceof \BackedEnum ? $case->value : $case->name] = $case;
            }
            // Array keys can coerce numeric strings; encode the wire values from the enum itself.
            $allowed = array_map(static fn (\UnitEnum $case) => $case instanceof \BackedEnum ? $case->value : $case->name, array_values($cases));
            if (isset($metadata['enum']) && (!is_array($metadata['enum']) || array_filter(
                $metadata['enum'], static fn (mixed $value): bool => !in_array($value, $allowed, true),
            ) !== [])) {
                throw new \InvalidArgumentException("{$path}: enum metadata must use values from {$phpType}");
            }
            $schema['enum'] = $metadata['enum'] ?? $allowed;
            $convert = static fn (string|int $value, string $at): \UnitEnum => $cases[$value];
        } elseif ($type === null) {
            self::checkType($metadata, 'object', $nullable, $path);
            unset($metadata['type'], $metadata['nullable']);
            [$schema, $convert] = self::objectPlan($phpType, $metadata, $path, $parents);
            return self::nullablePlan($schema, $convert, $nullable);
        }

        self::checkMetadata($metadata, $structural, $path);
        self::checkType($metadata, $type, $nullable, $path);
        $schema = ['type' => $type] + $schema + DtoConstraints::metadata($metadata, $type, $path);
        $read = static function (mixed $value, string $at) use ($type, $convert, $schema): mixed {
            $valid = match ($type) {
                'string' => is_string($value),
                'integer' => is_int($value),
                'number' => (is_int($value) || is_float($value)) && is_finite((float) $value),
                'boolean' => is_bool($value),
                'array' => is_array($value),
            };
            if (!$valid) {
                self::invalid($at, "expected {$type}");
            }
            DtoConstraints::validate($value, $schema, $at);
            return $convert($type === 'number' ? (float) $value : $value, $at);
        };
        return self::nullablePlan($schema, $read, $nullable);
    }

    private static function nullablePlan(array $schema, \Closure $read, bool $nullable): array
    {
        return $nullable ? [
            ['anyOf' => [$schema, ['type' => 'null']]],
            static fn (mixed $value, string $at): mixed => $value === null ? null : $read($value, $at),
        ] : [$schema, $read];
    }

    private static function checkMetadata(array $metadata, array $structural, string $path): void
    {
        foreach (array_keys($metadata) as $key) {
            if (!in_array($key, [...$structural, 'type', 'nullable', ...DtoConstraints::KEYWORDS], true)) {
                throw new \InvalidArgumentException("{$path}: unsupported OpenAPI keyword {$key}");
            }
        }
    }

    private static function checkType(array $metadata, string $type, bool $nullable, string $path): void
    {
        $declared = array_key_exists('type', $metadata) ? $metadata['type'] : $type;
        $openApiNullable = array_key_exists('nullable', $metadata) ? $metadata['nullable'] : false;
        if (!is_bool($openApiNullable) || ($openApiNullable && !$nullable)
            || ($declared !== $type && !($nullable && ($declared === [$type, 'null'] || $declared === ['null', $type])))) {
            throw new \InvalidArgumentException("{$path}: OpenAPI type is incompatible with the PHP type");
        }
    }

    private static function attribute(?\ReflectionProperty $property, string $class): ?object
    {
        return ($property?->getAttributes($class)[0] ?? null)?->newInstance();
    }

    private static function invalid(string $path, string $reason): never
    {
        $error = "{$path}: {$reason}";
        throw new SchemaValidationException($error, errors: [$error]);
    }
}
