<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/** Where the unit of a numeric field comes from. Only a missing one needs a person. */
enum MeasureOrigin: string implements HasColor, HasLabel
{
    case Chosen = 'chosen';
    case Platform = 'platform';
    case Label = 'label';
    case NotNeeded = 'not_needed';
    case Missing = 'missing';

    public function getLabel(): string
    {
        return __('field_measure.origins.'.$this->value);
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Chosen => 'info',
            self::Label => 'success',
            self::Platform, self::NotNeeded => 'gray',
            self::Missing => 'warning',
        };
    }
}
