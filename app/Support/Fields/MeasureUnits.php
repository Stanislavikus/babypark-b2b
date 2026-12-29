<?php

namespace App\Support\Fields;

use InvalidArgumentException;
use MessageFormatter;
use Throwable;

/**
 * The only table of units of measure. Names in any language come from ICU, which PHP already has; the table keeps what
 * ICU does not give: which units measure the same thing, the factor, and the words suppliers write.
 */
final class MeasureUnits
{
    public const FAMILIES = [
        'length' => 'Довжина', 'mass' => 'Маса', 'volume' => 'Обʼєм', 'area' => 'Площа', 'density' => 'Щільність',
        'age' => 'Вік і гарантія', 'time' => 'Час', 'count' => 'Кількість', 'share' => 'Частка', 'power' => 'Потужність',
        'voltage' => 'Напруга', 'current' => 'Струм', 'charge' => 'Ємність акумулятора', 'energy' => 'Енергія', 'data' => 'Памʼять',
        'frequency' => 'Частота', 'rotation' => 'Оберти', 'speed' => 'Швидкість', 'pressure' => 'Тиск', 'force' => 'Сила',
        'torque' => 'Крутний момент', 'temperature' => 'Температура', 'angle' => 'Кут', 'light' => 'Світловий потік',
        'illuminance' => 'Освітленість', 'color_temperature' => 'Колірна температура', 'sound' => 'Гучність', 'picture' => 'Зображення',
    ];

    /** Units of the platform's own columns, whose names are fixed. */
    public const OF_COLUMNS = [
        'net_weight' => 'kg', 'gross_weight' => 'kg', 'width_mm' => 'mm', 'height_mm' => 'mm', 'depth_mm' => 'mm', 'volume_m3' => 'm3',
    ];

