<?php

namespace App\Support\Fields;

use InvalidArgumentException;
use MessageFormatter;
use Throwable;

/**
 * The only table of units of measure. The units and the ways suppliers write them are data (resources/data/measure_units.php);
 * names in any language and factors come from Unicode CLDR through ICU of PHP.
 */
final class MeasureUnits
{
    /** A person has decided that the number has no unit. */
    public const NONE = 'none';

    /** Units of the platform's own columns, whose names are fixed. */
    public const OF_COLUMNS = [
        'net_weight' => 'kg', 'gross_weight' => 'kg', 'width_mm' => 'mm', 'height_mm' => 'mm', 'depth_mm' => 'mm', 'volume_m3' => 'm3',
    ];

    /** Languages of the words in "names", in their order. */
    private const NAMED = ['uk', 'ru', 'en', 'de'];

    /** Languages in which a word is looked for when its own language does not know it. */
    private const LANGUAGES = ['uk', 'ru', 'en', 'de', 'pl'];

    /** @var array<string, mixed>|null */
    private static ?array $data = null;

    /** @var array<string, array<string, mixed>> id => row with its family */
    private static array $table = [];

    /** @var array<string, array<string, list<string>>> language => spelling => ids */
    private static array $spellings = [];

    /** @var array<string, array<string, list<string>>> language => spelling in small letters => spellings */
    private static array $folded = [];

    public static function has(string $unit): bool
    {
        return isset(self::table()[$unit]);
    }

    /** @return list<array{0: string, 1: string, 2: string, 3: string, 4: string, 5?: string}> id, then the words by language, then other spellings */
    public static function forNames(): array
    {
        $order = ['mm', 'cm', 'm', 'inch', 'g', 'kg', 'ml', 'l', 'w', 'v', 'mah', 'mb', 'gb', 'tb', 'pcs', 'month', 'year'];

        return array_map(static fn (string $unit): array => [$unit, ...self::table()[$unit]['names']], $order);
    }

    /** @return array<string, array<string, string>> family => id => name, for a choice on a screen */
    public static function options(string $locale): array
    {
        $options = [];
        foreach (self::table() as $unit => $row) {
            $symbol = self::symbol($unit, $locale);
            $name = $row[0] === null || isset($row['symbols']) ? $symbol : self::printed($row[0], 1, $locale, 'full-name') ?? $symbol;
            $options[$row['label']][$unit] = $name === $symbol ? $symbol : $symbol.' ('.$name.')';
        }

        return $options;
    }

    public static function symbol(string $unit, string $locale): string
    {
        $row = self::table()[$unit] ?? throw new InvalidArgumentException("Unknown unit of measure [{$unit}].");
        if (isset($row['symbols'])) {
            return $row['symbols'][$locale] ?? $row['symbols']['en'];
        }

        return self::printed($row[0], 5, $locale, 'short') ?? $unit;
    }

    /** Null when the two do not measure the same thing. */
    public static function convert(float $value, string $from, string $to): ?float
    {
        $source = self::table()[$from] ?? null;
        $target = self::table()[$to] ?? null;
        if ($source === null || $target === null || $source['family'] !== $target['family']) {
            return null;
        }
        if ($from === $to) {
            return $value;
        }
        [$factor, $offset] = self::conversion($source);
        [$targetFactor, $targetOffset] = self::conversion($target);

        // Rounding takes away only the noise of floating point.
        return (float) sprintf('%.12g', ($value * $factor + $offset - $targetOffset) / $targetFactor);
    }

    /**
     * Units a label that names none may mean: «Ширина шасі» is a length.
     *
     * @param  array<string, string|null>  $labels
     * @return list<string>
     */
    public static function suggestions(array $labels): array
    {
        $families = self::hinted(implode("\n", array_filter($labels)));
        $units = array_keys(array_filter(self::table(), static fn (array $row): bool => in_array($row['family'], $families, true)));

        return array_slice(array_filter($units, self::isCommon(...)) ?: $units, 0, 6);
    }

    /** By how many percent of the larger two numbers in one unit differ. The noise of floating point is no difference. */
    public static function differencePercent(float $one, float $other): float
    {
        $larger = max(abs($one), abs($other));
        $percent = $larger === 0.0 ? 0.0 : abs($one - $other) / $larger * 100;

        return $percent < 1e-7 ? 0.0 : $percent;
    }

    /** A unit people meet every day, not one of a trade. */
    public static function isCommon(string $unit): bool
    {
        return isset(self::table()[$unit]['names']);
    }

    /**
     * The labels speak about a count or a mark: «Кількість коліс».
     *
     * @param  array<string, string|null>  $labels
     */
    public static function isCountless(array $labels): bool
    {
        return preg_match('/(?<!\p{L})(?:'.self::data()['countless'].')/iu', implode("\n", array_filter($labels))) === 1;
    }

