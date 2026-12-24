<?php

namespace App\Support\Sync\ProductChannel;

use App\Enums\ProductChannelProblemKind;
use App\Support\Catalog\ProductListDataStateSummary;
use App\Support\Sync\AdobeProductEffectiveClassification;

/**
 * The same problems of the same products, readable from both sides: by product and by problem.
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

    /** @return list<int> */
    public function productIdsOfKind(ProductChannelProblemKind $kind): array
    {
        $ids = [];

        foreach ($this->groups as $group) {
            if ($group->kind === $kind) {
                $ids += array_flip($group->productIds);
            }
        }

        return array_keys($ids);
    }

    /** @return list<int> */
    public function productIdsWithProposals(): array
    {
        return array_keys($this->proposals);
    }

    /** @return list<int> */
    public function productIdsForFilter(string $filter): array
    {
        if ($filter === 'proposals') {
            return $this->productIdsWithProposals();
        }

        if (str_starts_with($filter, 'kind:')) {
            $kind = ProductChannelProblemKind::tryFrom(substr($filter, 5));

            return $kind === null ? [] : $this->productIdsOfKind($kind);
        }

        return isset($this->groups[$filter]) ? $this->groups[$filter]->productIds : [];
    }
}
