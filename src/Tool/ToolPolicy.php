<?php

declare(strict_types=1);

namespace MonkeysLegion\Apex\Tool;

use MonkeysLegion\Apex\DTO\ToolCall;
use MonkeysLegion\Apex\Pipeline\PipelineContext;
use MonkeysLegion\Apex\Pipeline\Step\HumanInLoopStep;

/** Rules for a single trusted application/tenant context. Missing rules deny. */
final readonly class ToolPolicy
{
    /** @param array<string, ToolDecision> $rules */
    public function __construct(
        private array $rules,
        private ?HumanInLoopStep $review = null,
    ) {
        foreach ($rules as $decision) {
            if (!$decision instanceof ToolDecision) {
                throw new \InvalidArgumentException('Tool policy rules must use ToolDecision.');
            }
        }
    }

    public function decision(string $name): ToolDecision
    {
        return $this->rules[$name] ?? ToolDecision::Deny;
    }

    public function approves(ToolCall $call): bool
    {
        return match ($this->decision($call->name)) {
            ToolDecision::Allow => true,
            ToolDecision::Deny => false,
            ToolDecision::Confirm => $this->confirm($call),
        };
    }

    private function confirm(ToolCall $call): bool
    {
        if ($this->review === null) {
            return false;
        }
        $context = new PipelineContext($call->name);
        $context->set('tool_call', $call);
        // A missing reviewer, null, false and edited output are not approvals.
        return $this->review->execute($context) === true;
    }
}
