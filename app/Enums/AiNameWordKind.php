<?php

namespace App\Enums;

/** What a word of the shop dictionary does in a name. */
enum AiNameWordKind: string
{
    /** A description: every language has its own word. */
    case Translate = 'translate';
    /** A name of its own: written the same in every language. */
    case Keep = 'keep';
    /** A note of the supplier: "new", "out of stock". It never enters a name. */
    case Service = 'service';

    public function label(): string
    {
        return __('ai.name_word_kind.'.$this->value);
    }
}