    /**
     * id => family, factor to the base of the family, id in ICU, then optionally:
     * offset (temperature); names: words of the standard dictionary of product names (uk, ru, en, de, supplier spellings; forms
     * after a slash follow the number: one, few, many); symbols: what is shown where ICU has no such unit or writes it unusually.
     *
     * A month is not converted to days and a year not to weeks: their length differs.
     */
    private const TABLE = [
        'mm' => ['length', 0.001, 'millimeter', 'names' => ['мм', 'мм', 'mm', 'mm']],
        'cm' => ['length', 0.01, 'centimeter', 'names' => ['см', 'см', 'cm', 'cm']],
        'm' => ['length', 1.0, 'meter', 'names' => ['м', 'м', 'm', 'm']],
        'km' => ['length', 1000.0, 'kilometer'],
        'inch' => ['length', 0.0254, 'inch', 'names' => ['дюйм/дюйми/дюймів', 'дюйм/дюйма/дюймов', 'in', 'Zoll', 'inch,″']],
        'ft' => ['length', 0.3048, 'foot'],
        'mg' => ['mass', 0.000001, 'milligram'],
        'g' => ['mass', 0.001, 'gram', 'names' => ['г', 'г', 'g', 'g', 'гр']],
        'kg' => ['mass', 1.0, 'kilogram', 'names' => ['кг', 'кг', 'kg', 'kg']],
        'oz' => ['mass', 0.028349523125, 'ounce'],
        'lb' => ['mass', 0.45359237, 'pound'],
        'ml' => ['volume', 0.000001, 'milliliter', 'names' => ['мл', 'мл', 'ml', 'ml']],
        'l' => ['volume', 0.001, 'liter', 'names' => ['л', 'л', 'l', 'l', 'Л,L']],
        'cm3' => ['volume', 0.000001, 'cubic-centimeter'],
        'm3' => ['volume', 1.0, 'cubic-meter'],
        'fl_oz' => ['volume', 0.0000295735295625, 'fluid-ounce'],
        'cm2' => ['area', 0.0001, 'square-centimeter'],
        'm2' => ['area', 1.0, 'square-meter'],
        'g_m2' => ['density', 1.0, 'gram-per-square-meter'],
        'w' => ['power', 1.0, 'watt', 'names' => ['Вт', 'Вт', 'W', 'W']],
        'kw' => ['power', 1000.0, 'kilowatt'],
        'v' => ['voltage', 1.0, 'volt', 'names' => ['В', 'В', 'V', 'V']],
        'ma' => ['current', 0.001, 'milliampere'],
        'a' => ['current', 1.0, 'ampere'],
        'mah' => ['charge', 0.001, null, 'names' => ['мА·год', 'мА·ч', 'mAh', 'mAh', 'мач,маг,мАгод']],
        'ah' => ['charge', 1.0, null, 'symbols' => ['uk' => 'А·год', 'ru' => 'А·ч', 'en' => 'Ah']],
        'wh' => ['energy', 3600.0, null, 'symbols' => ['uk' => 'Вт·год', 'ru' => 'Вт·ч', 'en' => 'Wh']],
        'kwh' => ['energy', 3600000.0, 'kilowatt-hour'],
        'j' => ['energy', 1.0, 'joule'],
        'kcal' => ['energy', 4184.0, 'kilocalorie'],
        'mb' => ['data', 1.0, 'megabyte', 'names' => ['МБ', 'МБ', 'MB', 'MB']],
        'gb' => ['data', 1000.0, 'gigabyte', 'names' => ['ГБ', 'ГБ', 'GB', 'GB', 'гіг']],
        'tb' => ['data', 1000000.0, 'terabyte', 'names' => ['ТБ', 'ТБ', 'TB', 'TB']],
        'pcs' => ['count', 1.0, null, 'names' => ['шт', 'шт', 'pcs', 'Stk.', 'stk']],
        'percent' => ['share', 1.0, 'percent'],
        's' => ['time', 1.0, 'second'],
        'min' => ['time', 60.0, 'minute'],
        'h' => ['time', 3600.0, 'hour'],
        'day' => ['time', 86400.0, 'day'],
        'week' => ['time', 604800.0, 'week'],
        'month' => ['age', 1.0, 'month', 'names' => ['місяць/місяці/місяців', 'месяц/месяца/месяцев', 'month/months', 'Monat/Monate', 'міс,мес']],
        'year' => ['age', 12.0, 'year', 'names' => ['рік/роки/років', 'год/года/лет', 'year/years', 'Jahr/Jahre', 'року']],
        'hz' => ['frequency', 1.0, 'hertz'],
        'khz' => ['frequency', 1000.0, 'kilohertz'],
        'mhz' => ['frequency', 1000000.0, 'megahertz'],
        'ghz' => ['frequency', 1000000000.0, 'gigahertz'],
        'rpm' => ['rotation', 1.0, 'revolution-per-minute'],
        'km_h' => ['speed', 1 / 3.6, 'kilometer-per-hour'],
        'm_s' => ['speed', 1.0, 'meter-per-second'],
        'kpa' => ['pressure', 1000.0, 'kilopascal'],
        'bar' => ['pressure', 100000.0, 'bar'],
        'psi' => ['pressure', 6894.757293168361, 'pound-force-per-square-inch'],
        'n' => ['force', 1.0, 'newton'],
        'nm' => ['torque', 1.0, 'newton-meter'],
        'c' => ['temperature', 1.0, 'celsius', 'offset' => 273.15],
        'f' => ['temperature', 5 / 9, 'fahrenheit', 'offset' => 459.67 * 5 / 9],
        'deg' => ['angle', 1.0, 'degree'],
        'lm' => ['light', 1.0, 'lumen'],
        'lx' => ['illuminance', 1.0, 'lux'],
        'k' => ['color_temperature', 1.0, 'kelvin'],
        'db' => ['sound', 1.0, null, 'symbols' => ['uk' => 'дБ', 'ru' => 'дБ', 'en' => 'dB']],
        'mp' => ['picture', 1.0, 'megapixel'],
    ];

    /** Languages of the words in "names", in their order. */
    private const NAMED = ['uk', 'ru', 'en', 'de'];

    /** In a label these mean "at least", not minutes. */
    private const NOT_UNITS = ['min', 'мин', 'мін'];

    /** @var array<string, array<string, list<string>>> language => spelling => ids */
    private static array $spellings = [];

    public static function has(string $unit): bool
    {
        return isset(self::TABLE[$unit]);
    }

    /** @return list<array{0: string, 1: string, 2: string, 3: string, 4: string, 5?: string}> id, then the words by language, then other spellings */
    public static function forNames(): array
    {
        $named = array_filter(self::TABLE, static fn (array $row): bool => isset($row['names']));

        return array_map(static fn (string $unit, array $row): array => [$unit, ...$row['names']], array_keys($named), $named);
    }

