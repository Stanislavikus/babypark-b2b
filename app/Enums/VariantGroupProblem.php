<?php

namespace App\Enums;

/** What a person has to know before products become variants of one product. */
enum VariantGroupProblem: string
{
    /** The name and the card say different things. */
    case ValueConflict = 'value_conflict';
    /** Some products have no value the buyer chooses by. */
    case ChoiceMissing = 'choice_missing';
    case NothingToChoose = 'nothing_to_choose';
    case SameChoice = 'same_choice';
    /** The source calls them one product, the rule sees different ones. */
    case SourceDiffers = 'source_differs';
    /** The rule sees different models, but their names begin alike. */
    case SameBeginning = 'same_beginning';
    /** One source gives them different codes of the parent product. */
    case SourceSeparates = 'source_separates';
    case SeveralGroups = 'several_groups';
    /** The product type of the card is not the one the shop expects for this kind of product. */
    case CardTypeWrong = 'card_type_wrong';
    case CardTypesDiffer = 'card_types_differ';
    /** Nobody has said which product type of the card is right. */
    case CardTypeUnchecked = 'card_type_unchecked';
    case ReadFromName = 'read_from_name';
    case UnknownWords = 'unknown_words';
    case OutsideRule = 'outside_rule';
    /** A field of the common product has different values: only one of them can stay. */
    case SharedDiffers = 'shared_differs';
    /** May differ, but the platform keeps it only on the common product yet. */
    case NotOnVariant = 'not_on_variant';
    /** The buyer chooses by a characteristic that is not a list field of a variant. */
    case ChoiceNotVariantField = 'choice_not_variant_field';

    public function label(): string
    {
        return __('variant_groups.problem.'.$this->value);
    }

    /** A person has to decide; the rest is only to be checked. */
    public function needsDecision(): bool
    {
        return in_array($this, [
            self::ValueConflict, self::ChoiceMissing, self::NothingToChoose, self::SameChoice, self::SourceDiffers,
            self::SourceSeparates, self::SameBeginning,
            self::SeveralGroups, self::CardTypeWrong, self::CardTypesDiffer,
        ], true);
    }
}