    /** @return list<string> other units of the same measure */
    public static function comparable(string $unit): array
    {
        $family = self::table()[$unit]['family'] ?? null;

        return array_values(array_filter(array_keys(self::table()), static fn (string $other): bool => $other !== $unit && self::table()[$other]['family'] === $family));
    }

    /** How many ways of writing a unit are understood. */
    public static function spellingCount(): int
    {
        return count(array_merge(...array_map(self::spellings(...), self::LANGUAGES)));
    }

    /** @return list<string> how suppliers write the unit, for a person to see */
    public static function examples(string $unit, string $locale): array
    {
        $row = self::table()[$unit];
        $words = [];
        foreach (array_unique([$locale, ...self::LANGUAGES]) as $language) {
            $words[] = self::symbol($unit, $language);
        }

        return array_values(array_unique([...$words, ...array_filter(explode(',', $row['names'][count(self::NAMED)] ?? ''), filled(...)), ...($row['also'] ?? [])]));
    }

    /**
     * The unit the labels of a field name: «Вага, кг», «Weight (kg)», «Вага кг». Null when they name none, a word has two
     * meanings the label does not settle, or languages disagree. The code of the field is asked last.
     *
     * @param  array<string, string|null>  $labels  by language
     */
    public static function fromLabels(array $labels, string $code = ''): ?string
    {
        $found = [];
        foreach ($labels as $locale => $label) {
            $unit = self::fromLabel((string) $label, (string) $locale);
            if ($unit !== null) {
                $found[$unit] = true;
            }
        }
        if ($found === []) {
            return self::data()['code_suffixes'][substr((string) strrchr($code, '_'), 1)] ?? null;
        }

        return count($found) === 1 ? (string) array_key_first($found) : null;
    }

    private static function fromLabel(string $label, string $locale): ?string
    {
        $label = trim((string) preg_replace(['/[\x{00A0}\x{202F}]/u', '/(dB|дБ)\s?\([AА]\)/iu'], [' ', '$1A'], $label));
        $hinted = self::hinted($label);
        // From the end: «Вага, кг (макс.)».
        $parts = preg_split('/,\s+|\s*\(|\)(?=\s|$)|,(?=\D)/u', $label) ?: [];
        foreach (array_reverse(array_slice($parts, 1)) as $part) {
            $unit = trim($part) === '' ? null : self::meaning($part, $locale, $hinted);
            if ($unit !== null) {
                return $unit;
            }
        }
        // Without a comma only when the label itself says what is measured.
        if (preg_match('/\s(\S+)$/u', $label, $last) === 1) {
            $unit = self::meaning($last[1], $locale, $hinted);

            return $unit !== null && in_array(self::table()[$unit]['family'], $hinted, true) ? $unit : null;
        }

        return null;
    }

    /** @param list<string> $hinted families the label speaks about */
    private static function meaning(string $word, string $locale, array $hinted): ?string
    {
        $word = self::spelling($word);
        $fits = static fn (string $unit): bool => in_array(self::table()[$unit]['family'], $hinted, true);
        $own = self::units($word, $locale, $fits) ?: self::units($word, 'en', $fits);
        $any = [];
        if ($own === [] || mb_strlen($word) <= 3) {
            foreach (self::LANGUAGES as $language) {
                $any = [...$any, ...self::units($word, $language, $fits)];
            }
        }
        $own = $own ?: array_values(array_unique($any));
        $told = array_values(array_filter($own, $fits));
        if (count($told) === 1) {
            return $told[0];
        }
        // «Гарантія, год»: hours in Ukrainian, but the label speaks about years. A person decides.
        if (count($own) !== 1 || array_filter($any, $fits) !== [] || in_array($word, self::data()['only_with_hint'], true)) {
            return null;
        }

        return $own[0];
    }

    /**
     * As written first. In another case only where case carries no meaning: «KG» is «kg», but «mHz», «Mb» and «MA» are not
     * «MHz», «MB» and «mA». All small letters are taken as written without attention to case.
     *
     * @param  callable(string): bool  $fits
     * @return list<string>
     */
    private static function units(string $word, string $locale, callable $fits): array
    {
        $index = self::spellings($locale);
        if (isset($index[$word])) {
            return $index[$word];
        }
        $small = mb_strtolower($word);
        $units = [];
        foreach (self::$folded[$locale][$small] ?? [] as $spelling) {
            $isSafe = $word === $small || mb_strlen($word) > 4 || (
                self::sameLetter($word, $spelling, '/^[mм]/iu') && self::sameLetter($word, $spelling, '/[bб]$/iu')
            );
            foreach ($isSafe ? $index[$spelling] : [] as $unit) {
                // One letter in another case is too little: «Напруга, в», but not «Розмір (M)».
                if (mb_strlen($word) > 1 || $fits($unit)) {
                    $units[] = $unit;
                }
            }
        }

        return array_values(array_unique($units));
    }

    private static function sameLetter(string $word, string $other, string $pattern): bool
    {
        preg_match($pattern, $word, $one);
        preg_match($pattern, $other, $two);

        return $one === $two;
    }