    /** @return array<string, array<string, string>> family => id => name, for a choice on a screen */
    public static function options(string $locale): array
    {
        $options = [];
        foreach (self::TABLE as $unit => $row) {
            $symbol = self::symbol($unit, $locale);
            $name = $row[2] === null ? $symbol : self::printed($row[2], 1, $locale, 'full-name') ?? $symbol;
            $options[self::FAMILIES[$row[0]]][$unit] = $name === $symbol ? $symbol : $symbol.' ('.$name.')';
        }

        return $options;
    }

    public static function symbol(string $unit, string $locale): string
    {
        $row = self::TABLE[$unit] ?? throw new InvalidArgumentException("Unknown unit of measure [{$unit}].");
        if ($row[2] !== null) {
            return self::printed($row[2], 5, $locale, 'short') ?? $unit;
        }
        $symbols = $row['symbols'] ?? array_combine(self::NAMED, array_slice($row['names'], 0, count(self::NAMED)));

        return $symbols[$locale] ?? $symbols['en'];
    }

    /** Null when the two do not measure the same thing. */
    public static function convert(float $value, string $from, string $to): ?float
    {
        $source = self::TABLE[$from] ?? null;
        $target = self::TABLE[$to] ?? null;
        if ($source === null || $target === null || $source[0] !== $target[0]) {
            return null;
        }
        if ($from === $to) {
            return $value;
        }

        // Rounding takes away only the noise of floating point.
        $result = ($value * $source[1] + ($source['offset'] ?? 0.0) - ($target['offset'] ?? 0.0)) / $target[1];

        return (float) sprintf('%.12g', $result);
    }

    /**
     * The unit a label names at its end: «Вага, кг», «Weight (kg)». Null when it names none, or languages disagree.
     *
     * @param  array<string, string|null>  $labels  by language
     */
    public static function fromLabels(array $labels): ?string
    {
        $found = [];
        foreach ($labels as $locale => $label) {
            if (preg_match('/(?:,\s*|\()([^,()]{1,40})\)?\s*$/u', (string) $label, $match) !== 1) {
                continue;
            }
            $word = self::spelling($match[1]);
            if (in_array($word, self::NOT_UNITS, true)) {
                continue;
            }
            // Symbols in Latin letters stand in labels of any language.
            $units = self::spellings($locale)[$word] ?? self::spellings('en')[$word] ?? [];
            if (count($units) === 1) {
                $found[$units[0]] = true;
            }
        }

        return count($found) === 1 ? (string) array_key_first($found) : null;
    }

    /** @return array<string, list<string>> */
    private static function spellings(string $locale): array
    {
        if (isset(self::$spellings[$locale])) {
            return self::$spellings[$locale];
        }
        $result = [];
        foreach (self::TABLE as $unit => $row) {
            $words = [self::symbol($unit, $locale)];
            foreach ($row[2] === null ? [] : [1, 2, 5, 1.5] as $number) {
                $words[] = self::printed($row[2], $number, $locale, 'short');
                $words[] = self::printed($row[2], $number, $locale, 'full-name');
            }
            if ($row[0] === 'age') {
                // «л» is a litre and «г» a gram, although ICU shortens years so.
                $words = array_filter($words, static fn (?string $word): bool => mb_strlen(rtrim((string) $word, '.')) > 1);
            }
            $place = array_search($locale, self::NAMED, true);
            $words = [
                ...$words,
                ...($place === false ? [] : explode('/', $row['names'][$place] ?? '')),
                ...explode(',', $row['names'][count(self::NAMED)] ?? ''),
            ];
            foreach (array_unique(array_map(self::spelling(...), array_filter($words, filled(...)))) as $word) {
                $result[$word][] = $unit;
            }
        }

        return self::$spellings[$locale] = $result;
    }

    /** One letter keeps its case: «м» is a metre, «М» is a size. */
    private static function spelling(string $word): string
    {
        $word = rtrim(trim(str_replace(["\u{00A0}", "\u{202F}"], ' ', $word)), '.');

        return mb_strlen($word) === 1 ? $word : str_replace('⋅', '·', mb_strtolower($word));
    }

    /** The unit as ICU writes it after the number, without the number. */
    private static function printed(string $unit, int|float $number, string $locale, string $width): ?string
    {
        try {
            $text = (new MessageFormatter($locale, "{0, number, ::unit/{$unit} unit-width-{$width}}"))->format([$number]);
        } catch (Throwable) {
            return null;
        }
        $text = is_string($text) ? preg_replace('/^[\d.,\s\x{00A0}\x{202F}]+/u', '', $text) : null;

        return filled($text) ? $text : null;
    }
}
