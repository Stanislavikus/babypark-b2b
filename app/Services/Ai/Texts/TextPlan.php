<?php

namespace App\Services\Ai\Texts;

use App\Enums\AiFailure;
use App\Services\Ai\AiCost;

/** What a start would do, shown before a person pays for it. */
final readonly class TextPlan
{
    /** @param  array<int, array<string, list<string>>>  $items  product => field => languages */
    public function __construct(
        public int $products,
        public int $withTexts = 0,
        public int $texts = 0,
        public int $onlyTitle = 0,
        public string $costUsd = '0',
        public ?AiFailure $failure = null,
        public array $items = [],
    ) {}

    /** What the person sees and agrees to; the form keeps it until the start. */
    public function agreement(): string
    {
        return json_encode(['cost' => AiCost::shown($this->costUsd), 'items' => $this->items], JSON_THROW_ON_ERROR);
    }

    /** Nothing more than the person has seen: neither another text nor a higher cost. */
    public function isWithin(string $agreement): bool
    {
        $agreed = json_decode($agreement, true);
        if (! is_array($agreed) || ! is_numeric($agreed['cost'] ?? null) || bccomp($this->costUsd, (string) $agreed['cost'], 6) > 0) {
            return false;
        }
        foreach ($this->items as $productId => $fields) {
            foreach ($fields as $field => $languages) {
                if (array_diff($languages, $agreed['items'][$productId][$field] ?? []) !== []) {
                    return false;
                }
            }
        }

        return true;
    }
}
