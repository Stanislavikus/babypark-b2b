<?php

namespace App\Enums;

enum AiProcessVersionStatus: string
{
    case Draft = 'draft';
    case Active = 'active';
    case Archived = 'archived';

    public function label(): string
    {
        return __('ai.version_status.'.$this->value);
    }

    public function color(): string
    {
        return match ($this) {
            self::Draft => 'warning',
            self::Active => 'success',
            self::Archived => 'gray',
        };
    }
}
