<?php

namespace App\Services\Ai\Texts;

use App\Models\FieldDefinition;
use App\Support\Fields\MeasureUnits;

/**
 * Whether the numbers of a text say what the characteristics say. A number that stands nowhere in the data is an error. A number
 * with another unit, or one that seems to belong to another characteristic («Вага коляски 22 кг», where 22 kg is the weight of the
 * child), is a doubt: the text waits for a person and says why. Asks no model.
 */
final class NumberCheck
{
    public const string UNKNOWN = 'unknown_number';

    public const string WRONG_UNIT = 'wrong_unit';

    public const string OTHER_FACT = 'other_fact';

    private const string NUMBER = '/(?<![\p{L}\d])(?<number>\d+(?:[.,]\d+)?)(?:\s*(?<chain>[×xх*–—-]|до|to|bis)\s*(?=\d)|[\s\-\x{00A0}]*(?<unit>[%°″"]\p{L}*|\p{L}[\p{L}\'’ʼ\/²³]*[23]?(?![\p{L}\d])))?/u';

    /** @var array<string, ?string> */
    private array $units = [];

    /** @var list<array{labels: array<string, string>, numbers: list<array{value: float, unit: ?string, isInChain: bool, words: string, after: string}>, unit: ?string}> */
    private array $facts = [];

    /** @var list<array{value: float, unit: ?string, isInChain: bool, words: string, after: string}> */
    private array $named = [];

    /**
     * @param  array<string, array{name: string, value: string}>  $facts  by code
     * @param  array<string, FieldDefinition>  $definitions  by code
     * @param  list<string>  $names  name, brand and category: their numbers are allowed without a characteristic
     */
    public function __construct(array $facts, array $definitions, private readonly array $names)
    {
        foreach ($facts as $code => $fact) {
            $definition = $definitions[$code] ?? null;
            $labels = array_filter((array) $definition?->localized_labels, filled(...)) ?: [app()->getLocale() => $fact['name']];
            $this->facts[] = [
                'labels' => $labels,
                'numbers' => $this->numbers($fact['value'], app()->getLocale()),
                'unit' => $definition?->isNumeric() ? $definition->measureUnit() : MeasureUnits::fromLabels($labels, (string) $code),
            ];
        }
        $this->named = array_merge([], ...array_map(fn (string $name): array => $this->numbers($name, app()->getLocale()), $names));
    }

    /** @return self::UNKNOWN|self::WRONG_UNIT|self::OTHER_FACT|null */
    public function problem(string $text, string $locale): ?string
    {
        $problem = null;
        foreach (preg_split('/[.!?;:]\s+|[;\n]|,(?!\d)/u', $text) ?: [] as $clause) {
            foreach ($this->numbers($clause, $locale) as $number) {
                $found = $this->problemOf($number, $locale);
                if ($found === self::UNKNOWN) {
                    return $found;
                }
                $problem ??= $found;
            }
        }

        return $problem;
    }

    /** @param array{value: float, unit: ?string, isInChain: bool, words: string, after: string} $number */
    private function problemOf(array $number, string $locale): ?string
    {
        $isNamed = $isKnown = false;
        foreach ($this->named as $named) {
            if ($named['value'] === $number['value']) {
                $isKnown = true;
                $isNamed = $isNamed || $number['unit'] === null || $named['unit'] === $number['unit'];
            }
        }
        $own = $others = [];
        foreach ($this->facts as $fact) {
            $isOwn = $isMeasured = false;
            foreach ($fact['numbers'] as $stated) {
                $unit = $stated['unit'] ?? $fact['unit'];
                $isSame = $stated['value'] === $number['value'];
                $isKnown = $isKnown || $isSame;
                $isOwn = $isOwn || ($isSame && ($number['unit'] === null || $number['unit'] === $unit));
                $isMeasured = $isMeasured || ($number['unit'] === null ? $unit === null : $unit !== null && MeasureUnits::convert(1, $unit, $number['unit']) !== null);
            }
            if ($isOwn) {
                $own[] = $fact;
            } elseif ($isMeasured) {
                $others[] = $fact;
            }
        }
        if (! $isKnown) {
            return self::UNKNOWN;
        }
        if ($own === [] && ! $isNamed) {
            return self::WRONG_UNIT;
        }
        // «120 × 60 × 75 см» lists sizes without naming them.
        if ($others === [] || $number['isInChain']) {
            return null;
        }
        foreach ([$number['words'], $number['after']] as $words) {
            $ofOwn = $this->likeness($own, $words, $locale);
            $ofOthers = $this->likeness($others, $words, $locale);
            if ($ofOwn !== [0, 0.0] || $ofOthers !== [0, 0.0]) {
                return $ofOthers > $ofOwn ? self::OTHER_FACT : null;
            }
        }

        // Nothing says which one is meant. A number without a unit or from the name is let through.
        return $isNamed || $number['unit'] === null ? null : self::OTHER_FACT;
    }

