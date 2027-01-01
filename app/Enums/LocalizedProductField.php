<?php

namespace App\Enums;

use App\Support\Fields\FieldLimits;

/**
 * Product core text fields that carry per-locale values
 * (docs/03-DOMAIN_MODEL.md → "Multilingual product content").
 */
enum LocalizedProductField: string
{
    case Name = 'name';
    case Description = 'description';
    case MetaTitle = 'meta_title';
    case MetaDescription = 'meta_description';
    case BuyerSummary = 'buyer_summary';
    case Faq = 'faq';

    /** Scalar column = primary-locale projection (never a value source for export). */
    public function projectionColumn(): string
    {
        return $this->value;
    }

    public function translationsColumn(): string
    {
        return $this->value.'_translations';
    }

    /** Key of the existing F-1 limit (App\Support\Fields\FieldLimits). */
    public function limitCode(): string
    {
        return match ($this) {
            self::Name => FieldLimits::CODE_NAME,
            self::Description => FieldLimits::CODE_DESCRIPTION,
            self::MetaTitle => FieldLimits::CODE_META_TITLE,
            self::MetaDescription => FieldLimits::CODE_META_DESCRIPTION,
            self::BuyerSummary => FieldLimits::CODE_BUYER_SUMMARY,
            self::Faq => FieldLimits::CODE_FAQ,
        };
    }

    /** `products.name` is NOT NULL: its projection must never be emptied. */
    public function projectionIsRequired(): bool
    {
        return $this === self::Name;
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(static fn (self $field): string => $field->value, self::cases());
    }
}
