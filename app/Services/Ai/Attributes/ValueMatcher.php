<?php

namespace App\Services\Ai\Attributes;

use App\Support\Fields\MeasureUnits;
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

    /** What stands between the numbers of one size or range, which share the unit written once: «60 x 50 cm», «9 до 18 кг». */
    private const string TOGETHER = '/^\s*(?:[×xх*\/–—-]|до|to|bis|do)\s*$/iu';

    /** Weight and age are rounded when they are brought from one system to another: 50 lb is 22.7 kg. */
    private const float CONVERTED = 0.012;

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
     * Whether a quote carries the number of the field: as written, or in another unit of the same measure (7 kg and 7000 g,
     * 3 years and 36 months, 50 lbs and 22.7 kg). A number in a unit of something else proves nothing: 7 kg is neither 70 cm
     * nor 70 kg. A number without any unit counts only as written. Units and factors are those of MeasureUnits.
     */
    public function numberIsIn(AttributeField $field, string $number, string $quote): bool
    {
        $wanted = (float) $number;
        // A field without a unit takes the usual ones of what its name measures: a screen in inches, a weight in no pounds.
        $units = $field->unit !== null ? [$field->unit] : MeasureUnits::suggestions([$field->label]);

        foreach ($this->numbersIn($quote, $units) as [$readings, $written]) {
            foreach ($readings as $stated) {
                if (($written === null || $units === []) && self::same($stated, $wanted)) {
                    return true;
                }
                foreach ($written === null ? [] : $units as $unit) {
                    $own = array_values(array_intersect($written, [$unit, ...MeasureUnits::comparable($unit)]));
                    // A spelling with two meanings inside one measure is not read.
                    $converted = count($own) === 1 ? MeasureUnits::convert($stated, $own[0], $unit) : null;
                    if ($converted !== null && (self::same($converted, $wanted)
                        || (! self::isDecimalStep($own[0], $unit) && abs($converted - $wanted) <= self::CONVERTED * abs($wanted)))) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * The numbers of a text with the units written at them, after the number or in the words before it («Weight (kg): 7»).
     *
     * @param  list<string>  $units  units of the field
     * @return list<array{list<float>, list<string>|null}> readings of the number, units its word may mean; null without a unit
     */
    private function numbersIn(string $text, array $units): array
    {
        // "1½" is 1.5.
        $text = (string) preg_replace_callback('/(\d*)([¼½¾])/u', static fn (array $m): string => (string) ((float) $m[1] + ['¼' => 0.25, '½' => 0.5, '¾' => 0.75][$m[2]]), $text);
        preg_match_all('/\d+(?:[\s\x{00A0}\x{202F}.,]\d+)*/u', $text, $found, PREG_OFFSET_CAPTURE);
        $tokens = $found[0];
        $result = [];
        $next = null;
        for ($i = count($tokens) - 1; $i >= 0; $i--) {
            [$token, $at] = $tokens[$i];
            $end = $at + strlen($token);
            $isJoined = isset($tokens[$i + 1]) && preg_match(self::TOGETHER, substr($text, $end, $tokens[$i + 1][1] - $end)) === 1;
            $next = MeasureUnits::after(substr($text, $end), $units) ?? ($isJoined ? $next : null);
            $result[$i] = [$this->readings($token), $next];
        }
        ksort($result);

        // «Size, mm: 650 x 500»: the unit before the first number belongs to the numbers after it that have none.
        $before = null;
        foreach ($tokens as $i => [$token, $at]) {
            $start = $i === 0 ? 0 : $tokens[$i - 1][1] + strlen($tokens[$i - 1][0]);
            $between = substr($text, $start, $at - $start);
            if ($i === 0 || preg_match(self::TOGETHER, $between) !== 1) {
                $before = MeasureUnits::fromLabels([$between]);
            }
            $result[$i][1] ??= $before === null ? null : [$before];
        }

        return $result;
    }

    /** @return list<float> "1 250" may be one number or two, "1,800" may be 1800 or 1.8: every reading is tried */
    private function readings(string $token): array
    {
        $readings = [];
        foreach ([$token, ...preg_split('/[\s\x{00A0}\x{202F}]+/u', $token)] as $part) {
            $read = $this->number((string) $part);
            if ($read !== null) {
                $readings[] = (float) $read;
            }
            if (preg_match('/^\d{1,3}(?:[.,]\d{3})+$/', (string) $part) === 1) {
                $readings[] = (float) preg_replace('/[.,]/', '', (string) $part);
            }
        }

        return $readings;
    }

    private static function same(float $one, float $other): bool
    {
        return abs($one - $other) <= 1e-9 * max(1.0, abs($other));
    }

    /** Grams and kilograms: nothing is rounded between them. */
    private static function isDecimalStep(string $from, string $to): bool
    {
        $factor = (float) MeasureUnits::convert(1.0, $from, $to);

        return $factor > 0 && abs(log10($factor) - round(log10($factor))) < 1e-9;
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
