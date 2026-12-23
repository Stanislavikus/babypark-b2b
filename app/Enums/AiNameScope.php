<?php

namespace App\Enums;

/** Which names a person wants to have composed. */
enum AiNameScope: string
{
    case Missing = 'missing';
    case Outdated = 'outdated';
    case All = 'all';

    public function label(): string
    {
        return __('ai.name_scope.'.$this->value);
    }

    public function includes(AiNameAction $action): bool
    {
        return match ($action) {
            AiNameAction::Create => true,
            AiNameAction::Update => $this !== self::Missing,
            AiNameAction::Replace => $this === self::All,
            default => false,
        };
    }
}
