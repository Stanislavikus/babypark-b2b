<?php

namespace App\Enums;

/**
 * What the platform can prepare for the page of a product. One list for the product list, the card and the settings.
 * A rule that is still being made is shown but cannot be chosen (ADR-005).
 */
enum ContentRule: string
{
    case Description = 'description';
    case MetaTitle = 'meta_title';
    case MetaDescription = 'meta_description';
    case BuyerVoice = 'buyer_voice';
    case BuyerSummary = 'buyer_summary';
    case Faq = 'faq';
    case Keywords = 'keywords';
    case PhotoCaptions = 'photo_captions';
    case Competitors = 'competitors';

    public function isReady(): bool
    {
        return $this === self::BuyerVoice || $this->field() !== null;
    }

    /** The text this rule writes. Null when it collects something else or is not ready. */
    public function field(): ?LocalizedProductField
    {
        return match ($this) {
            self::Description => LocalizedProductField::Description,
            self::MetaTitle => LocalizedProductField::MetaTitle,
            self::MetaDescription => LocalizedProductField::MetaDescription,
            default => null,
        };
    }

    public function label(): string
    {
        return __('ai.texts.rules.'.$this->value);
    }

    public function hint(): string
    {
        return __('ai.texts.rule_hints.'.$this->value);
    }

    /** @return list<self> rules that write a text; only they are switched on and off in the settings */
    public static function texts(): array
    {
        return array_values(array_filter(self::cases(), static fn (self $rule): bool => $rule->field() !== null));
    }

    /** @return list<string> */
    public static function textValues(): array
    {
        return array_column(self::texts(), 'value');
    }
}
