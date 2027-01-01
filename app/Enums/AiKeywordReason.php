<?php

namespace App\Enums;

enum AiKeywordReason: string
{
    case Exception = 'exception';
    case ExactModel = 'exact_model';
    case TypeOfProduct = 'type_of_product';
    case Question = 'question';
    case CategoryPage = 'category_page';
    case OtherVariant = 'other_variant';
    case Duplicate = 'duplicate';
    case Noise = 'noise';
    case LanguageOff = 'language_off';
    case SourceOff = 'source_off';
    case StopWord = 'stop_word';
    case ForeignBrand = 'foreign_brand';
    case ForeignModel = 'foreign_model';
    case Irrelevant = 'irrelevant';
    case ZeroDemand = 'zero_demand';
    case LowDemand = 'low_demand';
    case IntentOff = 'intent_off';
    case KeptWithoutDemand = 'kept_without_demand';

    public function label(): string
    {
        return __('ai.keyword_reason.'.$this->value);
    }

    public function isAboutDemand(): bool
    {
        return $this === self::ZeroDemand || $this === self::LowDemand;
    }
}
