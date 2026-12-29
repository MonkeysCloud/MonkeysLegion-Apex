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

namespace MonkeysLegion\Apex\Cost;

use MonkeysLegion\Apex\DTO\Usage;
use MonkeysLegion\Apex\Exception\BudgetExceededException;

/**
 * Manages in-memory cost budgets for application-defined scopes.
 */
final class BudgetManager
{
    /** @var array<string, array{limit: float, spent: float}> */
    private array $budgets = [];

    private readonly PricingRegistry $pricing;

    public function __construct(?PricingRegistry $pricing = null)
    {
        $this->pricing = $pricing ?? new PricingRegistry();
    }

    /**
     * Set budget for a scope (e.g., user ID, tenant).
     */
    public function setBudget(string $scope, float $limit): void
    {
        $this->budgets[$scope] = [
            'limit' => $limit,
            'spent' => $this->budgets[$scope]['spent'] ?? 0.0,
        ];
    }

    /**
     * Check if request is within budget and record cost.
     *
     * @throws BudgetExceededException
     */
    public function charge(string $scope, string $model, Usage $usage): float
    {
        return $this->chargeScopes([$scope], $model, $usage);
    }

    /**
     * Check and charge the same cost to each configured scope, or change none.
     *
     * @param list<string> $scopes
     * @throws BudgetExceededException
     */
    public function chargeScopes(array $scopes, string $model, Usage $usage): float
    {
        $pricing = $this->pricing->get($model);
        $cost = ($usage->promptTokens / 1_000_000) * $pricing->inputPerMillion
              + ($usage->completionTokens / 1_000_000) * $pricing->outputPerMillion;

        $scopes = array_unique($scopes);
        foreach ($scopes as $scope) {
            if (isset($this->budgets[$scope])) {
                $budget = $this->budgets[$scope];
                $projected = $budget['spent'] + $cost;
                if ($projected > $budget['limit']) {
                    throw $this->exceeded($scope, $budget['limit'], $projected);
                }
            }
        }

        $this->recordSpend($scopes, $cost);
        return $cost;
    }

    /**
     * Reject a new request when any applicable scope is already exhausted.
     * This is a preflight check, not a reservation.
     *
     * @param list<string> $scopes
     * @throws BudgetExceededException
     */
    public function assertAvailable(array $scopes): void
    {
        foreach ($scopes as $scope) {
            if (isset($this->budgets[$scope])) {
                $budget = $this->budgets[$scope];
                if ($budget['spent'] >= $budget['limit']) {
                    throw $this->exceeded($scope, $budget['limit'], $budget['spent']);
                }
            }
        }
    }

    /**
     * Record already incurred spend, including overruns, once per configured scope.
     *
     * @param list<string> $scopes
     */
    public function recordSpend(array $scopes, float $cost): void
    {
        foreach (array_unique($scopes) as $scope) {
            if (isset($this->budgets[$scope])) {
                $this->budgets[$scope]['spent'] += $cost;
            }
        }
    }

    private function exceeded(string $scope, float $limit, float $spent): BudgetExceededException
    {
        return new BudgetExceededException(
            budget: $limit,
            spent: $spent,
            message: "Budget exceeded for scope '{$scope}'",
            context: ['scope' => $scope],
        );
    }

    /**
     * Get remaining budget for a scope.
     */
    public function remaining(string $scope): ?float
    {
        if (!isset($this->budgets[$scope])) {
            return null;
        }
        return max(0.0, $this->budgets[$scope]['limit'] - $this->budgets[$scope]['spent']);
    }

    /**
     * Get spent amount for a scope.
     */
    public function spent(string $scope): float
    {
        return $this->budgets[$scope]['spent'] ?? 0.0;
    }

    /**
     * Reset spending for a scope.
     */
    public function reset(string $scope): void
    {
        if (isset($this->budgets[$scope])) {
            $this->budgets[$scope]['spent'] = 0.0;
        }
    }
}
