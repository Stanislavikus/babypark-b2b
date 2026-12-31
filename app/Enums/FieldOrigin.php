<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/** How a field appeared. Who may change it is told by its scope, where it goes by its mappings. */
enum FieldOrigin: string implements HasColor, HasLabel
{
    case Platform = 'platform';
    case Connector = 'connector';
    case Manual = 'manual';
    case Unknown = 'unknown';

    public function getLabel(): string
    {
        return __('field_card.origins.'.$this->value);
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Platform => 'gray',
            self::Connector => 'info',
            self::Manual => 'success',
            self::Unknown => 'warning',
        };
    }
}
