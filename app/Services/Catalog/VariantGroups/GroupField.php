<?php

namespace App\Services\Catalog\VariantGroups;

/** A field of the matrix that can be compared. */
final readonly class GroupField
{
    /**
     * @param  bool  $onVariant  every variant can keep its own value
     * @param  bool  $isList  a variant field with a list of values, so channels can offer it as a choice
     * @param  bool  $isLongText  only told that it differs, never a characteristic of a rule
     */
    public function __construct(
        public string $label,
        public bool $onVariant,
        public bool $isList,
        public bool $isLongText,
    ) {}
}
