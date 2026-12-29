# P4-C2: Diagnostic scrubbing

Pass a `MonkeysLegion\Apex\Guard\DiagnosticScrubber` to `CostTracker` and `TelemetryMiddleware` to opt in. The scrubber filters telemetry labels, logger context, and tracked cost metadata, without changing the request, response, or cost calculation.

```php
use MonkeysLegion\Apex\Cost\{CostTracker, PricingRegistry};
use MonkeysLegion\Apex\Guard\DiagnosticScrubber;
use MonkeysLegion\Apex\Guard\Validator\PIIDetectorValidator;
use MonkeysLegion\Apex\Middleware\Impl\TelemetryMiddleware;

$scrubber = new DiagnosticScrubber(new PIIDetectorValidator(entities: ['email', 'phone']));
$costs = new CostTracker(new PricingRegistry(), $scrubber);
$telemetry = new TelemetryMiddleware($logger, $scrubber);
```

The default detector recognizes email, phone, SSN, and credit-card patterns. The scrubber masks credential fields such as API keys and access tokens in nested metadata, limits traversal, and does not serialize objects. It cannot recognize arbitrary secrets or identify all personal data: pass only diagnostic metadata you intend to record, and do not log raw exception details or message bodies elsewhere. Direct cost DTO creation and application or provider logging are not covered.
