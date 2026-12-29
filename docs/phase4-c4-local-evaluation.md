# P4-C4: Run Apex evaluations offline

An evaluation dataset is an ordered list of `EvaluationCase` objects. Each case has a stable ID, input text, and one or more named assertions or a judge rubric. `EvaluationRunner` takes the dataset and **already recorded** responses keyed by case ID. It does not generate completions, read environment credentials, or call providers. The same recordings and deterministic checks produce the same report on every run.

## Gate CI on saved responses

Keep sanitized prompts and responses in test fixtures and run the evaluation with your normal PHPUnit job. This test uses an inline text recording, but a fixture may also supply an Apex `Response` DTO if you want to check tool calls, token usage, or finish reason.

```php
use MonkeysLegion\Apex\Testing\Evaluation\Assertions;
use MonkeysLegion\Apex\Testing\Evaluation\EvaluationCase;
use MonkeysLegion\Apex\Testing\Evaluation\EvaluationRunner;

// Inside a PHPUnit test:
$dataset = [
    new EvaluationCase('capital-france', 'What is the capital of France?', [
        'answer' => Assertions::exact('Paris'),
    ]),
];
$recordings = ['capital-france' => 'Paris'];
$report = (new EvaluationRunner())->run($dataset, $recordings);
self::assertTrue($report->passed(), json_encode($report->toArray(), JSON_THROW_ON_ERROR));
```

`exact()` and `contains()` are case-sensitive and do not normalize whitespace. For a custom check, supply a named `Closure(Response): bool`. Text recordings are wrapped in a `Response` with `FinishReason::Stop` and zero token usage; use a full `Response` if those defaults don't represent your fixture.

All checks for a recorded case run in declaration order. Every check must pass; missing recordings fail their cases, and an empty dataset, duplicate case IDs, or unknown recording IDs are configuration errors. Callback exceptions and non-boolean verdicts abort the run rather than hiding a broken check. Reports include counts, case IDs, check names, and failure codes, not response text, input text, or timestamps. Use non-sensitive IDs and check names. A fixture-only evaluation checks the saved outputs against your assertions; it does not detect live model drift or re-run application code.

## Optional judge

A judge is an explicitly injected `Closure(EvaluationCase, Response): bool`. It runs only for cases with a rubric and a recording, after the local assertions. A rubric without an injected judge fails with `missing_judge`; a passing judge cannot override a failed assertion. The case exposes the input and rubric, so you can use a local scorer, replay a previously captured LLM verdict, or call a model in a separate opt-in job. For offline CI, do not inject a judge that makes live calls.

```php
use MonkeysLegion\Apex\DTO\Response;

$recordedVerdicts = ['capital-france' => ['Paris' => true]];
$runner = new EvaluationRunner(
    static fn (EvaluationCase $case, Response $actual): bool =>
        $recordedVerdicts[$case->id][$actual->content] ?? false,
);
$report = $runner->run([
    new EvaluationCase('capital-france', 'What is the capital of France?', rubric: 'Is the answer factually correct?'),
], $recordings);
```

Regenerate recorded verdicts when the input or rubric changes. For custom assertions, decoders, and judges, the caller is responsible for keeping callbacks deterministic and offline.

## Replay P3-B2 HTTP cassettes

With `monkeyscloud/monkeyslegion-http-client` **1.1 or newer**, `CassetteResponses` reads the released cassette format through `CassetteTransport::replay()`. The adapter never uses record mode or a live transport. Inline text and DTO fixtures also work on HTTP Client 1.0.

```php
use MonkeysLegion\Apex\Testing\Evaluation\CassetteResponses;
use MonkeysLegion\HttpClient\DTO\HttpResponse;
use MonkeysLegion\HttpClient\DTO\RequestContext;
use MonkeysLegion\HttpClient\Enum\HttpMethod;

// $cassetteJson is the contents of a committed, sanitized fixture, not a path or URL.
$recordings = CassetteResponses::replay($cassetteJson, [
    'capital-france' => new RequestContext(HttpMethod::POST, 'https://api.example.test/v1/chat/completions'),
], static function (HttpResponse $response): string {
    return json_decode($response->body, true, flags: JSON_THROW_ON_ERROR)['choices'][0]['message']['content'];
});
$report = (new EvaluationRunner())->run($dataset, $recordings);
```

Without a decoder the adapter uses the captured body as text. Only successful HTTP responses with captured, non-empty bodies are accepted. Unmatched or exhausted entries throw; they never initiate a request. HTTP Client matches on method, origin, and path, not prompt or request body. For requests sharing a key, pass them in the same order they were recorded or use separate fixtures. Capturing bodies in P3-B2 is opt-in: sanitize them before export, and never commit credentials, PII, or unsanitized provider output. This adapter reads completions from cassettes for evaluation; it does not attach a transport to Apex's live providers.
