<?php

namespace App\Support\Sync\ProductChannel;

/** What exactly is wrong inside one problem: an empty field, a value without a mapping. */
final readonly class ProductChannelProblemDetail
{
    /** @param  list<int>  $productIds */
    public function __construct(
        public string $label,
        public ?string $actionLabel = null,
        public ?string $actionUrl = null,
        public array $productIds = [],
    ) {}

    /** @param  list<int>  $productIds */
    public function forProducts(array $productIds): self
    {
        return new self($this->label, $this->actionLabel, $this->actionUrl, $productIds);
    }
}