    /** @return list<string> */
    private static function hinted(string $label): array
    {
        $families = [];
        foreach (self::data()['families'] as $family => $row) {
            if (isset($row['hints']) && preg_match('/(?<!\p{L})(?:'.$row['hints'].')/iu', $label) === 1) {
                $families[] = $family;
            }
        }

        // «Колірна температура» is no temperature of water.
        return in_array('color_temperature', $families, true) ? array_values(array_diff($families, ['temperature'])) : $families;
    }

    /** @return array<string, list<string>> */
    private static function spellings(string $locale): array
    {
        if (isset(self::$spellings[$locale])) {
            return self::$spellings[$locale];
        }
        $result = [];
        $place = array_search($locale, self::NAMED, true);
        foreach (self::table() as $unit => $row) {
            $words = [...($row['also'] ?? []), ...($row['languages'][$locale] ?? []), self::symbol($unit, $locale)];
            foreach ($row[0] === null ? [] : [1, 2, 5, 1.5] as $number) {
                foreach (['short', 'full-name'] as $width) {
                    $word = self::printed($row[0], $number, $locale, $width);
                    // ICU shortens years to «л», which on a label is a litre: the letters of years are in the data. It also
                    // turns compounds round, «год⋅А», which no supplier writes.
                    $isMisleading = $word === null || ($row['family'] === 'age' && mb_strlen(rtrim($word, '.')) === 1)
                        || (isset($row['symbols']) && str_contains($word, '⋅'));
                    if (! $isMisleading) {
                        $words[] = $word;
                    }
                }
            }
            $words = [
                ...$words,
                ...($place === false ? [] : explode('/', $row['names'][$place] ?? '')),
                ...explode(',', $row['names'][count(self::NAMED)] ?? ''),
            ];
            foreach (array_unique(array_map(self::spelling(...), array_filter($words, filled(...)))) as $word) {
                if (in_array($word, self::data()['never'], true)) {
                    continue;
                }
                $result[$word][] = $unit;
                self::$folded[$locale][mb_strtolower($word)][] = $word;
            }
        }

        return self::$spellings[$locale] = $result;
    }

    private static function spelling(string $word): string
    {
        $word = strtr($word, ['²' => '2', '³' => '3', '℃' => '°C', '℉' => '°F', 'ℓ' => 'l', 'µ' => 'μ', 'Ω' => 'Ω', '"' => '″', '”' => '″', '′′' => '″', "''" => '″']);
        $word = (string) preg_replace('/[\s.·⋅∙•*^\x{00A0}\x{202F}]+|(?<=\p{L})-(?=\p{L})/u', '', $word);

        // «мaч» with a Latin «a» in the middle of Cyrillic letters.
        return preg_match('/\p{Cyrillic}/u', $word) === 1 && ! str_contains($word, '°')
            ? strtr($word, ['a' => 'а', 'A' => 'А', 'B' => 'В', 'c' => 'с', 'C' => 'С', 'e' => 'е', 'E' => 'Е', 'H' => 'Н', 'i' => 'і', 'K' => 'К', 'M' => 'М', 'o' => 'о', 'O' => 'О', 'p' => 'р', 'P' => 'Р', 'T' => 'Т', 'x' => 'х'])
            : $word;
    }

    /** The unit as ICU writes it after the number, without the number. */
    private static function printed(string $unit, int|float $number, string $locale, string $width): ?string
    {
        /** @var array<string, MessageFormatter|false> $formatters */
        static $formatters = [];
        $key = $locale.'|'.$width.'|'.$unit;
        if (! isset($formatters[$key])) {
            try {
                $formatters[$key] = new MessageFormatter($locale, "{0, number, ::unit/{$unit} unit-width-{$width}}");
            } catch (Throwable) {
                $formatters[$key] = false;
            }
        }
        $text = $formatters[$key] === false ? false : $formatters[$key]->format([$number]);
        $text = is_string($text) ? preg_replace('/^[\d.,\s\x{00A0}\x{202F}]+/u', '', $text) : null;

        return filled($text) ? $text : null;
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array{0: float, 1: float}
     */
    private static function conversion(array $row): array
    {
        if (isset($row['factor'])) {
            return [$row['factor'] * (isset($row['like']) ? MeasureConversion::of($row['like'])[0] : 1.0), 0.0];
        }

        return MeasureConversion::of($row[0]);
    }

    /** @return array<string, array<string, mixed>> */
    private static function table(): array
    {
        if (self::$table === []) {
            foreach (self::data()['families'] as $family => $group) {
                foreach ($group['units'] as $unit => $row) {
                    self::$table[$unit] = [...$row, 'family' => $family, 'label' => $group['label']];
                }
            }
        }

        return self::$table;
    }

    /** @return array<string, mixed> */
    private static function data(): array
    {
        return self::$data ??= require dirname(__DIR__, 3).'/resources/data/measure_units.php';
    }
}
