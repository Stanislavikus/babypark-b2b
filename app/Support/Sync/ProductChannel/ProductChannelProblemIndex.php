<?php

namespace App\Support\Sync\ProductChannel;

use App\Support\Catalog\ProductListDataStateSummary;
use App\Support\Sync\AdobeProductEffectiveClassification;

/**
 * The same problems of the same products, readable by product and by problem.
 */
final readonly class ProductChannelProblemIndex
{
    /**
     * @param  array<string, ProductChannelProblemGroup>  $groups  by problem key
     * @param  array<int, list<string>>  $keysByProductId
     * @param  array<int, array<string, ProductChannelProposal>>  $proposals  by product and kind
     * @param  array<int, ProductListDataStateSummary>  $dataStates
     * @param  array<string, AdobeProductEffectiveClassification>  $classifications  by product
     * @param  list<int>  $awaitingCheckProductIds  a problem of the last check is already solved
     */
    public function __construct(
        public array $groups = [],
        public array $keysByProductId = [],
        public array $proposals = [],
        public array $dataStates = [],
        public array $classifications = [],
        public array $awaitingCheckProductIds = [],
    ) {}

    /** @return list<ProductChannelProblemGroup> */
    public function groupsForProduct(int $productId): array
    {
        return array_map(fn (string $key): ProductChannelProblemGroup => $this->groups[$key], $this->keysByProductId[$productId] ?? []);
    }

    /**
     * Products with the same number of problems of both colours share a place.
     *
     * @return list<list<int>>
     */
    public function productIdsFromWorst(): array
    {
        $places = [];

        foreach ($this->keysByProductId as $productId => $keys) {
            $blocking = count(array_filter($keys, fn (string $key): bool => $this->groups[$key]->isBlocking));
            $places[sprintf('%05d-%05d', $blocking, count($keys) - $blocking)][] = $productId;
        }

        krsort($places);

        return array_values($places);
    }

    /** @return list<int> */
    public function productIdsForFilter(string $filter, ?string $detail = null): array
    {
        if ($filter === 'proposals') {
            return array_keys($this->proposals);
        }

        $group = $this->groups[$filter] ?? null;

        return $detail === null || $detail === '' ? ($group->productIds ?? []) : ($group?->detail($detail)->productIds ?? []);
    }
}
