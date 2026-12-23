<?php

namespace App\Enums;

enum AiUsageOutcome: string
{
    case Reserved = 'reserved';
    case Ok = 'ok';
    case InvalidOutput = 'invalid_output';
    case BudgetBlocked = 'budget_blocked';
    case DisabledBlocked = 'disabled_blocked';
    case ScopeBlocked = 'scope_blocked';
    case ProviderError = 'provider_error';
    case Timeout = 'timeout';

    public function label(): string
    {
        return __('ai.outcome.'.$this->value);
    }
}
