<?php

namespace App\Support\Sync\ProductChannel;

use App\Enums\ProductChannelProblemKind;

/** A value of the channel proposed instead of the current one. A person accepts it; it changes nothing by itself. */
final readonly class ProductChannelProposal
{
    public function __construct(
        public int $productId,
        public ProductChannelProblemKind $kind,
        public ?string $currentLabel,
        public string $proposedValue,
        public string $proposedLabel,
        public string $reason,
        public ?int $masterCategoryId = null,
        public ?string $masterCategoryName = null,
    ) {}

    public function identity(): string
    {
        return implode('|', [$this->productId, $this->kind->value, $this->proposedValue]);
    }
}
