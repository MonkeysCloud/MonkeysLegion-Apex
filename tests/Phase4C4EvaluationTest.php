<?php

declare(strict_types=1);

namespace MonkeysLegion\Apex\Tests;

use InvalidArgumentException;
use LogicException;
use MonkeysLegion\Apex\DTO\Response;
use MonkeysLegion\Apex\DTO\ToolCall;
use MonkeysLegion\Apex\DTO\Usage;
use MonkeysLegion\Apex\Enum\FinishReason;
use MonkeysLegion\Apex\Testing\Evaluation\Assertions;
use MonkeysLegion\Apex\Testing\Evaluation\CassetteResponses;
use MonkeysLegion\Apex\Testing\Evaluation\EvaluationCase;
use MonkeysLegion\Apex\Testing\Evaluation\EvaluationRunner;
use MonkeysLegion\HttpClient\DTO\HttpResponse;
use MonkeysLegion\HttpClient\DTO\RequestContext;
use MonkeysLegion\HttpClient\Enum\HttpMethod;
use MonkeysLegion\HttpClient\Exception\CassetteException;
use MonkeysLegion\HttpClient\Transport\CassetteTransport;
use MonkeysLegion\HttpClient\Transport\MockTransport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use UnexpectedValueException;

final class Phase4C4EvaluationTest extends TestCase
{
    public function testReportsEveryCheckInDatasetOrderAndDoesNotConsumeRecordings(): void
    {
        $dataset = [
            new EvaluationCase('empty', 'private input', ['exact' => Assertions::exact('')]),
            new EvaluationCase('text', 'private input', [
                'exact' => Assertions::exact('Hello'),
                'substring' => Assertions::contains('ello'),
            ]),
            new EvaluationCase('missing', 'private input', ['exact' => Assertions::exact('')]),
            new EvaluationCase('tool', 'private input', [
                'tool name' => static fn (Response $r): bool => $r->toolCalls[0]->name === 'lookup',
            ]),
        ];
        $recordings = [
            'tool' => new Response('', FinishReason::ToolCall, new Usage(1, 2), [new ToolCall('id', 'lookup')]),
            'text' => 'Hello, private response',
            'empty' => '',
        ];
        $runner = new EvaluationRunner();
        $report = $runner->run($dataset, $recordings);

        self::assertSame([
            'passed' => false,
            'passed_count' => 2,
            'failed_count' => 2,
            'cases' => [
                ['id' => 'empty', 'passed' => true, 'checks' => [
                    ['name' => 'exact', 'passed' => true, 'reason' => null],
                ]],
                ['id' => 'text', 'passed' => false, 'checks' => [
                    ['name' => 'exact', 'passed' => false, 'reason' => 'rejected'],
                    ['name' => 'substring', 'passed' => true, 'reason' => null],
                ]],
                ['id' => 'missing', 'passed' => false, 'checks' => [
                    ['name' => 'recording', 'passed' => false, 'reason' => 'missing_recording'],
                ]],
                ['id' => 'tool', 'passed' => true, 'checks' => [
                    ['name' => 'tool name', 'passed' => true, 'reason' => null],
                ]],
            ],
        ], $report->toArray());
        self::assertSame($report->toArray(), $runner->run($dataset, $recordings)->toArray());
    }

    public function testJudgeIsOptInPerCaseAndAnAbsentJudgeFailsClosed(): void
    {
        $dataset = [
            new EvaluationCase('plain', 'Text?', ['exact' => Assertions::exact('text')]),
            new EvaluationCase('judged', 'Name a fruit.', rubric: 'Name a fruit.'),
            new EvaluationCase('missing', 'Name a vegetable.', rubric: 'Name a vegetable.'),
        ];
        $recordings = ['plain' => 'text', 'judged' => 'apple'];
        $withoutJudge = (new EvaluationRunner())->run($dataset, $recordings);
        self::assertSame('missing_judge', $withoutJudge->cases[1]['checks'][0]['reason']);

        $calls = [];
        $runner = new EvaluationRunner(static function (EvaluationCase $case, Response $response) use (&$calls): bool {
            $calls[] = [$case->id, $case->input, $case->rubric, $response->content];
            return $response->content === 'apple';
        });
        self::assertFalse($runner->run($dataset, $recordings)->passed()); // Missing third recording.
        self::assertSame([['judged', 'Name a fruit.', 'Name a fruit.', 'apple']], $calls);
        self::assertTrue($runner->run([$dataset[1]], ['judged' => 'apple'])->passed());
        self::assertFalse($runner->run([$dataset[1]], ['judged' => 'not a fruit'])->passed());
    }

