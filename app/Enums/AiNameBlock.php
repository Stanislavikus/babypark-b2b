<?php

namespace App\Enums;

/** A part of a product name that every shop has. Any other part is a field of the matrix, written as "field:code". */
enum AiNameBlock: string
{
    public const STANDARD = [self::Type, self::Brand, self::Model, self::Extra, self::Color, self::Tail];

    /** Prefix of a part taken from a field of the matrix. */
    public const FIELD = 'field:';

    case Type = 'type';
    case Brand = 'brand';
    case Model = 'model';
    /** Words of the supplier no rule could place. */
    case Extra = 'extra';
    case Color = 'color';
    /** Set, size, weight and quantity. */
    case Tail = 'tail';
    case Sku = 'sku';

    public static function isBlock(mixed $block): bool
    {
        return is_string($block) && (self::tryFrom($block) !== null || preg_match('/^'.self::FIELD.'[a-z0-9_]{1,100}$/', $block) === 1);
    }

    /** Code of the matrix field, null for a standard part. */
    public static function fieldCode(string $block): ?string
    {
        return str_starts_with($block, self::FIELD) ? substr($block, strlen(self::FIELD)) : null;
    }

    public static function separator(string $block): AiNameSeparator
    {
        return in_array(self::tryFrom($block), [self::Color, self::Tail, null], true) ? AiNameSeparator::Comma : AiNameSeparator::Space;
    }

    public function label(): string
    {
        return __('ai.name_block.'.$this->value);
    }
}
