<?php

namespace App\Services\Catalog\VariantGroups;

/** A sellable variant: the only variant of a separate product or one of the variants of a common product. */
final readonly class GroupUnit
{
    /** @param array<string, GroupValue> $values by characteristic */
    public function __construct(
        public int $id,
        public ?string $sku,
        public ?string $barcode,
        public array $values,
    ) {}
}
