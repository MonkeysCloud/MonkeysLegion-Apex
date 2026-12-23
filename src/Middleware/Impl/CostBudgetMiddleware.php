<?php

declare(strict_types=1);

/**
 * MonkeysLegion Apex
 *
 * @package   MonkeysLegion\Apex
 * @author    MonkeysCloud <jorge@monkeys.cloud>
 * @license   MIT
 *
 * @requires  PHP 8.4
 */

namespace MonkeysLegion\Apex\Middleware\Impl;

use MonkeysLegion\Apex\Contract\MiddlewareInterface;
use MonkeysLegion\Apex\Cost\BudgetManager;
use MonkeysLegion\Apex\Cost\CostTracker;
use MonkeysLegion\Apex\DTO\Response;
use MonkeysLegion\Apex\Exception\BudgetExceededException;
use MonkeysLegion\Apex\Middleware\MiddlewareContext;

/**
 * Enforces cost budget limits before each request.
 */
final class CostBudgetMiddleware implements MiddlewareInterface
{
    /** @param (\Closure(MiddlewareContext): list<string>)|null $resolveScopes */
    public function __construct(
        private readonly CostTracker $tracker,
        private readonly ?float $maxBudget = null,
        private readonly ?BudgetManager $budgets = null,
        private readonly ?\Closure $resolveScopes = null,
    ) {
        if (($budgets === null) !== ($resolveScopes === null)) {
            throw new \InvalidArgumentException('Scoped budgets require both a manager and a scope resolver.');
        }
    }

    public function handle(MiddlewareContext $context, callable $next): mixed
    {
        if ($this->maxBudget !== null) {
            $current = $this->tracker->totalCost();
            if ($current >= $this->maxBudget) {
                throw new BudgetExceededException(
                    budget: $this->maxBudget,
                    spent:  $current,
                );
            }
        }

        $scopes = $this->resolveScopes === null ? [] : ($this->resolveScopes)($context);
        $this->budgets?->assertAvailable($scopes);

        $result = $next($context);

        if ($result instanceof Response) {
            // In scoped mode, use the model that actually served the request when known.
            $model = $this->budgets !== null && $result->model !== '' ? $result->model : $context->model;
            $cost = $this->tracker->record($model, $result->usage);
            $this->budgets?->recordSpend($scopes, $cost->total);

            $newTotal = $this->tracker->totalCost();
            $context->metadata['cost_total'] = $newTotal;
            if ($this->maxBudget !== null) {
                $context->metadata['cost_remaining'] = $this->maxBudget - $newTotal;
            }
        }

        return $result;
    }
}
