<?php

namespace App\Services\Ai\Attributes;

use App\Models\ProductCharacteristic;

/** What the tables of pages are proven to say, from the stored results of earlier searches of the same shop. */
class SpecificationMemory
{
    /** Stored results that are enough to know the words of a trade, newest first. */
    private const int RESULTS = 20_000;

    /** @var array<string, SpecificationWords> */
    private array $words = [];

    public function of(string $workspaceId): SpecificationWords
    {
        return $this->words[$workspaceId] ??= SpecificationWords::learn((static function () use ($workspaceId): iterable {
            $rows = ProductCharacteristic::withoutWorkspaceScope()->toBase()
                ->join('field_definitions', 'field_definitions.id', '=', 'product_characteristics.field_definition_id')
                ->where('product_characteristics.workspace_id', $workspaceId)->whereNotNull('candidates')
                ->latest('searched_at')->limit(self::RESULTS)
                ->select(['product_characteristics.product_id', 'product_characteristics.candidates', 'field_definitions.code'])->cursor();
            foreach ($rows as $row) {
                foreach ((array) json_decode((string) $row->candidates, true) as $candidate) {
                    foreach (($candidate['usable'] ?? false) ? (array) $candidate['sources'] : [] as $source) {
                        yield ['product' => (string) $row->product_id, 'field' => (string) $row->code, 'value' => (string) $candidate['shown'], 'url' => (string) $source['url'], 'quote' => (string) $source['quote']];
                    }
                }
            }
        })());
    }
}
