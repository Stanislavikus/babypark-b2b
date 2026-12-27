<?php

namespace App\Services\Ai\Attributes;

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

    /** Pounds and ounces after a number: outside their own system nobody keeps a weight in them. */
    private const string POUNDS = '(?:lbs?|pounds?|oz|ounces?|фунт\p{L}*|унці\p{L}*|унци\p{L}*)(?!\p{L})';

    /** Inches after a number, but not «2 in 1». */
    private const string INCHES = '(?:[″"]|(?:inch(?:es)?|дюйм\p{L}*)(?!\p{L})|in(?!\p{L})(?!\s+[\p{L}\d]))';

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

    /**
     * Two values that do not contradict each other: a rounded number, or an option that says the same with fewer details
     * («Hook» and «Hook with a lock»).
     */
    public function agree(AttributeField $field, string $one, string $other): bool
    {
        if ($field->options === []) {
            return $field->isNumber() && abs((float) $one - (float) $other) <= self::ROUNDING * max(abs((float) $one), abs((float) $other));
        }
        [$first, $second] = array_map(static function (string $code) use ($field): array {
            preg_match_all('/[\p{L}\d+]+/u', mb_strtolower($field->options[$code] ?? $code), $found);

            return $found[0];
        }, [$one, $other]);
        $more = [...array_diff($first, $second), ...array_diff($second, $first)];

        // A number is never a mere detail: «Group 1» and «Group 1 2 3» are different values.
        return (array_diff($first, $second) === [] || array_diff($second, $first) === []) && preg_grep('/\d/', $more) === [];
    }

    private function option(AttributeField $field, string $value): ?string
    {
        if (isset($field->options[$value])) {
            return $value;
        }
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

    /**
     * Whether a quote carries the number, as written or in another unit of the same measure (7 kg and 7000 g, 65 cm and
     * 650 mm, 3 years and 36 months). A number that stands only in words ("from birth") is not found: it stays a candidate without proof.
     * «50 lbs» proves 22.7 and not 50, unless the name of the field asks for pounds. Inches are refused as written only when
     * the name of the field asks for a metric unit: wheels and screens are measured in inches everywhere.
     */
    public function numberIsIn(string $number, string $quote, string $label = ''): bool
    {
        // "1½" is 1.5.
        $quote = (string) preg_replace_callback('/(\d*)([¼½¾])/u', static fn (array $m): string => (string) ((float) $m[1] + ['¼' => 0.25, '½' => 0.5, '¾' => 0.75][$m[2]]), $quote);
        preg_match_all('/\d+(?:[\s\x{00A0}\x{202F}.,]\d+)*/u', $quote, $found, PREG_OFFSET_CAPTURE);
        $foreign = self::foreignUnit($label);
        $stated = [];
        $converted = [];
        foreach ($found[0] as [$token, $at]) {
            if ($foreign !== null && preg_match('/^\s*-?\s*'.$foreign.'/iu', substr($quote, $at + strlen($token))) === 1) {
                $converted[] = (float) $this->number((string) preg_replace('/^.*[\s\x{00A0}\x{202F}]/u', '', $token));

                continue;
            }
            // "1 250" may be one number or two, "1,800" may be 1800 or 1.8: every reading is tried.
            foreach ([$token, ...preg_split('/[\s\x{00A0}\x{202F}]+/u', $token)] as $part) {
                $read = $this->number((string) $part);
                if ($read !== null) {
                    $stated[] = (float) $read;
                }
                if (preg_match('/^\d{1,3}(?:[.,]\d{3})+$/', (string) $part) === 1) {
                    $stated[] = (float) preg_replace('/[.,]/', '', (string) $part);
                }
            }
        }

        foreach ($stated as $candidate) {
            foreach ([1, 10, 100, 1000, 0.1, 0.01, 0.001] as $factor) {
                if (abs($candidate * $factor - (float) $number) <= 1e-9 * max(1.0, abs((float) $number))) {
                    return true;
                }
            }
        }
        foreach ([...$stated, ...$converted] as $candidate) {
            // Years and months, pounds and inches: such a conversion is rounded.
            foreach ([12, 1 / 12, 0.4536, 2.54] as $factor) {
                if ($candidate > 0 && abs($candidate * $factor - (float) $number) <= 0.012 * abs((float) $number)) {
                    return true;
                }
            }
        }

        return false;
    }

    /** The unit whose number is another number for this field, as a pattern; null when every number may stand as written. */
    private static function foreignUnit(string $label): ?string
    {
        $names = static fn (string $unit): bool => preg_match('/(?<!\p{L})'.$unit.'/iu', $label) === 1;
        $units = array_filter([
            $names(self::POUNDS) ? null : self::POUNDS,
            $names('(?:mm|cm|m|мм|см|м)(?!\p{L})') ? self::INCHES : null,
        ]);

        return $units === [] ? null : '(?:'.implode('|', $units).')';
    }

    /** "22 999,50", "1.250,5", "12.1 кг" is not a number: units belong to the field, not to the value. */
    private function number(string $value): ?string
    {
        $compact = (string) preg_replace('/[\s\x{00A0}\x{202F}]/u', '', $value);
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