    /**
     * How well the words fit the best of the characteristics: words in common, then the share of its name.
     *
     * @param  list<array{labels: array<string, string>, numbers: array<mixed>, unit: ?string}>  $facts
     * @return array{0: int, 1: float}
     */
    private function likeness(array $facts, string $text, string $locale): array
    {
        $words = self::words($text);
        $ofProduct = self::words(implode(' ', $this->names));
        $best = [0, 0.0];
        foreach ($facts as $fact) {
            $label = self::words($fact['labels'][$locale] ?? '');
            // «Вага коляски» of a pushchair is its weight: the thing itself goes without saying.
            $label = array_filter($label, static fn (string $word): bool => ! self::isAmong($word, $ofProduct)) ?: $label;
            $common = count(array_filter($label, static fn (string $word): bool => self::isAmong($word, $words)));
            $best = $common === 0 ? $best : max($best, [$common, $common / count($label)]);
        }

        return $best;
    }

    /** @return list<string> */
    private static function words(string $text): array
    {
        preg_match_all('/\p{L}{3,}/u', mb_strtolower($text), $found);

        return array_values(array_unique($found[0]));
    }

    /**
     * Another form of a word begins the same: «вага», «вагою».
     *
     * @param  list<string>  $words
     */
    private static function isAmong(string $word, array $words): bool
    {
        return array_any($words, static function (string $other) use ($word): bool {
            $length = max(3, (int) ceil(max(mb_strlen($word), mb_strlen($other)) * 0.6));

            return mb_substr($word, 0, $length) === mb_substr($other, 0, $length);
        });
    }

    /** @return list<array{value: float, unit: ?string, isInChain: bool, words: string, after: string}> with the words before and after each number */
    private function numbers(string $text, string $locale): array
    {
        preg_match_all(self::NUMBER, $text, $found, PREG_SET_ORDER | PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL);
        $numbers = [];
        $end = 0;
        $unit = null;
        foreach ($found as $place => $match) {
            $isBeforeAnother = $match['chain'][0] !== null;
            $numbers[$place] = [
                'value' => (float) str_replace(',', '.', $match['number'][0]),
                'unit' => $isBeforeAnother ? null : $this->unit((string) $match['unit'][0], $locale),
                'isInChain' => in_array($match['chain'][0], ['×', 'x', 'х', '*'], true) || ($place > 0 && in_array($found[$place - 1]['chain'][0], ['×', 'x', 'х', '*'], true)),
                'words' => substr($text, $end, $match[0][1] - $end),
            ];
            $end = $match['number'][1] + strlen($match['number'][0]);
        }
        // «6–36 міс», «120 × 60 см»: the unit stands once, after the last one.
        for ($place = count($numbers) - 1; $place >= 0; $place--) {
            if ($found[$place]['chain'][0] !== null) {
                $numbers[$place]['unit'] = $unit;
            }
            $unit = $numbers[$place]['unit'];
            $numbers[$place]['after'] = $numbers[$place + 1]['words'] ?? substr($text, $end);
        }
        // Words between the numbers of a range belong to the whole range.
        foreach ($numbers as $place => $number) {
            if ($place > 0 && $found[$place - 1]['chain'][0] !== null) {
                $numbers[$place]['words'] = $numbers[$place - 1]['words'];
            }
        }

        return $numbers;
    }

    private function unit(string $word, string $locale): ?string
    {
        return $word === '' ? null : $this->units[$locale.'|'.$word] ??= MeasureUnits::fromLabels([$locale => 'x, '.$word]);
    }
}
