<?php

namespace App\Enums;

/** Why a product name is not ready. */
enum AiNameProblem: string
{
    /** Only a name composed earlier is left, and it is never taken apart again. */
    case NoSource = 'no_source';
    case NoType = 'no_type';
    case NoBrand = 'no_brand';
    case NoModel = 'no_model';
    case NoColor = 'no_color';
    case NoTail = 'no_tail';
    case NoSku = 'no_sku';
    /** A required field of the matrix is empty. */
    case NoField = 'no_field';
    case TypeUntranslated = 'type_untranslated';
    case ColorUntranslated = 'color_untranslated';
    case ColorConflict = 'color_conflict';
    case TooLong = 'too_long';
    /** The name is composed, but a person has to confirm it. */
    case TypeDisputed = 'type_disputed';
    /** A commercial colour name that is not in the dictionary yet. */
    case ColorUnknown = 'color_unknown';
    /** A commercial colour name in Latin letters, written as the supplier does. */
    case ColorKept = 'color_kept';
    /** The field has a colour the supplier name does not confirm. */
    case ColorUnconfirmed = 'color_unconfirmed';
    case ColorFieldDiffers = 'color_field_differs';
    case BrandFromName = 'brand_from_name';
    case ModelFromName = 'model_from_name';
    /** The supplier name states no type: it is taken from the card or from a page of the manufacturer. */
    case TypeFromCard = 'type_from_card';
    case ExtraWords = 'extra_words';
    /** Words without a translation: there is no name in the languages that need one. */
    case WordsUntranslated = 'words_untranslated';
    /** The dictionary shows a shorter type than the supplier wrote. */
    case TypeShortened = 'type_shortened';
    /** Values of variants differ, or some variants have none, but the buyer does not choose by them. */
    case FieldDiffers = 'field_differs';
    /** The buyer chooses by a value the rule has no place for. */
    case ChoiceOutsideRule = 'choice_outside_rule';
    /** Another product gets the same name. */
    case SameName = 'same_name';

    public static function missing(AiNameBlock $block): self
    {
        return self::from('no_'.$block->value);
    }

    public function label(): string
    {
        return __('ai.name_problem.'.$this->value);
    }

    /** The detail is a code of a field, not a text. */
    public function isAboutField(): bool
    {
        return in_array($this, [self::NoField, self::FieldDiffers, self::ChoiceOutsideRule], true);
    }

    /** Says where a part of the name came from, not that the name may be wrong. */
    public function isHarmless(): bool
    {
        return in_array($this, [self::BrandFromName, self::ModelFromName, self::ColorUnconfirmed, self::ColorFieldDiffers, self::ColorKept, self::TypeFromCard], true);
    }

    /** Some data is missing, so there is no name in at least one language. */
    public function isMissingData(): bool
    {
        return ! in_array($this, [
            self::TypeDisputed, self::ColorUnknown, self::ColorKept, self::ColorUnconfirmed, self::ColorFieldDiffers,
            self::BrandFromName, self::ModelFromName, self::TypeFromCard, self::ExtraWords, self::TooLong,
            self::WordsUntranslated, self::TypeShortened, self::SameName,
            self::FieldDiffers, self::ChoiceOutsideRule,
        ], true);
    }
}
