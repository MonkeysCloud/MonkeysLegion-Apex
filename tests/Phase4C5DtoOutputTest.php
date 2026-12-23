<?php

declare(strict_types=1);

namespace MonkeysLegion\Apex\Tests;

use MonkeysLegion\Apex\AI;
use MonkeysLegion\Apex\Cost\CostTracker;
use MonkeysLegion\Apex\Cost\PricingRegistry;
use MonkeysLegion\Apex\DTO\Message;
use MonkeysLegion\Apex\Exception\SchemaValidationException;
use MonkeysLegion\Apex\Schema\Attribute\ArrayOf;
use MonkeysLegion\Apex\Schema\Attribute\Constrain;
use MonkeysLegion\Apex\Schema\Attribute\Description;
use MonkeysLegion\Apex\Schema\Attribute\Example;
use MonkeysLegion\Apex\Schema\Attribute\Optional;
use MonkeysLegion\Apex\Schema\DtoSchema;
use MonkeysLegion\Apex\Testing\FakeProvider;
use MonkeysLegion\Apex\Tests\Fixture\SentimentResult;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class Phase4C5DtoOutputTest extends TestCase
{
    public function testExtractsTypedDtoAndRetriesUsingPathsAndExistingProviderOptions(): void
    {
        $fake = FakeProvider::create()
            ->respondWith('not json')
            ->respondWith('{"code":"ABC","lines":[{"amount":"2"}],"level":1,"state":"Ready"}')
            ->respondWith('{"code":"ABC","lines":[{"amount":2}],"level":1,"state":"Ready","note":null}');
        $costs = new CostTracker(new PricingRegistry());
        $result = (new AI($fake, $costs))->extractDto(
            OrderOutput::class,
            [Message::user('Extract the order')],
            model: 'local-test',
            options: ['temperature' => 0],
        );

        self::assertInstanceOf(OrderOutput::class, $result);
        self::assertSame('ABC', $result->code);
        self::assertInstanceOf(OutputLine::class, $result->lines[0]);
        self::assertSame(2.0, $result->lines[0]->amount);
        self::assertSame(OutputLevel::High, $result->level);
        self::assertSame(OutputState::Ready, $result->state);
        self::assertNull($result->note);
        self::assertNull($result->summary);
        self::assertTrue($result->verified);
        self::assertSame(3, $fake->calledTimes());
        $calls = $fake->getCalls();
        self::assertSame([
            'temperature' => 0,
            'model' => 'local-test',
            'response_format' => ['type' => 'json_object'],
        ], $calls[0]['options']);
        self::assertStringContainsString('Three uppercase letters', $calls[0]['messages'][0]->content);
        self::assertStringContainsString('JSON parse error', $calls[1]['messages'][3]->content);
        self::assertStringContainsString('$.lines[0].amount: expected number', $calls[2]['messages'][5]->content);
        self::assertCount(3, $costs->all());
    }

    public function testMergesInlineOpenApiSchemaWithDtoMetadataAndEnforcesIt(): void
    {
        $openApi = [
            'type' => 'object',
            'required' => ['note'],
            'properties' => [
                'code' => ['type' => 'string', 'maxLength' => 99],
                'note' => ['type' => 'string', 'nullable' => true, 'minLength' => 2, 'format' => 'email'],
                'lines' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
                    'amount' => ['type' => 'number', 'maximum' => 10],
                ]]],
            ],
        ];
        $schema = DtoSchema::forClass(OrderOutput::class, $openApi)->toJsonSchema();
        self::assertSame(['note', 'code', 'lines', 'level', 'state'], $schema['required']);
        self::assertSame(3, $schema['properties']['code']['maxLength']);
        self::assertSame(['ABC'], $schema['properties']['code']['examples']);
        self::assertSame(['type' => 'null'], $schema['properties']['note']['anyOf'][1]);
        self::assertSame('email', $schema['properties']['note']['anyOf'][0]['format']);
        self::assertSame(10, $schema['properties']['lines']['items']['properties']['amount']['maximum']);

        $fake = FakeProvider::create()
            ->respondWith('{"code":"ABC","lines":[{"amount":2}],"level":1,"state":"Ready"}')
            ->respondWith('{"code":"ABC","lines":[{"amount":20}],"level":1,"state":"Ready","note":null}')
            ->respondWith('{"code":"ABC","lines":[{"amount":2}],"level":1,"state":"Ready","note":"a note"}');
        $result = (new AI($fake))->extractDto(OrderOutput::class, 'input', openApiSchema: $openApi);
        $calls = $fake->getCalls();
        self::assertStringContainsString('$.note: required field is missing', $calls[1]['messages'][3]->content);
        self::assertStringContainsString('$.lines[0].amount: failed maximum constraint', $calls[2]['messages'][5]->content);
        self::assertSame('a note', $result->note);
    }

    #[DataProvider('invalidOutputs')]
    public function testInvalidOutputFailsWithBoundedAttempts(string $json, string $reason): void
    {
        $fake = FakeProvider::create()->respondWith($json);
        try {
            (new AI($fake))->extractDto(OrderOutput::class, 'input', retries: 1);
            self::fail('Expected invalid DTO output to be rejected');
        } catch (SchemaValidationException $e) {
            self::assertStringContainsString($reason, $e->getMessage());
            self::assertSame(1, $fake->calledTimes());
        }
    }

    public static function invalidOutputs(): iterable
    {
        yield ['[]', '$: expected a JSON object'];
        yield ['null', '$: expected a JSON object'];
        yield ['{"extra":true}', '$: unexpected properties'];
        yield ['{}', '$.code: required field is missing'];
        yield ['{"code":"abc","lines":[],"level":1,"state":"Ready"}', '$.code: failed pattern constraint'];
        yield ['{"code":"ABC","lines":{},"level":1,"state":"Ready"}', '$.lines: expected array'];
        yield ['{"code":"ABC","lines":[],"level":1,"state":"Ready"}', '$.lines: failed minItems constraint'];
        yield ['{"code":"ABC","lines":[[]],"level":1,"state":"Ready"}', '$.lines[0]: expected a JSON object'];
        yield ['{"code":"ABC","lines":[{"amount":2,"extra":true}],"level":1,"state":"Ready"}', '$.lines[0]: unexpected properties'];
        yield ['{"code":"ABC","lines":[{"amount":2}],"level":"1","state":"Ready"}', '$.level: expected integer'];
        yield ['{"code":"ABC","lines":[{"amount":2}],"level":0,"state":"Ready"}', '$.level: failed enum constraint'];
    }

    #[DataProvider('invalidConfiguration')]
    public function testUnsupportedConfigurationFailsBeforeProviderCall(string $class, array $schema, string $reason): void
    {
        $fake = FakeProvider::create();
        try {
            (new AI($fake))->extractDto($class, 'input', openApiSchema: $schema);
            self::fail('Expected unsupported configuration to be rejected');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString($reason, $e->getMessage());
            self::assertSame(0, $fake->calledTimes());
        }
    }

    public static function invalidConfiguration(): iterable
    {
        yield [OrderOutput::class, ['$ref' => '#/components/schemas/Order'], 'unsupported OpenAPI keyword $ref'];
        yield [OrderOutput::class, ['required' => ['absent']], 'must match DTO constructor parameters'];
        yield [OrderOutput::class, ['properties' => ['code' => ['type' => 'integer']]], 'incompatible with the PHP type'];
        yield [RecursiveOutput::class, [], 'recursive DTOs are not supported'];
        yield [SentimentResult::class, [], 'expected a concrete DTO'];
    }

    public function testOmittedDefaultIsNotReplacedWithNull(): void
    {
        $fake = FakeProvider::create()->respondWith('{"code":"ABC","lines":[{"amount":2}],"level":1,"state":"Ready"}');
        $result = (new AI($fake))->extractDto(OrderOutput::class, 'input');
        self::assertSame('not provided', $result->note);
    }

    public function testExistingSchemaExtractionStillReturnsSchemaAndPreservesDefaults(): void
    {
        $fake = FakeProvider::create()->respondWith('{"sentiment":"positive","confidence":1}');
        $result = (new AI($fake))->extract(SentimentResult::class, 'good');
        self::assertInstanceOf(SentimentResult::class, $result);
        self::assertSame(1.0, $result->confidence);
        self::assertNull($result->explanation);
    }
}

final readonly class OrderOutput
{
    public function __construct(
        #[Description('Three uppercase letters')]
        #[Example('ABC')]
        #[Constrain(pattern: '^[A-Z]+$', minLength: 3, maxLength: 3)]
        public string $code,
        #[ArrayOf(OutputLine::class)]
        #[Constrain(minItems: 1)]
        public array $lines,
        public OutputLevel $level,
        public OutputState $state,
        public ?OutputLine $summary,
        #[Optional]
        public ?string $note = 'not provided',
        public bool $verified = true,
    ) {}
}

final readonly class OutputLine
{
    public function __construct(#[Constrain(min: 0)] public float $amount) {}
}

enum OutputLevel: int
{
    case High = 1;
}

enum OutputState
{
    case Ready;
}

final readonly class RecursiveOutput
{
    public function __construct(public ?self $child) {}
}
