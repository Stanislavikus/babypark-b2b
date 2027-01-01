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

    /** More languages of pages on the internet, asked when the first ones do not know a word. */
    private const OF_PAGES = ['it', 'fr', 'es', 'nl', 'cs', 'sk', 'ro', 'hu', 'pt', 'tr', 'bg', 'sv'];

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

    public static function family(string $unit): string
    {
        return self::table()[$unit]['family'];
    }

    /** @return list<array{0: string, 1: string, 2: string, 3: string, 4: string, 5?: string}> id, then the words by language, then other spellings */
    public static function forNames(): array
    {
        $order = ['mm', 'cm', 'm', 'inch', 'g', 'kg', 'ml', 'l', 'w', 'v', 'mah', 'mb', 'gb', 'tb', 'pcs', 'month', 'year'];

        return array_map(static fn (string $unit): array => [$unit, ...self::table()[$unit]['names']], $order);
    }

    /**
     * @param  list<string>|null  $only
     * @return array<string, array<string, string>> family => id => name, for a choice on a screen
     */
    public static function options(string $locale, ?array $only = null): array
    {
        $options = [];
        foreach (self::table() as $unit => $row) {
            if ($only !== null && ! in_array($unit, $only, true)) {
                continue;
            }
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
        $label = implode("\n", array_filter($labels));
        $usual = (self::measured($label) ?? self::things($label))[0] ?? null;
        $units = array_keys(array_filter(self::table(), static fn (array $row): bool => $row['family'] === $usual));

        return array_slice(array_filter($units, self::isCommon(...)) ?: $units, 0, 6);
    }

    /**
     * The units the word right after a number may mean, in any language: «7 кг», «12″», «7 (кг)». Null when no unit stands there,
     * nothing when a unit belongs to something else: «0,5 кг/м».
     * A letter or «in» before another word is a preposition («7 в комплекті», «2 in 1»), unless it is a unit of the field.
     *
     * @param  list<string>  $expected  units of the field
     * @return list<string>|null
     */
    public static function after(string $text, array $expected = []): ?array
    {
        if (preg_match('/^[\s\x{00A0}\x{202F}]*[-(\[]?[\s\x{00A0}\x{202F}]*([\p{L}°℃℉″”"\'%‰][\p{L}°″”"\'%²³·⋅∙\/]*\.?(?:[ \x{00A0}]?[\p{L}²³]+)?)(.*)/us', $text, $match) !== 1) {
            return null;
        }
        $families = array_map(static fn (string $unit): string => self::table()[$unit]['family'], $expected);
        $first = (string) preg_replace('/[ \x{00A0}].*$/us', '', $match[1]);
        [$part, $per] = [...explode('/', $first, 2), ''];
        foreach (array_unique([$match[1], $first, $part]) as $word) {
            $found = self::unitsOf($word);
            if ($found === []) {
                continue;
            }
            // «кг/lb» are two ways of writing, «кг/м» is another measure.
            if ($word === $part && $per !== '' && $word !== $first && ! in_array(self::table()[$found[0]]['family'], self::familiesOf($per), true)) {
                return [];
            }
            $isPreposition = (mb_strlen($word) === 1 && preg_match('/\p{L}/u', $word) === 1) || mb_strtolower($word) === 'in';
            $isExpected = array_filter($found, static fn (string $unit): bool => in_array(self::table()[$unit]['family'], $families, true)) !== [];
            $rest = substr($text, (int) strpos($text, $word) + strlen($word));
            if ($isPreposition && preg_match('/^\s+[\p{L}\d]/u', $rest) === 1 && (! $isExpected || mb_strtolower($word) === 'in')) {
                return null;
            }

            return $found;
        }

        return null;
    }

    /**
     * The unit a text consists of, for a field in the unit given: «кг», «(mm)». False when it is a unit of another measure, null when the
     * text says anything else or may mean two units: «кг з пакуванням».
     */
    public static function only(string $text, string $unit): string|false|null
    {
        $found = self::unitsOf(trim((string) preg_replace('/^[\s\x{00A0}\x{202F}(\[]+|[\s\x{00A0}\x{202F})\].]+$/u', '', $text)));
        $own = array_values(array_filter($found, static fn (string $one): bool => self::isConvertible($one, $unit)));

        return match (count($own)) {
            0 => $found === [] ? null : false,
            1 => $own[0],
            default => in_array($unit, $own, true) ? $unit : null,
        };
    }

    /**
     * The heading of a column without its unit, and the unit: «Вага, г», «Weight (g)», «weight_g». The unit is null when none is named,
     * and false when the heading names one of another measure or two different ones.
     *
     * @return array{string, string|false|null}
     */
    public static function ofHeading(string $heading, string $unit): array
    {
        $parts = self::partsOf($heading);
        $kept = [(string) array_shift($parts)];
        $units = [];
        foreach (array_filter(array_map(trim(...), $parts), static fn (string $part): bool => $part !== '') as $part) {
            $found = self::only($part, $unit);
            // One letter of another measure is a side or a size: «Висота (В), см».
            if ($found === null || ($found === false && mb_strlen($part) === 1)) {
                $kept[] = $part;
            } else {
                $units[] = $found;
            }
        }
        if ($units === [] && preg_match('/^(.+?)[\s_](\S+)$/u', $kept[0], $last) === 1 && is_string($found = self::only($last[2], $unit))) {
            $units = [$found];
            $kept[0] = $last[1];
        }
        $units = array_unique($units, SORT_REGULAR);

        return [implode(' ', $kept), count($units) > 1 ? false : ($units[0] ?? null)];
    }

    /**
     * A heading or the words after a number name a unit that changes the number, for a field nobody knows the unit of: «Вага, г», «12 кг».
     * Pieces, degrees and percents are written in one way only.
     */
    public static function isStated(string $text, bool $isHeading = false): bool
    {
        $parts = $isHeading ? self::partsOf($text) : [trim($text)];
        $name = $isHeading ? (string) array_shift($parts) : '';
        if ($isHeading && preg_match('/^(?:\S+\s|.+_)(\S+)$/u', $name, $last) === 1) {
            $parts[] = $last[1];
        }
        foreach ($parts as $part) {
            $units = array_diff(self::unitsOf(trim((string) preg_replace('/^[\s\x{00A0}\x{202F}(\[]+|[\s\x{00A0}\x{202F})\].]+$/u', '', $part))), ['pcs', 'deg', 'percent']);
            // One capital letter in a heading is a side or a size: «Висота (В)».
            if ($units !== [] && ! ($isHeading && preg_match('/^\p{Lu}$/u', trim($part)) === 1)) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> the name of a heading, then what stands after a comma, in brackets or after a dash */
    private static function partsOf(string $heading): array
    {
        return preg_split('/,\s*|\s*[(\[]|[)\]](?=\W|$)|[:;]\s*|\s[-–—\/]\s/u', trim($heading)) ?: [];
    }

    /** @return list<string> units a word may mean in any language of pages */
    private static function unitsOf(string $word): array
    {
        $found = [];
        foreach ([self::LANGUAGES, self::OF_PAGES] as $languages) {
            foreach ($found === [] ? $languages : [] as $language) {
                $found = [...$found, ...self::units(self::spelling($word), $language, static fn (): bool => true)];
            }
        }

        return array_values(array_unique($found));
    }

    /** @return list<string> */
    private static function familiesOf(string $word): array
    {
        return array_map(self::family(...), self::unitsOf($word));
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
        $measured = self::measured(implode("\n", array_filter($labels)));

        return $measured !== null && ($measured === [] || $measured[0] === 'count');
    }

    /**
     * The units in which a field can be measured. A unit that is known, named by the label or confirmed by a person, allows only units
     * it can be converted to. Words of the label only help until then: «Висота» may be a length or the height of a picture. Null when
     * nothing tells what is measured.
     *
     * @param  array<string, string|null>  $labels
     * @return list<string>|null
     */
    public static function allowed(array $labels, string $code = '', ?string $confirmed = null): ?array
    {
        $measured = self::measured(implode("\n", array_filter($labels, filled(...))));
        $unit = self::fromLabels($labels, $code) ?? ($confirmed !== null && self::has($confirmed) && self::agrees($confirmed, $measured) ? $confirmed : null);
        if ($unit !== null) {
            $measured = [self::family($unit)];
        }

        return $measured === null ? null : array_values(array_filter(array_keys(self::table()), static fn (string $unit): bool => self::agrees($unit, $measured)));
    }

    /** Of one measure, so that a number in one unit can be told in the other. */
    public static function isConvertible(string $one, string $other): bool
    {
        return self::family($one) === self::family($other);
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
     * The unit the labels of a field name: «Вага, кг», «Weight (kg)», «Вага кг». Null when they name none, when a word has two
     * meanings the label does not settle, when the unit contradicts what the label measures («Вага, см»), or when languages
     * disagree. The code of the field is asked last.
     *
     * @param  array<string, string|null>  $labels  by language
     */
    public static function fromLabels(array $labels, string $code = ''): ?string
    {
        $labels = array_filter($labels, filled(...));
        $all = implode("\n", $labels);
        $found = [];
        foreach ($labels as $locale => $label) {
            $unit = self::fromLabel($label, (string) $locale, $all);
            if ($unit === false) {
                return null;
            }
            if ($unit !== null) {
                $found[$unit] = true;
            }
        }
        if ($found === []) {
            $unit = self::data()['code_suffixes'][substr((string) strrchr($code, '_'), 1)] ?? null;

            return $unit !== null && self::agrees($unit, self::measured($all)) ? $unit : null;
        }

        return count($found) === 1 ? (string) array_key_first($found) : null;
    }

    /** False when the label names a unit that contradicts it, or two units. */
    private static function fromLabel(string $label, string $locale, string $all): string|false|null
    {
        $label = trim((string) preg_replace(['/[\x{00A0}\x{202F}]/u', '/(dB|дБ)\s?\([AА]\)/iu'], [' ', '$1A'], $label));
        $parts = preg_split('/,\s+|\s*[(\[]|[)\]](?=\W|$)|,(?=\D)|[:;]\s*|\s[-–—]\s/u', $label) ?: [];
        $found = [];
        $isContradicted = false;
        foreach (array_slice($parts, 1, null, true) as $place => $part) {
            if (trim($part) === '') {
                continue;
            }
            // The unit itself says nothing about the label: «Вес, час».
            $rest = implode("\n", array_diff_key($parts, [$place => true]));
            $unit = self::meaning($part, $locale, self::measured($rest) ?? self::measured($all), self::things($rest));
            if (is_string($unit)) {
                $found[$unit] = true;
            } elseif ($unit === false) {
                // A letter beside a unit is a size or a side: «Висота, см (L)».
                $isContradicted = $isContradicted || mb_strlen(self::spelling($part)) > 1 || count(array_filter(array_map(trim(...), $parts))) === 2;
            }
        }
        if ($isContradicted || count($found) > 1) {
            return false;
        }
        if ($found !== []) {
            return (string) array_key_first($found);
        }
        // Without a comma only when the label itself says what is measured.
        if (count($parts) === 1 && preg_match('/^(.+)\s(\S+)$/u', $label, $last) === 1) {
            $measured = self::measured($last[1]);
            $things = self::things($last[1]);
            $unit = self::meaning($last[2], $locale, $measured, $things);

            return is_string($unit) && ($measured !== null || self::agrees($unit, $things)) ? $unit : null;
        }

        return null;
    }

    /**
     * @param  list<string>|null  $measured  families and units in which the label can be measured; null when it does not say
     * @param  list<string>  $things  families the label only makes likely
     * @return string|false|null false when the word is a unit, but not one of this label
     */
    private static function meaning(string $word, string $locale, ?array $measured, array $things): string|false|null
    {
        $word = self::spelling($word);
        $isLikely = static fn (string $unit): bool => self::agrees($unit, $measured ?? $things);
        $own = self::units($word, $locale, $isLikely);
        $any = [];
        foreach (array_unique(['en', ...self::LANGUAGES]) as $language) {
            $any[$language] = self::units($word, $language, $isLikely);
        }
        $likely = array_values(array_filter($own, $isLikely));
        if (count($likely) === 1) {
            return $likely[0];
        }
        $others = array_values(array_unique(array_merge(...array_values($any))));
        if ($own === [] && $likely === []) {
            $likely = array_values(array_filter($any['en'], $isLikely)) ?: array_values(array_filter($others, $isLikely));
            if (count($likely) === 1) {
                return $likely[0];
            }
        }
        $own = $own ?: $any['en'] ?: $others;
        $isWeak = in_array($word, self::data()['only_with_hint'], true);
        if ($measured !== null) {
            return $own === [] || $isWeak ? null : false;
        }
        // «г» with a label that may mean years as well: a person decides.
        if (count($own) !== 1 || $isWeak || array_filter($others, $isLikely) !== []) {
            return null;
        }

        return $own[0];
    }

    /** @param list<string>|null $measured */
    private static function agrees(string $unit, ?array $measured): bool
    {
        return $measured === null || in_array(self::table()[$unit]['family'], $measured, true) || in_array($unit, $measured, true);
    }

    /**
     * As written first. In another case only where case carries no meaning: «KG» is «kg», but «mHz», «Mb» and «MA» are not
     * «MHz», «MB» and «mA». All small letters are taken as written without attention to case.
     *
     * @param  callable(string): bool  $isLikely
     * @return list<string>
     */
    private static function units(string $word, string $locale, callable $isLikely): array
    {
        $index = self::spellings($locale);
        $exact = $index[$word] ?? [];
        $small = mb_strtolower($word);
        // Only small letters may be meant as another case: «Момент, нм» is N·m, but «Ширина, Нм» is no nanometre.
        if (array_filter($exact, $isLikely) !== [] || ($exact !== [] && $word !== $small)) {
            return $exact;
        }
        $units = [];
        foreach (self::$folded[$locale][$small] ?? [] as $spelling) {
            $isSafe = $word === $small || mb_strlen($word) > 4 || (
                self::sameLetter($word, $spelling, '/^[mм]/iu') && self::sameLetter($word, $spelling, '/[bб]$/iu')
            );
            foreach ($isSafe ? $index[$spelling] : [] as $unit) {
                // A small letter for a capital one needs the label: «Напруга, в». A capital for a small one is a size: «Розмір (M)».
                if (mb_strlen($word) > 1 || ($word === $small && $isLikely($unit))) {
                    $units[] = $unit;
                }
            }
        }
        $units = array_values(array_unique($units));

        return $exact === [] || array_filter($units, $isLikely) !== [] ? $units : $exact;
    }

    private static function sameLetter(string $word, string $other, string $pattern): bool
    {
        preg_match($pattern, $word, $one);
        preg_match($pattern, $other, $two);

        return $one === $two;
    }

    /** @return list<string>|null families and units in which the words of a label are measured; null when they name no quantity */
    private static function measured(string $label): ?array
    {
        $families = null;
        foreach (self::data()['quantities'] as [$words, $measures]) {
            $label = (string) preg_replace('/(?<!\p{L})(?:'.$words.')/iu', '|', $label, -1, $count);
            if ($count > 0) {
                $families = [...$families ?? [], ...$measures];
            }
        }

        return $families === null ? null : array_values(array_unique($families));
    }

    /** @return list<string> */
    private static function things(string $label): array
    {
        $families = [];
        foreach (self::data()['things'] as [$words, $measures]) {
            if (preg_match('/(?<!\p{L})(?:'.$words.')/iu', $label) === 1) {
                $families = [...$families, ...$measures];
            }
        }

        return $families;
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
            $words = [...($row['also'] ?? []), ...($row['languages'][$locale] ?? []), ...(isset($row['symbols']) ? [self::symbol($unit, $locale)] : [])];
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
