<?php

namespace App\Enums;

/** What the process may do with the name of a product in one language. */
enum AiNameAction: string
{
    /** There is no name in this language. */
    case Create = 'create';
    /** Composed or translated earlier, and its source has changed since. */
    case Update = 'update';
    /** A name from an import or a source differs from the rule. */
    case Replace = 'replace';
    case Same = 'same';
    /** Corrected by a person. */
    case Keep = 'keep';
    /** The rule has no name to offer. */
    case Blocked = 'blocked';

    public function label(): string
    {
        return __('ai.name_action.'.$this->value);
    }

    public function color(): string
    {
        return match ($this) {
            self::Create, self::Update, self::Replace => 'warning',
            self::Same => 'success',
            self::Keep => 'info',
            self::Blocked => 'gray',
        };
    }
}
