<?php

namespace App\Services\Ai\Texts;

use App\Enums\AiFailure;

/** What a start would do, shown before a person pays for it. */
final readonly class TextPlan
{
    public function __construct(
        public int $products,
        public int $withTexts = 0,
        public int $texts = 0,
        public int $onlyTitle = 0,
        public string $costUsd = '0',
        public ?AiFailure $failure = null,
    ) {}
}
