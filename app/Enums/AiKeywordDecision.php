<?php

namespace App\Enums;

enum AiKeywordDecision: string
{
    case Selected = 'selected';
    case Faq = 'faq';
    /** A good phrase that belongs to a category, brand or another variant. */
    case OtherPage = 'other_page';
    case Removed = 'removed';

    public function label(): string
    {
        return __('ai.keyword_decision.'.$this->value);
    }

    public function color(): string
    {
        return match ($this) {
            self::Selected => 'success',
            self::Faq => 'info',
            self::OtherPage => 'warning',
            self::Removed => 'gray',
        };
    }
}
