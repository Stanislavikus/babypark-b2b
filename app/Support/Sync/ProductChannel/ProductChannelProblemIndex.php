<?php

namespace App\Support\Sync\ProductChannel;

use App\Enums\ProductChannelProposalLevel;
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
        $level = self::levelOfFilter($filter);

        if ($level !== null) {
            return array_values(array_filter(
                $this->productIdsOfLevel($level),
                fn (int $id): bool => $detail === null || $detail === '' || array_filter(
                    $this->proposals[$id] ?? [],
                    static fn (ProductChannelProposal $proposal): bool => $proposal->level === $level && $proposal->decision() === $detail,
                ) !== [],
            ));
        }

        $group = $this->groups[$filter] ?? null;

        return $detail === null || $detail === '' ? ($group->productIds ?? []) : ($group?->detail($detail)->productIds ?? []);
    }

    public static function levelOfFilter(?string $filter): ?ProductChannelProposalLevel
    {
        return str_starts_with((string) $filter, 'level:') ? ProductChannelProposalLevel::tryFrom(substr((string) $filter, 6)) : null;
    }

    /**
     * What the platform cannot answer is a question for a person, with a contradicting proposal or without any.
     *
     * @return list<int>
     */
    public function productIdsOfLevel(ProductChannelProposalLevel $level): array
    {
        if ($level !== ProductChannelProposalLevel::Individual) {
            return array_keys($this->proposalsOfLevel($level));
        }

        return array_keys(array_filter($this->keysByProductId, fn (array $keys, int $productId): bool => array_filter(
            $keys,
            fn (string $key): bool => $this->groups[$key]->isBlocking
                && ($this->proposals[$productId][$this->groups[$key]->kind->value] ?? null)?->canBeConfirmedInBulk() !== true,
        ) !== [], ARRAY_FILTER_USE_BOTH));
    }

    /** @return array<int, array<string, ProductChannelProposal>> by product and kind */
    public function proposalsOfLevel(ProductChannelProposalLevel $level): array
    {
        return array_filter(array_map(
            static fn (array $byKind): array => array_filter($byKind, static fn (ProductChannelProposal $proposal): bool => $proposal->level === $level),
            $this->proposals,
        ));
    }

    /**
     * The same change for the same reason is one decision, the largest first.
     *
     * @return array<string, array{proposal: ProductChannelProposal, count: int}>
     */
    public function decisionsOfLevel(ProductChannelProposalLevel $level): array
    {
        $decisions = [];

        foreach ($this->proposalsOfLevel($level) as $byKind) {
            foreach ($byKind as $proposal) {
                $decisions[$proposal->decision()] ??= ['proposal' => $proposal, 'count' => 0];
                $decisions[$proposal->decision()]['count']++;
            }
        }

        uasort($decisions, static fn (array $left, array $right): int => $right['count'] <=> $left['count']);

        return $decisions;
    }
}
