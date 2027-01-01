<?php

namespace App\Support\Sync\ProductChannel;

use App\Enums\ProductChannelProblemKind;

/** Turns "this product has this problem" into both readings: problems of a product, products of a problem. */
final class ProductChannelProblemCollector
{
    /** @var array<string, array{kind: ProductChannelProblemKind, title: string, blocking: bool}> */
    private array $problems = [];

    /** @var array<string, array<int, true>> */
    private array $productIds = [];

    /** @var array<string, array<string, ProductChannelProblemDetail>> by problem and detail */
    private array $details = [];

    /** @var array<string, array<string, array<int, true>>> */
    private array $detailProductIds = [];

    public function add(
        int $productId,
        string $key,
        ProductChannelProblemKind $kind,
        string $title,
        bool $isBlocking,
        ?ProductChannelProblemDetail $detail = null,
    ): void {
        $this->problems[$key] ??= [
            'kind' => $kind,
            'title' => $title,
            'blocking' => $isBlocking,
        ];
        $this->productIds[$key][$productId] = true;

        if ($detail !== null) {
            // The product type and the channel may name the same field; for a person it is one.
            $detailKey = mb_strtolower($detail->label);
            $this->details[$key][$detailKey] ??= $detail;
            $this->detailProductIds[$key][$detailKey][$productId] = true;
        }
    }

    /**
     * What stops the most products comes first.
     *
     * @param  array<int, array<string, ProductChannelProposal>>  $proposals
     * @return array<string, ProductChannelProblemGroup>
     */
    public function groups(array $proposals): array
    {
        $groups = [];

        foreach ($this->sortedKeys() as $key) {
            $problem = $this->problems[$key];
            $ids = array_keys($this->productIds[$key]);

            $groups[$key] = new ProductChannelProblemGroup(
                key: $key,
                kind: $problem['kind'],
                title: $problem['title'],
                isBlocking: $problem['blocking'],
                productIds: $ids,
                proposalCount: count(array_filter($ids, static fn (int $id): bool => ($proposals[$id][$problem['kind']->value] ?? null)?->canBeConfirmedInBulk() === true)),
                details: $this->detailsOf($key),
            );
        }

        return $groups;
    }

    /** @return list<ProductChannelProblemDetail> the most frequent first */
    private function detailsOf(string $key): array
    {
        $details = [];

        foreach ($this->details[$key] ?? [] as $detailKey => $detail) {
            $details[] = $detail->forProducts(array_keys($this->detailProductIds[$key][$detailKey]));
        }

        usort($details, static fn (ProductChannelProblemDetail $left, ProductChannelProblemDetail $right): int => [
            -count($left->productIds), $left->label,
        ] <=> [
            -count($right->productIds), $right->label,
        ]);

        return $details;
    }

    /** @return array<int, list<string>> */
    public function keysByProductId(): array
    {
        $keys = [];

        foreach ($this->sortedKeys() as $key) {
            foreach (array_keys($this->productIds[$key]) as $productId) {
                $keys[$productId][] = $key;
            }
        }

        return $keys;
    }

    /** @return list<string> */
    private function sortedKeys(): array
    {
        $keys = array_keys($this->problems);
        usort($keys, fn (string $left, string $right): int => [
            ! $this->problems[$left]['blocking'], -count($this->productIds[$left]), $this->problems[$left]['title'],
        ] <=> [
            ! $this->problems[$right]['blocking'], -count($this->productIds[$right]), $this->problems[$right]['title'],
        ]);

        return $keys;
    }
}
