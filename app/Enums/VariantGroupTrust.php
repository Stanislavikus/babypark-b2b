<?php

namespace App\Enums;

/** Which value is used when the supplier name and the card disagree. The disagreement is shown in any case. */
enum VariantGroupTrust: string
{
    case Card = 'card';
    case Name = 'name';

    public function label(): string
    {
        return __('variant_groups.trust.'.$this->value);
    }
}
