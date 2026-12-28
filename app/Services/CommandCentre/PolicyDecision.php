<?php

namespace App\Services\CommandCentre;

/**
 * One policy decision for a command centre capability.
 *
 * The decision is explainable: the UI shows the allowed/locked state and the
 * reason key so an operator understands whether RBAC, an attribute, an
 * obligation (MFA) or a separation-of-duties rule produced the result.
 */
final class PolicyDecision
{
    /**
     * @param  array<int, string>  $obligations
     */
    public function __construct(
        public readonly bool $allowed,
        public readonly string $reason,
        public readonly string $rule,
        public readonly array $obligations = [],
    ) {}

    public function reasonLabel(): string
    {
        $key = 'command_centre.reasons.'.$this->reason;
        $translated = __($key);

        return is_string($translated) && $translated !== $key ? $translated : $this->reason;
    }

    public function ruleLabel(): string
    {
        return match ($this->rule) {
            'rbac' => __('command_centre.model.rbac'),
            'abac' => __('command_centre.model.abac'),
            'pbac' => __('command_centre.model.pbac'),
            'sod' => __('command_centre.model.sod'),
            'obligation' => __('command_centre.model.obligation'),
            default => $this->rule,
        };
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'allowed' => $this->allowed,
            'reason' => $this->reason,
            'reason_label' => $this->reasonLabel(),
            'rule' => $this->rule,
            'rule_label' => $this->ruleLabel(),
            'obligations' => $this->obligations,
        ];
    }
}
