<?php

namespace App\Support\Sync\ProductChannel;

use App\Enums\ProductChannelProblemKind;

/** Turns "this product has this problem" into both readings: problems of a product, products of a problem. */
final class ProductChannelProblemCollector
{
    /** @var array<string, array{kind: ProductChannelProblemKind, title: string, blocking: bool, action_label: ?string, action_url: ?string}> */
    private array $problems = [];

    /** @var array<string, array<int, true>> */
    private array $productIds = [];

    public function has(string $key): bool
    {
        return isset($this->problems[$key]);
    }

    public function add(
        int $productId,
        string $key,
        ProductChannelProblemKind $kind,
        string $title,
        bool $isBlocking,
        ?string $actionLabel = null,
        ?string $actionUrl = null,
    ): void {
        $this->problems[$key] ??= [
            'kind' => $kind,
            'title' => $title,
            'blocking' => $isBlocking,
            'action_label' => $actionLabel,
            'action_url' => $actionUrl,
        ];
        $this->addKnown($productId, $key);
    }

    public function addKnown(int $productId, string $key): void
    {
        $this->productIds[$key][$productId] = true;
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
                proposalCount: count(array_filter($ids, static fn (int $id): bool => isset($proposals[$id][$problem['kind']->value]))),
                actionLabel: $problem['action_label'],
                actionUrl: $problem['action_url'],
            );
        }

        return $groups;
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
