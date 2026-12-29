# P4-C5: Typed structured output into PHP DTOs

Use `AI::extractDto()` when the result should be a plain PHP object rather than an Apex `Schema` subclass. The existing `extract()` API and its behavior are unchanged.

```php
use MonkeysLegion\Apex\AI;
use MonkeysLegion\Apex\Schema\Attribute\Constrain;
use MonkeysLegion\Apex\Schema\Attribute\Description;
use MonkeysLegion\Apex\Testing\FakeProvider;

final readonly class Feedback
{
    public function __construct(
        #[Description('Short summary; do not include personal details')]
        public string $summary,
        #[Constrain(min: 1, max: 5)]
        public int $rating,
        public ?string $followUp = null,
    ) {}
}

$ai = new AI(FakeProvider::create()->respondWith('{"summary":"Happy with delivery","rating":5}'));
$feedback = $ai->extractDto(Feedback::class, 'Delivery was excellent.');
```

## Reusing schema metadata

Apex reads `Description`, `Example`, `Constrain`, `Optional` and `ArrayOf` on promoted constructor properties. You can also pass an **inline Schema Object** through `openApiSchema:`. This can be a compatible result of MonkeysLegion OpenAPI's `(new SchemaGenerator())->generate(MyDto::class)`, or a selected inline response schema (e.g. `ApiResponse::$schema`). Apex does not require the OpenAPI package or traverse routes or documents. For example:

```php
$feedback = $ai->extractDto(Feedback::class, $text, openApiSchema: [
    'type' => 'object',
    'properties' => [
        'summary' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 140],
        'followUp' => ['type' => 'string', 'nullable' => true],
    ],
]);
```

- Constructor parameter names define the JSON fields; native PHP types govern hydration. PHP defaults are preserved on omission; an omitted nullable field without a default gets `null`. OpenAPI `required` can additionally require a field's presence. An OpenAPI `default` is a prompt annotation, not a PHP default.
- Supported types: `string`, `int`, `float`, `bool`, lists (`array`), backed and unit enums, and nested constructor DTOs. `ArrayOf` sets the item type for lists, including nested DTOs and enums. Without `ArrayOf`, list elements are returned as decoded JSON values (JSON objects as `stdClass`). Unknown fields are rejected at every typed DTO level.
- Supported constraints: numeric bounds, string lengths, patterns, list lengths and scalar `enum`. Apex attributes take precedence over matching OpenAPI keywords. Patterns are undelimited and checked by PHP PCRE in UTF-8 mode; use syntax portable across PCRE and JSON Schema. `format`, examples and descriptions are prompt annotations, not validators. No MonkeysLegion Validation service is invoked.
- Inline `type`, `properties`, `required`, `additionalProperties: false`, and `items` (with `ArrayOf`) are supported. Nullability comes from PHP; compatible OpenAPI `nullable: true` or a nullable type list is accepted. The current OpenAPI generator emits component `$ref`s for nested classes and enums, can emit delimited PCRE validation patterns, and can mark promoted parameters with constructor defaults as required. Review generated metadata before using it: inline references, adapt patterns, and remove generated `required` entries for fields you want to omit. `$ref`, schema composition, maps, recursive DTOs, PHP unions/intersections and unsupported schema keywords are not handled. Invalid DTO/schema configuration fails before the provider is called.

`DtoSchema::forClass(...)->toJsonSchema()` previews the schema; `fromJson()` can validate and hydrate locally. In the facade, malformed JSON and schema violations consume one attempt and produce validation feedback for the next attempt. `retries` is the total number of attempts (default 3); exhaustion throws `SchemaValidationException`. Provider failures and ordinary constructor exceptions are not validation retries. Use trusted DTO classes with side-effect-free constructors: constructors can run during an attempt that later fails validation elsewhere in the object graph.

The facade uses the existing prompt plus `json_object` mode where the provider supports it, not provider-native strict JSON Schema. Local validation is the contract. The dedicated tests use `FakeProvider`; they make no live model calls.
