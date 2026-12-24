<?php

namespace App\Services\Catalog\VariantGroups;

use App\Services\Ai\Names\NameFacts;
use App\Services\Ai\Names\NameProduct;

/** A product as the grouping sees it. */
final readonly class GroupItem
{
    /**
     * @param  string|null  $typeId  kind of product: a word of the shop dictionary or a product type of the card
     * @param  array<string, GroupValue>  $values  by characteristic
     * @param  list<GroupUnit>  $units
     * @param  string|null  $sourceGroup  the same for products their source calls variants of one product
     * @param  GroupValue|null  $sourceCode  code of the parent product; the key holds the source too, a code means nothing outside it
     * @param  list<string>  $axes  declared choices of a product that already has variants
     * @param  list<string>  $unknownWords  words of the name no rule can place
     */
    public function __construct(
        public int $id,
        public NameProduct $product,
        public NameFacts $facts,
        public ?string $typeId,
        public array $values,
        public array $units,
        public ?string $image = null,
        public ?string $cardTypeId = null,
        public ?string $cardType = null,
        public ?string $sourceGroup = null,
        public ?GroupValue $sourceCode = null,
        public array $axes = [],
        public array $unknownWords = [],
    ) {}

    /** Already a common product with variants. */
    public function isGroup(): bool
    {
        return count($this->units) > 1 || $this->axes !== [];
    }
}
