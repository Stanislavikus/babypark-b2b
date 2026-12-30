<?php

namespace App\Services\Ai\Texts;

use App\Models\FieldDefinition;
use App\Support\Fields\MeasureUnits;

/**
 * Whether the numbers of a text say what the characteristics say. A number that stands nowhere in the data is an error. Every other
 * number has to stand with the words of its own characteristic: «Вага коляски 22 кг», where 22 kg is the weight of the child, is a
 * doubt also when the weight of the pushchair is not filled at all. With a doubt the text waits for a person and says why. Asks no model.
 */
final class NumberCheck
{
    public const string UNKNOWN = 'unknown_number';

    public const string WRONG_UNIT = 'wrong_unit';

    public const string OTHER_FACT = 'other_fact';

    private const string NUMBER = '/(?<![\p{L}\d])(?<minus>(?<![^\s(])(?:[-−–]|(?:мінус|минус|minus)\s+))?(?<number>\d{1,3}(?:[ \x{00A0}\x{202F}]\d{3})+(?![\d.,]*\d)|\d+(?:[.,]\d+)?)(?:\s*(?<chain>[×xх*–—-]|до|to|bis)\s*(?=[-−–]?\d)|[\s\-\x{00A0}]*(?<unit>[%°″"]\p{L}*|\p{L}[\p{L}\'’ʼ\/²³]*[23]?(?![\p{L}\d])))?/ui';

    /** Words that make another statement of the same quantity: the largest and the smallest one. */
    private const array LIMITS = [
        '/(?<!\p{L})(?:максим|макс(?!\p{L})|найбільш|наибольш|maxim|max(?!\p{L})|höchst|maks)/ui',
        '/(?<!\p{L})(?:мінімальн|мінімум|мін\.|найменш|минимальн|минимум|мин\.|наименьш|minimal|minimum|min\.|mindest)/ui',
    ];

    private const string UP_TO = '/(?<!\p{L})(?:до|up to|bis(?: zu)?)\s*$/ui';

    private const string UP_TO_ANY = '/(?<!\p{L})(?:до|up to|bis(?: zu)?)(?!\p{L})/ui';

    /** «Кількість швидкостей» is written as «5 швидкостей». */
    private const string COUNT = '/^(?:кількіст|количеств|number|count|quantity|anzahl)/u';

    /** The quantity that a unit names itself: «для дитини до 22 кг» speaks about a weight. */
    private const array QUANTITIES = [
        'kg' => '/^(?:ваг|мас|вес|weight|gewicht)/u',
        'month' => '/^(?:вік|возраст|age$|alter$)/u',
        'cm' => '/^(?:зріст|зрост|рост|height$)/u',
    ];

    /** A load is a limit by itself: «кошик витримує до 5 кг». */
    private const string LOAD = '/(?<!\p{L})(?:навантаж|вантажопід|нагруз|грузопод|load|tragkraft|belast)/ui';

    /** Forms that do not begin like the word itself: «важить» and «вага», «дітей» and «дитина», «детей» and «ребёнок». */
    private const array IRREGULAR = ['/^важ(?:ить|ать|ит|ат)$/u' => 'вага', '/^діт(?=[еяь])/u' => 'дитин', '/^дет(?=[еяь])/u' => 'ребен'];

    private const array SMALL_WORDS = ['the', 'for', 'and', 'with', 'from', 'для', 'при', 'від', 'або', 'или', 'und', 'der', 'die', 'das', 'mit'];

    /** @var array<string, ?string> */
    private array $units = [];

    /** @var list<array{labels: array<string, string>, value: string, numbers: list<array{value: float, unit: ?string, isInChain: bool, words: string, after: string}>, unit: ?string, likely: list<string>, isText: bool}> */
    private array $facts = [];

    /** @var list<array{value: float, unit: ?string, isInChain: bool, words: string, after: string}> */
    private array $named = [];