    public function testJudgeCannotOverrideALocalFailure(): void
    {
        $case = new EvaluationCase('both', 'Name a fruit.', ['exact' => Assertions::exact('apple')], 'A fruit.');
        $report = (new EvaluationRunner(static fn (): bool => true))->run([$case], ['both' => 'pear']);
        self::assertFalse($report->passed());
        self::assertSame(['exact', 'judge'], array_column($report->cases[0]['checks'], 'name'));
        self::assertSame([false, true], array_column($report->cases[0]['checks'], 'passed'));
    }

    /** @return iterable<string, array{array, array}> */
    public static function invalidDatasets(): iterable
    {
        $case = new EvaluationCase('case', 'prompt', ['exact' => Assertions::exact('text')]);
        yield 'empty' => [[], []];
        yield 'duplicate IDs' => [[$case, $case], []];
        yield 'not a list' => [['case' => $case], []];
        yield 'invalid case' => [[null], []];
        yield 'unknown recording ID' => [[$case], ['typo' => 'text']];
        yield 'invalid recording' => [[$case], ['case' => null]];
    }

    #[DataProvider('invalidDatasets')]
    public function testInvalidDatasetsFailBeforeChecking(array $dataset, array $recordings): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new EvaluationRunner())->run($dataset, $recordings);
    }

    public function testCaseRequiresACheck(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new EvaluationCase('case', 'prompt');
    }

    public function testTruthinessIsNotAValidVerdict(): void
    {
        $this->expectException(UnexpectedValueException::class);
        $case = new EvaluationCase('case', 'prompt', rubric: 'Return a boolean.');
        (new EvaluationRunner(static fn (): string => 'false'))->run([$case], ['case' => 'text']);
    }

    public function testCassetteReplaysInRequestOrderOrRequiresHttpClientWithCassetteSupport(): void
    {
        if (!class_exists(CassetteTransport::class)) {
            $this->expectException(LogicException::class);
            $this->expectExceptionMessage('HTTP Client 1.1');
            CassetteResponses::replay('', []);
            return;
        }

        $request = new RequestContext(HttpMethod::POST, '/v1/chat/completions');
        $mock = (new MockTransport())->enqueueMany([
            new HttpResponse(200, '{"text":"one"}'),
            new HttpResponse(200, '{"text":"two"}'),
        ]);
        $capture = CassetteTransport::record($mock, static fn (HttpResponse $r): string => $r->body);
        $capture->send($request);
        $capture->send($request);
        $json = $capture->toJson();
        $requests = ['first' => $request, 'second' => $request];
        $decode = static fn (HttpResponse $r): string => json_decode($r->body, true, flags: JSON_THROW_ON_ERROR)['text'];
        $recordings = CassetteResponses::replay($json, $requests, $decode);
        self::assertSame(['first' => 'one', 'second' => 'two'], $recordings);
        self::assertSame($recordings, CassetteResponses::replay($json, $requests, $decode));
        self::assertSame(2, $mock->requestCount());

        $report = (new EvaluationRunner())->run([
            new EvaluationCase('second', 'Second?', ['text' => Assertions::exact('two')]),
            new EvaluationCase('first', 'First?', ['text' => Assertions::exact('one')]),
        ], $recordings);
        self::assertTrue($report->passed());

        $this->expectException(CassetteException::class);
        CassetteResponses::replay($json, $requests + ['exhausted' => $request], $decode);
    }

    public function testCassetteWithoutCapturedBodyFailsClosed(): void
    {
        if (!class_exists(CassetteTransport::class)) {
            $this->expectException(LogicException::class);
            CassetteResponses::replay('', []);
            return;
        }

        $request = new RequestContext(HttpMethod::POST, '/v1/chat/completions');
        $capture = CassetteTransport::record((new MockTransport())->enqueue(new HttpResponse(200, 'not captured')));
        $capture->send($request);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('captured body');
        CassetteResponses::replay($capture->toJson(), ['case' => $request]);
    }
}
