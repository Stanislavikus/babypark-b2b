<?php

namespace App\Enums;

/** Why an AI call did not produce a result, in terms a merchant can act on. */
enum AiFailure: string
{
    case PlatformDisabled = 'platform_disabled';
    case PlatformLimitNotSet = 'platform_limit_not_set';
    case PlatformLimitExceeded = 'platform_limit_exceeded';
    case WorkspaceDisabled = 'workspace_disabled';
    case ConnectionDisabled = 'connection_disabled';
    case ModelDisabled = 'model_disabled';
    case ModelWithoutPrice = 'model_without_price';
    case BudgetNotSet = 'budget_not_set';
    case BudgetExceeded = 'budget_exceeded';
    case InputTooLarge = 'input_too_large';
    case WebToolsUnsupported = 'web_tools_unsupported';
    case InvalidKey = 'invalid_key';
    case NoCredits = 'no_credits';

    /** The owner of the key set a spending limit at the provider and it is reached: money is there, the limit is to be raised. */
    case ProviderSpendLimit = 'provider_spend_limit';

    case ModelUnavailable = 'model_unavailable';
    case RateLimited = 'rate_limited';
    case Overloaded = 'overloaded';
    case Network = 'network';
    case InvalidOutput = 'invalid_output';
    case ProviderRejected = 'provider_rejected';
    /** The product was changed after its price was agreed, and going on would cost more. */
    case ChangedSince = 'changed_since';

    public function message(): string
    {
        return __('ai.failure.'.$this->value);
    }
}
