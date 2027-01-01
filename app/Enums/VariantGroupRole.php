<?php

namespace App\Enums;

/** What a characteristic does when separate products are compared as variants of one product. */
enum VariantGroupRole: string
{
    /** Equal for all variants: it says that this is the same product. */
    case Match = 'match';
    /** The buyer chooses by it. */
    case Choose = 'choose';
    /** Every variant may have its own value, and it is not a choice: weight, box size. */
    case Differ = 'differ';
    /** Takes no part in the comparison. */
    case Ignore = 'ignore';

    public function label(): string
    {
        return __('variant_groups.role.'.$this->value);
    }

    public function hint(): string
    {
        return __('variant_groups.role_hint.'.$this->value);
    }
}
