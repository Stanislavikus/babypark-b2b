<?php

namespace App\Services\Ai\Attributes;

use App\Models\FieldDefinition;
use Locale;
use ResourceBundle;

/**
 * Turns a value as a page states it into the value the field can keep: the code of an option, or a plain number.
 * Nothing here knows a trade, a brand or a shop: spaces and letter case are ignored, a number may be written in any
 * usual way, and a list of countries is matched in any language by the standard names of the countries.
 */
final class ValueMatcher
{
    private const float ROUNDING = 0.03;

    /** @var array<string, string>|null normalised name of a country in any language => its code */
    private static ?array $countries = null;

    /** The value in the form the field keeps, or null when the field cannot take it. */
    public function match(AttributeField $field, string $value): ?string
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }
        if ($field->options !== []) {
            return $this->option($field, $value);
        }

        if ($field->type === 'boolean') {
            return match (true) {
                EvidenceReader::is('yes', $value) => '1',
                EvidenceReader::is('no', $value) => '0',
                default => null,
            };
        }

        return $field->isNumber() ? $this->number($value) : self::plain($value);
    }

    /** Text as it is compared between two sites. */
    public static function plain(string $text): string
    {
        return trim((string) preg_replace('/[\s\x{00A0}\x{202F}]+/u', ' ', mb_strtolower($text)), " \t\n\r\0\x0B.,;:");
    }

    /** Only the words and numbers: a quote is the same whatever signs stand between them. */
    public static function words(string $text): string
    {
        return trim((string) preg_replace('/[^\p{L}\d]+/u', ' ', mb_strtolower($text)));
    }

    /** A file names the options in its own language, whatever language the person works in. */
    public function matchAnyLanguage(FieldDefinition $definition, string $value): ?string
    {
        $languages = [];
        foreach ((array) ($definition->validation_rules['options'] ?? []) as $option) {
            $languages += is_array($option) ? (array) ($option['labels'] ?? []) : [];
        }
        foreach ([app()->getLocale(), ...array_keys($languages)] as $language) {
            $found = $this->match(AttributeFields::field($definition, false, [], (string) $language), $value);
            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }

    /**
     * Two values that do not contradict each other: a rounded number, or an option that says the same with fewer details
     * («Hook» and «Hook with a lock»).
     */
    public function agree(AttributeField $field, string $one, string $other): bool
    {
        if ($field->options === []) {
            return $field->isNumber() && abs((float) $one - (float) $other) <= self::ROUNDING * max(abs((float) $one), abs((float) $other));
        }

        return self::hasTheWordsOf($field, $one, $other) || self::hasTheWordsOf($field, $other, $one);
    }

    /** The option says the same as the other one and adds something: «Hook with a lock» to «Hook». */
    public function details(AttributeField $field, string $option, string $other): bool
    {
        return $option !== $other && $field->options !== [] && self::hasTheWordsOf($field, $option, $other) && ! self::hasTheWordsOf($field, $other, $option);
    }

    private static function hasTheWordsOf(AttributeField $field, string $option, string $other): bool
    {
        [$first, $second] = array_map(static function (string $code) use ($field): array {
            preg_match_all('/[\p{L}\d+]+/u', mb_strtolower($field->options[$code] ?? $code), $found);

            return $found[0];
        }, [$option, $other]);

        // A number is never a mere detail: «Group 1» and «Group 1 2 3» are different values.
        return array_diff($second, $first) === [] && preg_grep('/\d/', array_diff($first, $second)) === [];
    }

    private function option(AttributeField $field, string $value): ?string
    {
        // Models see only the names. A code is no answer: under the code «4» may stand «6 wheels».
        $wanted = self::plain($value);
        foreach ($field->options as $code => $label) {
            if (self::plain($label) === $wanted) {
                return (string) $code;
            }
        }

        $country = self::countries()[$wanted] ?? null;
        if ($country === null) {
            return null;
        }
        foreach ($field->options as $code => $label) {
            if ((self::countries()[self::plain($label)] ?? null) === $country) {
                return (string) $code;
            }
        }

        return null;
    }

    /** "22 999,50", "1.250,5", "12.1 кг" is not a number: units belong to the field, not to the value. */
    private function number(string $value): ?string
    {
        $compact = (string) preg_replace('/[\s\x{00A0}\x{202F}]/u', '', $value);
        $compact = (string) preg_replace(['/^[−–—]/u', '/^\+/'], ['-', ''], $compact);
        if (preg_match('/^-?\d{1,3}(?:[.,]\d{3})+(?:[.,]\d{1,2})?$/', $compact) === 1 && preg_match('/^-?\d+[.,]\d{3}$/', $compact) !== 1) {
            // Groups of three digits: the last separator is the decimal one only when fewer than three digits follow it.
            $decimals = preg_match('/[.,](\d{1,2})$/', $compact, $found) === 1 ? '.'.$found[1] : '';
            $compact = preg_replace('/[.,]/', '', $decimals === '' ? $compact : substr($compact, 0, -strlen($decimals))).$decimals;
        }
        $compact = str_replace(',', '.', (string) $compact);
        if (preg_match('/^-?\d+(?:\.\d+)?$/', $compact) !== 1) {
            return null;
        }

        return str_contains($compact, '.') ? rtrim(rtrim($compact, '0'), '.') : $compact;
    }

    /** @return array<string, string> */
    private static function countries(): array
    {
        if (self::$countries !== null) {
            return self::$countries;
        }
        self::$countries = [];
        if (! class_exists(Locale::class) || ! class_exists(ResourceBundle::class)) {
            return self::$countries;
        }

        $locales = ResourceBundle::getLocales('') ?: [];
        $regions = array_unique(array_filter(array_map(Locale::getRegion(...), $locales), static fn (?string $region): bool => preg_match('/^[A-Z]{2}$/', (string) $region) === 1));
        $languages = array_unique(array_map(Locale::getPrimaryLanguage(...), $locales));
        foreach ($regions as $region) {
            foreach ($languages as $language) {
                $name = Locale::getDisplayRegion('und_'.$region, $language);
                if ($name !== '' && $name !== $region) {
                    self::$countries[self::plain($name)] ??= $region;
                }
            }
        }

        return self::$countries;
    }
}
