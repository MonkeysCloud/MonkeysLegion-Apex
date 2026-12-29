# P4-C3: Scoped chat budgets and provider failover

These APIs are opt-in. Existing global-only budget middleware, single-scope charges, model selection and fallback chains without a breaker retain their behavior.

## Layer budget scopes

```php
use MonkeysLegion\Apex\Cost\{BudgetManager, CostTracker, PricingRegistry};
use MonkeysLegion\Apex\Middleware\Impl\CostBudgetMiddleware;

$pricing = new PricingRegistry();
$tracker = new CostTracker($pricing);
$budgets = new BudgetManager($pricing);
$budgets->setBudget('tenant:42', 100.0);
$budgets->setBudget('tenant:42:user:7', 10.0);

// For this authenticated tenant and user; derive scopes from trusted application state.
$middleware = new CostBudgetMiddleware(
    $tracker,
    maxBudget: 500.0, // optional additional global cap
    budgets: $budgets,
    resolveScopes: static fn ($context) => ['tenant:42', 'tenant:42:user:7'],
);
```

The middleware rejects calls before dispatch if any configured scope (or the global cap) is already exhausted. A successful `Response` is priced once using the tracker's registry and the response model when available (otherwise the context model). Each distinct configured scope receives that same cost; unconfigured scopes are ignored. A response can push a scope over budget: the middleware returns the already incurred response, records the full cost and blocks later calls for the exhausted scope. For strict explicit charges, `BudgetManager::chargeScopes()` checks the projected total in every applicable scope and records nothing if any would exceed its limit, like the existing single-scope `charge()`.

Use the middleware around the billable handler, inside any response cache so cache hits do not get booked as fresh calls. Set the context model to the serving model if the provider does not report it. Use a dedicated tracker or otherwise ensure the same usage is not recorded by both the handler and the middleware. Budget state lives in the manager instance; reuse that instance across the requests that should share spend. This is not a reservation or a hard cap on the cost of an in-flight call. It does not account for streaming usage, failed or hidden internal attempts, cross-worker spend or automatic resets. Unknown model pricing is zero unless you register a price.

## Skip unhealthy providers

```php
use MonkeysLegion\Apex\Router\{FallbackChain, ProviderCircuitBreaker};

$breaker = new ProviderCircuitBreaker(failureThreshold: 3, cooldownSeconds: 30.0);
$chain = FallbackChain::create($breaker)
    ->add($primaryProvider, 'primary-model')
    ->add($backupProvider, 'backup-model');

$result = $chain->execute($messages, $options);
// $result contains response, provider and the configured model used for the call.
```

An enabled breaker permits fallback for timeouts and `ProviderException` statuses `0`, `408`, `429` and `5xx` only. Status `0` is Apex's unspecified status and is treated as transient. Known non-transient provider errors and application errors propagate immediately. A successful call resets the failure count. At the failure threshold the circuit skips calls until the cooldown expires, then allows one probe at a time. A transient probe failure starts another cooldown; a successful probe closes the circuit. Other errors leave circuit state unchanged. Share a breaker instance to retain health across calls or chains. Entries use provider name by default; pass `circuitKey:` when separate endpoints or credentials need independent health state. A `clock:` callable can supply monotonic seconds for deterministic tests.

Candidates are tried in configured order and override the caller's `model` option for their own attempt. If none succeeds, a `ProviderException` lists outcomes in `context['attempts']` and retains the last transient cause when present. Its message omits upstream error text; exception logging should still treat the cause as potentially sensitive.

This covers explicitly composed synchronous `FallbackChain` calls only. It does not automatically wrap `AI`, model selection, embedding or streaming calls, coordinate other middleware, or persist circuit state across workers. Without a breaker, the chain retains its legacy catch-all behavior.
