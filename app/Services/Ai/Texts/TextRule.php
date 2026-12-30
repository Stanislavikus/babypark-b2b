<?php

namespace App\Services\Ai\Texts;

/** Whether one text is written for one product, and which level said so. */
final readonly class TextRule
{
    /** @param 'product'|'brand'|'category'|'channel'|'shop'|'platform' $level */
    public function __construct(public bool $isOn, public string $level, public ?string $set = null) {}

    public function source(): string
    {
        return __('ai.texts.levels.'.$this->level).($this->set === null ? '' : ': '.$this->set);
    }
}
