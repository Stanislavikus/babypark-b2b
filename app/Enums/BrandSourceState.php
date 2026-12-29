<?php

namespace App\Enums;

enum BrandSourceState: string
{
    case Proposed = 'proposed';
    /** Only these pages count as pages of the manufacturer. */
    case Confirmed = 'confirmed';
    /** Kept, so that the address is not proposed again. */
    case Rejected = 'rejected';

    public function label(): string
    {
        return __('brand_card.source_state.'.$this->value);
    }

    public function color(): string
    {
        return match ($this) {
            self::Proposed => 'warning',
            self::Confirmed => 'success',
            self::Rejected => 'gray',
        };
    }
}
