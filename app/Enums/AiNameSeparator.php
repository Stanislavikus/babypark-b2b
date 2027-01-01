<?php

namespace App\Enums;

/** What stands before a part of a product name. */
enum AiNameSeparator: string
{
    case Space = 'space';
    case Comma = 'comma';
    case Dash = 'dash';
    case Times = 'times';

    public function text(): string
    {
        return match ($this) {
            self::Space => ' ',
            self::Comma => ', ',
            self::Dash => ' – ',
            self::Times => ' × ',
        };
    }

    public function label(): string
    {
        return __('ai.name_separator.'.$this->value);
    }
}
