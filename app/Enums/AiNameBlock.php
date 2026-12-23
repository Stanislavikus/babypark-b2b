<?php

namespace App\Enums;

/** A part of a product name. */
enum AiNameBlock: string
{
    public const STANDARD = [self::Type, self::Brand, self::Model, self::Color, self::Tail];

    case Type = 'type';
    case Brand = 'brand';
    case Model = 'model';
    case Color = 'color';
    /** Set, size, weight and quantity. */
    case Tail = 'tail';
    case Sku = 'sku';

    public function label(): string
    {
        return __('ai.name_block.'.$this->value);
    }

    /** Written after a comma. */
    public function isDetail(): bool
    {
        return in_array($this, [self::Color, self::Tail], true);
    }
}