    /**
     * @param  array<string, array{name: string, value: string}>  $facts  by code
     * @param  array<string, FieldDefinition>  $definitions  by code, also of characteristics this product lacks: a number may be said to be one of them
     * @param  list<string>  $names  name, brand and category: their numbers are allowed without a characteristic
     */
    public function __construct(array $facts, array $definitions, private readonly array $names)
    {
        foreach ($facts + array_filter($definitions, static fn (FieldDefinition $definition): bool => $definition->isNumeric()) as $code => $fact) {
            $definition = $definitions[$code] ?? null;
            $isFilled = is_array($fact);
            $labels = array_filter((array) $definition?->localized_labels, filled(...)) ?: ($isFilled ? [app()->getLocale() => $fact['name']] : []);
            $unit = $definition?->isNumeric() ? $definition->measureUnit() : MeasureUnits::fromLabels($labels, (string) $code);
            $this->facts[] = [
                'labels' => $labels,
                'value' => $isFilled ? $fact['value'] : '',
                'numbers' => $isFilled ? $this->numbers($fact['value'], app()->getLocale()) : [],
                'unit' => $unit,
                // «Вага» without a unit still can be measured in kilograms.
                'likely' => $unit === null && $definition?->unit !== MeasureUnits::NONE ? MeasureUnits::suggestions($labels) : [],
                'isText' => $isFilled && ! $definition?->isNumeric(),
            ];
        }
        $this->named = array_merge([], ...array_map(fn (string $name): array => $this->numbers($name, app()->getLocale()), $names));
    }

    /** @return self::UNKNOWN|self::WRONG_UNIT|self::OTHER_FACT|null */
    public function problem(string $text, string $locale): ?string
    {
        $problem = null;
        foreach (preg_split('/[.!?;]\s+|[;\n]|,(?!\d)/u', $text) ?: [] as $clause) {
            $numbers = $this->numbers($clause, $locale);
            foreach ($numbers as $number) {
                $found = $this->problemOf($number, count($numbers) === 1, $text, $locale);
                if ($found === self::UNKNOWN) {
                    return $found;
                }
                $problem ??= $found;
            }
        }

        return $problem;
    }

