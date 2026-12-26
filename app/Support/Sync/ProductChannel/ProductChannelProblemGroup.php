<?php

namespace App\Support\Sync\ProductChannel;

use App\Enums\ProductChannelProblemKind;

/** One problem and all products of the channel that have it. */
final readonly class ProductChannelProblemGroup
{
    /**
     * @param  list<int>  $productIds
     * @param  list<ProductChannelProblemDetail>  $details  e.g. the empty fields; never problems of their own, a shop has hundreds
     */
    public function __construct(
        public string $key,
        public ProductChannelProblemKind $kind,
        public string $title,
        public bool $isBlocking,
        public array $productIds,
        public int $proposalCount = 0,
        public array $details = [],
    ) {}

    public function detail(?string $label): ?ProductChannelProblemDetail
    {
        foreach ($this->details as $detail) {
            if ($detail->label === $label) {
                return $detail;
            }
        }

        return null;
    }

    /** @return list<ProductChannelProblemDetail> */
    public function detailsForProduct(int $productId): array
    {
        return array_values(array_filter(
            $this->details,
            static fn (ProductChannelProblemDetail $detail): bool => in_array($productId, $detail->productIds, true),
        ));
    }

    /** @return array{key: string, kind: string, title: string, blocking: bool, count: int, proposals: int, has_details: bool} */
    public function toSummary(): array
    {
        return [
            'key' => $this->key,
            'kind' => $this->kind->value,
            'title' => $this->title,
            'blocking' => $this->isBlocking,
            'count' => count($this->productIds),
            'proposals' => $this->proposalCount,
            'has_details' => $this->details !== [],
        ];
    }
}
