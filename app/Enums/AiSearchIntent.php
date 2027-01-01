<?php

namespace App\Enums;

enum AiSearchIntent: string
{
    /** Names a product or its type and nothing more. */
    case Product = 'product';
    case Buy = 'buy';
    case Compare = 'compare';
    case Learn = 'learn';

    public function label(): string
    {
        return __('ai.intent.'.$this->value);
    }
}