    /** @param array{value: float, unit: ?string, isInChain: bool, words: string, after: string} $number */
    private function problemOf(array $number, bool $isAlone, string $text, string $locale): ?string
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
            $isOwn = false;
            // A value of words, «лофт», is no other number.
            $units = $fact['numbers'] === [] && ! $fact['isText'] ? [$fact['unit'], ...$fact['likely']] : [];
            foreach ($fact['numbers'] as $stated) {
                $unit = $stated['unit'] ?? $fact['unit'];
                $units = [...$units, $unit, ...($unit === null ? $fact['likely'] : [])];
                if ($stated['value'] === $number['value']) {
                    $isKnown = true;
                    if ($number['unit'] === null || $number['unit'] === $unit) {
                        $isOwn = true;
                        $own[] = [...$fact, 'stated' => $stated];
                    }
                }
            }
            if (! $isOwn && array_any($units, static fn (?string $unit): bool => $number['unit'] === null ? $unit === null : $unit !== null && MeasureUnits::convert(1, $unit, $number['unit']) !== null)) {
                $others[] = $fact;
            }
        }
        if (! $isKnown) {
            return self::UNKNOWN;
        }
        if ($own === [] && ! $isNamed) {
            return self::WRONG_UNIT;
        }
        // «120 × 60 × 75 см» lists sizes without naming them, but «Розмір упаковки 120 × 60 см» names another thing.
        if ($number['isInChain']) {
            [$common, $share] = $this->likeness($others, $number['words'], $locale, $number['unit']);

            return $common > 1 && [$common, $share] > $this->likeness($own, $number['words'], $locale, $number['unit']) ? self::OTHER_FACT : null;
        }
        if (array_any($own, static fn (array $fact): bool => self::isQuoted($fact, $text, $locale, $number))) {
            return null;
        }
        foreach ($isAlone ? [$number['words'].' '.$number['after']] : [$number['words'], $number['after']] as $words) {
            $ofOwn = $this->likeness($own, $words, $locale, $number['unit']);
            $ofOthers = $this->likeness($others, $words, $locale, $number['unit']);
            if ($ofOwn === [0, 0.0] && $ofOthers === [0, 0.0]) {
                continue;
            }
            if ($ofOthers > $ofOwn) {
                return self::OTHER_FACT;
            }
            // «Вага» is not enough for «Максимальна вага дитини»: that would be a statement about something else.
            $isMeant = $ofOwn[1] >= ($this->isOfProduct($own) ? 0.5 : 0.51) && ! $this->isAnotherLimit($own, $number, $words, $locale);

            return $isMeant || $isNamed ? null : self::OTHER_FACT;
        }

        // «Stripe 4 mm» for «смуга 4 мм»: the words of a value are known in one language only, and no other characteristic is named.
        $isTranslated = $locale !== app()->getLocale()
            && array_any($own, static fn (array $fact): bool => $fact['isText'] && self::words($fact['stated']['words'].' '.$fact['stated']['after']) !== []);

        // Nothing says which characteristic is meant, so a person looks: «Важить 22 кг». A number from the name is let through.
        return $isNamed || $isTranslated ? null : self::OTHER_FACT;
    }

    /**
     * How well the words fit the best of the characteristics: words in common, then the share of its name. The words beside the
     * number in the value count as a name too: «смуга 4 мм».
     *
     * @param  list<array<string, mixed>>  $facts
     * @return array{0: int, 1: float}
     */
    private function likeness(array $facts, string $text, string $locale, ?string $unit): array
    {
        $words = self::words($text);
        $best = [0, 0.0];
        foreach ($facts as $fact) {
            foreach ($this->namesOf($fact, $locale, $unit, preg_match(self::UP_TO_ANY, $text) === 1) as $name) {
                $common = count(array_filter($name, static fn (string $word): bool => self::isAmong($word, $words)));
                $best = $common === 0 ? $best : max($best, [$common, $common / count($name)]);
            }
        }

        return $best;
    }

    /**
     * @param  array<string, mixed>  $fact
     * @return list<list<string>>
     */
    private function namesOf(array $fact, string $locale, ?string $unit, bool $isUpTo): array
    {
        $isUnit = fn (string $word): bool => $this->unit($word, $locale) !== null;
        $label = array_filter(self::words($fact['labels'][$locale] ?? ''), static fn (string $word): bool => ! $isUnit($word));
        // «Вага коляски» of a pushchair is its weight: the thing itself goes without saying.
        $ofProduct = self::words(implode(' ', $this->names));
        $label = array_filter($label, static fn (string $word): bool => ! self::isAmong($word, $ofProduct)) ?: $label;
        if ($unit === null) {
            $label = array_filter($label, static fn (string $word): bool => preg_match(self::COUNT, $word) !== 1) ?: $label;
        }
        $names = [array_values($label)];
        // The unit and «до» say a part of the name themselves.
        $isSaid = static fn (string $word): bool => ($isUpTo && (preg_match(self::LIMITS[0], $word) === 1 || preg_match(self::LOAD, $word) === 1))
            || array_any(array_keys(self::QUANTITIES), static fn (string $of): bool => $unit !== null && MeasureUnits::convert(1, $of, $unit) !== null && preg_match(self::QUANTITIES[$of], $word) === 1);
        $names[] = array_values(array_filter($label, static fn (string $word): bool => ! $isSaid($word)));
        if (isset($fact['stated'])) {
            $beside = static fn (string $text): array => array_values(array_filter(self::words($text), static fn (string $word): bool => ! $isUnit($word)));
            $names[] = array_slice($beside($fact['stated']['words']), -3);
            $names[] = array_slice($beside($fact['stated']['after']), 0, 3);
        }

        return $names;
    }

    /**
     * «Weight of the pushchair» for a pushchair: a name of the product in one language is enough to know it.
     *
     * @param  list<array<string, mixed>>  $facts
     */
    private function isOfProduct(array $facts): bool
    {
        $ofProduct = self::words(implode(' ', $this->names));

        return array_any($facts, static fn (array $fact): bool => array_any($fact['labels'], static fn (string $label): bool => count($words = self::words($label)) > 1
            && count(array_filter($words, static fn (string $word): bool => ! self::isAmong($word, $ofProduct))) === 1));
    }

    /**
     * «Максимальна вага 7 кг» and «розрахована на дитину вагою до 7 кг», where 7 kg is just the weight.
     *
     * @param  list<array<string, mixed>>  $own
     * @param  array{value: float, unit: ?string, isInChain: bool, words: string, after: string}  $number
     */
    private function isAnotherLimit(array $own, array $number, string $words, string $locale): bool
    {
        $names = implode(' ', $this->names);
        $known = implode(' ', array_map(static fn (array $fact): string => ($fact['labels'][$locale] ?? '').' '.$fact['value'], $own)).' '.$names;
        $isLoad = preg_match(self::LOAD, $known) === 1;
        foreach (self::LIMITS as $place => $limit) {
            if (! ($place === 0 && $isLoad) && preg_match($limit, $words) === 1 && preg_match($limit, $known) !== 1) {
                return true;
            }
        }
        if (preg_match(self::UP_TO, $number['words']) !== 1 || $isLoad || preg_match(self::LIMITS[0], $known) === 1
            || array_any($own, static fn (array $fact): bool => preg_match(self::UP_TO, $fact['stated']['words']) === 1)) {
            return false;
        }
        $explained = self::words($known);

        return array_any(self::words($number['words']), fn (string $word): bool => mb_strlen($word) > 3 && ! self::isAmong($word, $explained) && $this->unit($word, $locale) === null);
    }

    /**
     * A value of words is repeated as it stands: «3 в 1». A mere quantity, «36 міс», says nothing about what it belongs to.
     *
     * @param  array<string, mixed>  $fact
     * @param  array{unit: ?string}  $number
     */
    private static function isQuoted(array $fact, string $text, string $locale, array $number): bool
    {
        return $number['unit'] === null && preg_match('/\p{L}/u', $fact['value']) === 1
            && preg_match('/(?<![\p{L}\d])'.preg_quote(mb_strtolower($fact['value']), '/').'(?![\p{L}\d])/u', mb_strtolower($text)) === 1;
    }

    /** @return list<string> */
    private static function words(string $text): array
    {
        preg_match_all('/\p{L}{3,}|\p{Lu}{2,}/u', $text, $found);

        return array_values(array_unique(array_diff(array_map(mb_strtolower(...), $found[0]), self::SMALL_WORDS)));
    }

    /**
     * Another form of a word begins the same: «вага», «вагою». Vowels inside may change: «коліс», «колеса».
     *
     * @param  list<string>  $words
     */
    private static function isAmong(string $word, array $words): bool
    {
        $word = self::root($word);

        return array_any($words, static function (string $other) use ($word): bool {
            $other = self::root($other);
            $length = max(3, (int) ceil(max(mb_strlen($word), mb_strlen($other)) * 0.6));

            return mb_substr($word, 0, $length) === mb_substr($other, 0, $length);
        });
    }

    private static function root(string $word): string
    {
        return strtr((string) preg_replace(array_keys(self::IRREGULAR), self::IRREGULAR, $word), ['і' => 'о', 'ї' => 'о', 'е' => 'о', 'є' => 'о', 'ё' => 'о']);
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
                'value' => (float) (($match['minus'][0] === null ? '' : '-').preg_replace(['/[ \x{00A0}\x{202F}]/u', '/,/'], ['', '.'], $match['number'][0])),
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
