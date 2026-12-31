<?php

namespace App\Services\Ai\Attributes;

use App\Models\ProductCharacteristic;

/** How often sites name a feature of a product that has it, from the stored results of earlier searches of the same shop. */
class FeatureMemory
{
    private const int RESULTS = 20_000;

    /** What is assumed before anything is known: four sites of which one names the feature. */
    private const array ASSUMED = [1, 4];

    /** @var array<string, array<string, float>> */
    private array $shares = [];

    /** @return array<string, float> code of a field => share of the sites */
    public function of(string $workspaceId): array
    {
        return $this->shares[$workspaceId] ??= self::learn((static function () use ($workspaceId): iterable {
            $rows = ProductCharacteristic::withoutWorkspaceScope()->toBase()
                ->join('field_definitions', 'field_definitions.id', '=', 'product_characteristics.field_definition_id')
                ->where('product_characteristics.workspace_id', $workspaceId)->whereNotNull('candidates')
                ->latest('searched_at')->limit(self::RESULTS)
                ->select(['product_characteristics.product_id', 'product_characteristics.candidates', 'field_definitions.code'])->cursor();
            foreach ($rows as $row) {
                foreach ((array) json_decode((string) $row->candidates, true) as $candidate) {
                    if ($candidate['usable'] ?? false) {
                        yield ['product' => (string) $row->product_id, 'field' => (string) $row->code, 'value' => (string) $candidate['shown'], 'sites' => array_values(array_unique(array_map(AttributeConsensus::site(...), array_column((array) $candidate['sources'], 'url'))))];
                    }
                }
            }
        })());
    }

    /**
     * @param  iterable<array{product: string, field: string, value: string, sites: list<string>}>  $stated
     * @return array<string, float>
     */
    public static function learn(iterable $stated): array
    {
        $sites = $answers = [];
        foreach ($stated as $row) {
            $sites[$row['product']] = ($sites[$row['product']] ?? []) + array_flip($row['sites']);
            foreach (['yes', 'no'] as $answer) {
                if (EvidenceReader::is($answer, $row['value'])) {
                    $answers[$row['field']][$row['product']][$answer] = count($row['sites']);
                }
            }
        }

        return array_map(static function (array $products) use ($sites): float {
            [$named, $all] = self::ASSUMED;
            foreach ($products as $product => $answer) {
                if (($answer['yes'] ?? 0) > ($answer['no'] ?? 0)) {
                    $named += $answer['yes'];
                    $all += count($sites[$product]);
                }
            }

            return $named / $all;
        }, $answers);
    }
}
