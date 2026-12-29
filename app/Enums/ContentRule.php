<?php

namespace App\Enums;

/**
 * What the platform can prepare for the page of a product. One list for the product list, the card and the settings.
 * A rule that is still being made is shown but cannot be chosen (ADR-005).
 */
enum ContentRule: string
{
    /** Prepared from reviews and characteristics by BuyerVoiceTexts. */
    private const array OF_BUYERS = [self::BuyerSummary, self::Faq];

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
        return $this === self::BuyerVoice || in_array($this, self::switchable(), true);
    }

    /** A person starts it from the list or the card. What buyers say and the questions come from one work: collecting reviews. */
    public function isLaunched(): bool
    {
        return ! in_array($this, self::OF_BUYERS, true);
    }

    /** The same text goes to every channel, so the rules of a channel do not count. */
    public function isSharedByChannels(): bool
    {
        return in_array($this, self::OF_BUYERS, true);
    }

    /** The text ProductTextWriter writes by this rule. Null when something else prepares it or it is not ready. */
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

    /** @return list<self> switched on and off in the settings, in a set and for one product */
    public static function switchable(): array
    {
        return [...self::texts(), ...self::OF_BUYERS];
    }

    /** @return list<string> */
    public static function switchableValues(): array
    {
        return array_column(self::switchable(), 'value');
    }

    /** @return list<self> written by ProductTextWriter: they are reviewed in one list and may differ by channel */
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
