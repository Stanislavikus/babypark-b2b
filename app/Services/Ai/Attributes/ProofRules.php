<?php

namespace App\Services\Ai\Attributes;

/**
 * Under which rules and settings a value was proven. A proof is worth something only while they stay the same: a value that
 * was confirmed before a rule became stricter must not reach a card by the common button.
 */
final class ProofRules
{
    /** Raise it with every change of what proves a value; a test fails when the code of the rules changes without it. */
    public const int VERSION = 5;

    public static function of(AttributeField $field): string
    {
        $words = $field->otherMeasures;
        sort($words);

        // Plain numbers are read from the page by code; everything else may rest on the second model.
        $checker = $field->isNumber() && $field->options === [] ? [] : [QuoteCheck::VERSION];

        return sha1(json_encode([self::VERSION, self::rule(), $field->type, $field->unit, $field->tolerance, $field->safety, $words, $field->part, $field->limited, ...$checker], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION));
    }

    /** With which settings the words of a page were turned into a value: in another unit the same number is another weight. */
    public static function reading(AttributeField $field): string
    {
        return $field->type.'|'.$field->unit;
    }

    /** With which settings the quotes were checked, by code and by the second model. After a change they are checked again on the page. */
    public static function checking(AttributeField $field): string
    {
        return substr(sha1(json_encode([self::VERSION, QuoteCheck::VERSION, self::reading($field), $field->otherMeasures, $field->endsElsewhere, $field->part, $field->limited], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)), 0, 12);
    }

    public static function rule(): string
    {
        return (string) config('ai_gateway.characteristics_rule');
    }
}
