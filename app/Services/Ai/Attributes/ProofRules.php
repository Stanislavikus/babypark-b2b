<?php

namespace App\Services\Ai\Attributes;

/**
 * Under which rules and settings a value was proven. A proof is worth something only while they stay the same: a value that
 * was confirmed before a rule became stricter must not reach a card by the common button.
 */
final class ProofRules
{
    /** Raise it with every change of what proves a value; a test fails when the code of the rules changes without it. */
    public const int VERSION = 2;

    public static function of(AttributeField $field): string
    {
        $words = $field->otherMeasures;
        sort($words);

        return sha1(json_encode([self::VERSION, self::rule(), $field->type, $field->unit, $field->tolerance, $field->safety, $words, $field->part, $field->limited], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION));
    }

    public static function rule(): string
    {
        return (string) config('ai_gateway.characteristics_rule');
    }
}
