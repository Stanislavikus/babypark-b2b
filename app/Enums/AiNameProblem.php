<?php

namespace App\Enums;

/** Why a product name is not ready. */
enum AiNameProblem: string
{
    case NoType = 'no_type';
    case NoBrand = 'no_brand';
    case NoModel = 'no_model';
    case NoColor = 'no_color';
    case NoTail = 'no_tail';
    case NoSku = 'no_sku';
    case TypeUntranslated = 'type_untranslated';
    case ColorUntranslated = 'color_untranslated';
    case ColorConflict = 'color_conflict';
    case TooLong = 'too_long';
    /** The name is composed, but a person has to confirm it. */
    case BrandFromName = 'brand_from_name';
    case ModelFromName = 'model_from_name';
    case ExtraWords = 'extra_words';

    public static function missing(AiNameBlock $block): self
    {
        return self::from('no_'.$block->value);
    }

    public function label(): string
    {
        return __('ai.name_problem.'.$this->value);
    }

    /** Some data is missing, so there is no name in at least one language. */
    public function isMissingData(): bool
    {
        return ! in_array($this, [self::BrandFromName, self::ModelFromName, self::ExtraWords, self::TooLong], true);
    }
}
