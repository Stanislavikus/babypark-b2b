<?php

namespace App\Services\Ai\Attributes;

use App\Models\ProductCharacteristic;

/** What earlier searches of the same shop teach about sites: how often they name a feature, and how often one of them alone is right. */
class FeatureMemory
{
    private const int RESULTS = 20_000;

    /** What is assumed before anything is known: four sites of which one names the feature. */
    private const array ASSUMED = [1, 4];

    /** Different models on which single sites gave an answer before anything is said about it: twenty shops selling one are one case. */
    private const int MODELS = 5;

    /** @var array<string, array{array<string, float>, array<string, array<string, float>>}> */
    private array $learned = [];

    /** @return array<string, float> code of a field => share of the sites that name it */
    public function of(string $workspaceId): array
    {
        return $this->learned($workspaceId)[0];
    }

    /** @return array<string, array<string, float>> code of a field => answer => how often one site that gave it said the same as the others; only where it is known */
    public function single(string $workspaceId): array
    {
        return $this->learned($workspaceId)[1];
    }

    /** @return array{array<string, float>, array<string, array<string, float>>} */
    private function learned(string $workspaceId): array
    {
        if (! isset($this->learned[$workspaceId])) {
            $rows = iterator_to_array(self::stated($workspaceId), false);
            $this->learned[$workspaceId] = [self::learn($rows), self::compare($rows)];
        }

        return $this->learned[$workspaceId];
    }

    /** @return iterable<array{product: string, field: string, value: string, sites: list<string>}> */
    private static function stated(string $workspaceId): iterable
    {
        $rows = ProductCharacteristic::withoutWorkspaceScope()->toBase()
            ->join('field_definitions', 'field_definitions.id', '=', 'product_characteristics.field_definition_id')
            ->where('product_characteristics.workspace_id', $workspaceId)->whereNotNull('candidates')
            ->latest('searched_at')->limit(self::RESULTS)
            ->select(['product_characteristics.product_id', 'product_characteristics.candidates', 'field_definitions.code'])->cursor();
        // Colours of one model stand on the same pages: what is written there is one case and not several.
        $models = $pages = [];
        foreach ($rows as $row) {
            foreach ((array) json_decode((string) $row->candidates, true) as $candidate) {
                // A page nobody could check is shown to a person and teaches nothing.
                $proved = array_filter((array) $candidate['sources'], static fn (array $source): bool => $source['verified'] ?? false);
                if ($proved !== []) {
                    $urls = array_column($proved, 'url');
                    $known = array_values(array_intersect_key($pages, array_flip($urls)));
                    $model = $models[$row->product_id] ??= $known[0] ?? (string) $row->product_id;
                    $pages += array_fill_keys($urls, $model);
                    yield ['product' => $model, 'field' => (string) $row->code, 'value' => (string) $candidate['shown'], 'sites' => array_values(array_unique(array_map(AttributeConsensus::site(...), $urls)))];
                }
            }
        }
    }

    /**
     * Every site is compared with what at least two others agree on. A site with two values for one product is left out: it is
     * a dispute and no single word. Answers are counted apart: of one characteristic one answer is safe and another a guess.
     * Every product weighs the same, however many sites describe it.
     *
     * @param  iterable<array{product: string, field: string, value: string, sites: list<string>}>  $stated
     * @return array<string, array<string, float>>
     */
    public static function compare(iterable $stated): array
    {
        $values = $counts = [];
        foreach ($stated as $row) {
            foreach ($row['sites'] as $site) {
                $values[$row['field']][$row['product']][$row['value']][$site] = true;
            }
        }
        foreach ($values as $field => $products) {
            foreach ($products as $product => $byValue) {
                $times = array_count_values(array_merge(...array_map(array_keys(...), array_values($byValue))));
                foreach ($byValue as $value => $sites) {
                    foreach (array_keys($sites) as $site) {
                        $others = array_map(static fn (array $own): int => count(array_diff_key($own, [$site => true])), $byValue);
                        $best = max($others);
                        if ($times[$site] === 1 && $best >= 2 && $best >= AttributeConsensus::AHEAD * (array_sum($others) - $best)) {
                            $counts[$field][$value][$product][] = (int) ($others[$value] === $best);
                        }
                    }
                }
            }
        }

        return array_filter(array_map(static fn (array $answers): array => array_map(
            static fn (array $models): float => array_sum(array_map(static fn (array $right): float => array_sum($right) / count($right), $models)) / count($models),
            array_filter($answers, static fn (array $models): bool => count($models) >= self::MODELS),
        ), $counts));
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
