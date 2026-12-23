<?php

namespace App\Services\Ai\Keywords;

use App\Enums\AiKeywordDecision;

final readonly class KeywordResult
{
    /**
     * @param  list<KeywordRow>  $rows
     * @param  array{found: int, unique: int, relevant: int, demanded: int, selected: int}  $funnel
     * @param  array<string, string|null>  $mainPhrases  by language; null when no phrase fits and the product name is used
     * @param  list<array{phrase: string, product: string, relation: string}>  $conflicts  pages with the same main phrase
     */
    public function __construct(
        public array $rows,
        public array $funnel,
        public array $mainPhrases,
        public array $conflicts,
        /** Selected phrases with a measured demand. */
        public int $measured,
    ) {}

    /** @return list<KeywordRow> */
    public function having(AiKeywordDecision ...$decisions): array
    {
        return array_values(array_filter($this->rows, static fn (KeywordRow $row): bool => in_array($row->decision, $decisions, true)));
    }
}
