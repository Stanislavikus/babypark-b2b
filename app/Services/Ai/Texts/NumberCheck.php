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

    /** «Від 22 кг», where 22 kg is the most. */
    public const string OTHER_LIMIT = 'other_limit';

    private const string NUMBER = '/(?:(?<![\p{L}\d])|(?=−))(?<minus>(?<![\p{L}\p{N}%°″\")\]»’\'²³])[-—–‐‑‒]|(?<![\p{N}])−\s*|(?<=[:=])\s*[-—–‐‑‒]\s+|(?<!\p{L})(?:мінус|минус|minus)\s+)?(?<number>\d{1,3}(?:[ \x{00A0}\x{202F}]\d{3})+(?![\d.,]*\d)|\d+(?:[.,]\d+)?|(?<![^\s(:])[.,]\d+)(?<part>[½¼¾])?(?:\s*(?<chain>[×xх*–—‐‑‒−-]|до|to|bis)\s*(?=[-−–+]?\d)|[+\s\-\x{00A0}]*(?<unit>[%°″"]\p{L}*|\p{L}[\p{L}\'’ʼ\/²³]*[23]?(?![\p{L}\d])))?/ui';

    /** Words that make another statement of the same quantity: the largest and the smallest one. */
    private const array LIMITS = [
        '/(?<!\p{L})(?:максим|макс(?!\p{L})|найбільш|наибольш|maxim|max(?!\p{L})|höchst|maks)/ui',
        '/(?<!\p{L})(?:мінімальн|мінімум|мін\.|найменш|минимальн|минимум|мин\.|наименьш|minimal|minimum|min\.|mindest)/ui',
    ];

    private const array PARTS = ['½' => 0.5, '¼' => 0.25, '¾' => 0.75];

    private const string THOUSANDS = '/^\s*(?:тис|тыс|thousand|tausend|tys)/ui';

    private const string UPPER = 'upper';

    private const string LOWER = 'lower';

    /** «Понад 22 кг» leaves out 22 kg itself, so it is never the same as «від 22 кг». */
    private const string OVER = 'over';

    private const string UNDER = 'under';

    /** «До −20 °C» may be the lowest and the largest one. */
    private const string DOWN_TO = 'down_to';

    /** Words right before a number, a denied one first: «не більше» is an upper limit. */
    private const array BEFORE = [
        self::UPPER => '(?:не|no|not|nicht|nie)\s+(?:більше?|понад|вище|перевищу\p{L}*|больше|более|свыше|выше|превыша\p{L}*|more|over|above|exceed\p{L}*|mehr|über|więcej|powyżej)(?:\s+(?:ніж|як|за|чем|than|als|niż))?'
            .'|(?:не|not|nicht|nie)\s+(?:\p{L}+\s+){0,2}(?:перевищ|превы[шс]|exceed|przekr)\p{L}*|щонайбільше|максимум|максимально|макс\.?|at most|up to|to|until|within|maximum|maximal|max\.?|höchstens|bis(?: zu)?|do|maksymalnie|najwyżej|до|≤|<=',
        self::LOWER => '(?:не|no|not|nicht|nie)\s+(?:менше?|менее|меньше|нижче|ниже|less|under|below|weniger|unter|mniej|poniżej)(?:\s+(?:ніж|як|за|чем|than|als|niż))?'
            .'|щонайменше|мінімум|мінімально|мін\.?|минимум|минимально|мин\.?|at least|from|starting (?:at|from)|minimum|min\.?|mindestens|ab|od|co najmniej|від|от|починаючи з|начиная с|≥|>=',
        self::OVER => '(?:понад|більше?|вище|перевищу\p{L}*|свыше|более|больше|выше|превыша\p{L}*|over|above|more|greater|exceed\p{L}*|über|mehr|ponad|więcej|powyżej|>)(?:\s+(?:ніж|як|за|чем|than|als|niż))?',
        self::UNDER => '(?:менше?|нижче|менее|меньше|ниже|less|under|below|weniger|unter|mniej|poniżej|<)(?:\s+(?:ніж|як|за|чем|than|als|niż))?',
    ];

    /** «Від 6 міс до 36 міс»: between the numbers stands nothing but the unit. */
    private const string RANGE_GOES_ON = '/^\s*[%°″"]?\p{L}*[²³.]?\s*(?:до|to|bis|do|–|—)\s*\+?$/ui';

    private const string ABOUT = '(?:\s*(?:близько|приблизно|около|примерно|about|approximately|etwa|ca\.|≈|~))?[\s:«"„(+]*$/ui';

    /** And after it: «22 кг і більше», «22+ кг», «22 кг максимум». */
    private const array AFTER = [
        self::UPPER => '(?:(?:і|й|та|и|або|или|and|or|und|oder|i|lub)\s+(?:менше|нижче|молодш|меньше|ниже|младше|моложе|less|under|below|younger|weniger|mniej)|\(?(?:максимум|макс(?!\p{L})|maximum|max(?!\p{L})|at most))',
        self::LOWER => '(?:\+(?!\s*\d)|(?:і|й|та|и|або|или|and|or|und|oder|i|lub)\s+(?:більше|вище|старш|больше|выше|старше|more|over|above|up(?!\p{L})|older|mehr|älter|więcej)|\(?(?:мінімум|мін(?!\p{L})|минимум|мин(?!\p{L})|minimum|min(?!\p{L})|at least))',
    ];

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

    /** @var list<array{labels: array<string, string>, value: string, numbers: list<array{value: float, unit: ?string, isInChain: bool, words: string, after: string, bound: ?string}>, unit: ?string, likely: list<string>, isText: bool}> */
    private array $facts = [];

    /** @var list<array{value: float, unit: ?string, isInChain: bool, words: string, after: string, bound: ?string}> */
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

    /** @param array{value: float, unit: ?string, isInChain: bool, words: string, after: string, bound: ?string} $number */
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
        if (array_any($own, static fn (array $fact): bool => self::isQuoted($fact, $text, $locale, $number))) {
            return null;
        }
        $fitting = array_values(array_filter($own, fn (array $fact): bool => $this->isSameLimit($fact, $number, $locale)));
        if ($own !== [] && $fitting === [] && ! $isNamed) {
            return $this->problemOfWords($own, $others, $number, false, $isAlone, $locale) ?? self::OTHER_LIMIT;
        }
        $others = [...$others, ...array_udiff($own, $fitting, static fn (array $one, array $other): int => $one <=> $other)];

        return $this->problemOfWords($fitting, $others, $number, $isNamed, $isAlone, $locale);
    }

    /**
     * Whether the words beside the number name one of its own characteristics.
     *
     * @param  list<array<string, mixed>>  $own  characteristics that state this number
     * @param  list<array<string, mixed>>  $others  characteristics it could be mistaken for
     * @param  array{value: float, unit: ?string, isInChain: bool, words: string, after: string, bound: ?string}  $number
     */
    private function problemOfWords(array $own, array $others, array $number, bool $isNamed, bool $isAlone, string $locale): ?string
    {
        // «120 × 60 × 75 см» lists sizes without naming them, but «Розмір упаковки 120 × 60 см» names another thing.
        if ($number['isInChain']) {
            [$common, $share] = $this->likeness($others, $number['words'], $locale, $number);

            return $common > 1 && [$common, $share] > $this->likeness($own, $number['words'], $locale, $number) ? self::OTHER_FACT : null;
        }
        foreach ($isAlone ? [$number['words'].' '.$number['after']] : [$number['words'], $number['after']] as $words) {
            $ofOwn = $this->likeness($own, $words, $locale, $number);
            $ofOthers = $this->likeness($others, $words, $locale, $number);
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
     * @param  array{unit: ?string, bound: ?string}  $number
     * @return array{0: int, 1: float}
     */
    private function likeness(array $facts, string $text, string $locale, array $number): array
    {
        $words = self::words($text);
        $best = [0, 0.0];
        // «До» and «від» stand for the words «максимальна» and «мінімальна».
        $said = [preg_match(self::UP_TO_ANY, $text) === 1 || $number['bound'] === self::UPPER, in_array($number['bound'], [self::LOWER, self::DOWN_TO], true)];
        foreach ($facts as $fact) {
            foreach ($this->namesOf($fact, $locale, $number['unit'], $said) as $name) {
                $common = count(array_filter($name, static fn (string $word): bool => self::isAmong($word, $words)));
                $best = $common === 0 ? $best : max($best, [$common, $common / count($name)]);
            }
        }

        return $best;
    }

    /**
     * @param  array<string, mixed>  $fact
     * @param  array{0: bool, 1: bool}  $said  the largest, the smallest
     * @return list<list<string>>
     */
    private function namesOf(array $fact, string $locale, ?string $unit, array $said): array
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
        $isSaid = static fn (string $word): bool => ($said[0] && (preg_match(self::LIMITS[0], $word) === 1 || preg_match(self::LOAD, $word) === 1))
            || ($said[1] && preg_match(self::LIMITS[1], $word) === 1)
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
     * Whether the text sets the same limit as the characteristic. A limit that is lost or turned round is another statement: «від 22 кг»
     * and «вага дитини 22 кг», where 22 kg is the most. «До 7 кг» for a plain 7 kg is looked at by its words, see `isAnotherLimit()`.
     *
     * @param  array<string, mixed>  $fact
     * @param  array{value: float, unit: ?string, isInChain: bool, words: string, after: string, bound: ?string}  $number
     */
    private function isSameLimit(array $fact, array $number, string $locale): bool
    {
        $labels = implode(' ; ', $fact['labels']);
        $isLoad = preg_match(self::LOAD, $labels) === 1;
        $limits = [self::UPPER => self::LIMITS[0], self::LOWER => self::LIMITS[1]];
        $known = $fact['stated']['bound'] ?? array_find_key($limits, static fn (string $limit): bool => preg_match($limit, $labels) === 1);
        $bound = $number['bound'];
        if ($bound === self::DOWN_TO || $known === self::DOWN_TO) {
            return true;
        }
        if ($known === null) {
            // «Ширина 60 / 90 / 120 см» is «від 60 до 120 см».
            $values = array_column(array_filter($fact['numbers'], static fn (array $one): bool => $one['unit'] === $fact['stated']['unit']), 'value');

            return match ($bound) {
                null => true,
                self::UPPER => count($values) === 1 || $number['value'] === max($values),
                self::LOWER => count($values) > 1 && $number['value'] === min($values),
                default => false,
            };
        }
        if ($bound !== null) {
            return $bound === $known;
        }
        // Said by a word further away, «максимальна вага дитини 22 кг», or by the word itself: «навантаження 22 кг».
        // The words of the name are no limit: «Nordo Max».
        $words = (string) preg_replace_callback('/\p{L}+/u', fn (array $word): string => preg_match('/(?<!\p{L})'.$word[0].'(?!\p{L})/ui', implode(' ', $this->names)) === 1 ? ' ' : $word[0], $number['words'].' '.$number['after']);

        return ($known === self::UPPER && $isLoad)
            || (isset($limits[$known]) && preg_match($limits[$known], $words) === 1);
    }

    /**
     * «Максимальна вага 7 кг» and «розрахована на дитину вагою до 7 кг», where 7 kg is just the weight.
     *
     * @param  list<array<string, mixed>>  $own
     * @param  array{value: float, unit: ?string, isInChain: bool, words: string, after: string, bound: ?string}  $number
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
        if (! in_array($number['bound'], [self::UPPER, self::DOWN_TO], true) || $isLoad || preg_match(self::LIMITS[0], $known) === 1
            || array_any($own, static fn (array $fact): bool => $fact['stated']['bound'] !== null)) {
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

    /** @return list<array{value: float, unit: ?string, isInChain: bool, words: string, after: string, bound: ?string}> with the words before and after each number */
    private function numbers(string $text, string $locale): array
    {
        preg_match_all(self::NUMBER, $text, $found, PREG_SET_ORDER | PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL);
        $numbers = [];
        $end = 0;
        $unit = null;
        foreach ($found as $place => $match) {
            $isBeforeAnother = $match['chain'][0] !== null;
            $numbers[$place] = [
                'value' => ($match['minus'][0] === null ? 1 : -1) * ((float) preg_replace(['/[ \x{00A0}\x{202F}]/u', '/,/'], ['', '.'], $match['number'][0]) + (self::PARTS[$match['part'][0]] ?? 0))
                    * (preg_match(self::THOUSANDS, substr($text, $match['number'][1] + strlen($match['number'][0]))) === 1 ? 1000 : 1),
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
        foreach ($numbers as $place => $number) {
            $numbers[$place]['bound'] = self::bound($number);
        }
        // «6–36 міс» is from 6 to 36; «90–60–90» is no range.
        $isRange = static fn (int $place): bool => ! in_array($found[$place]['chain'][0] ?? null, [null, '×', 'x', 'х', '*'], true);
        foreach (array_keys($numbers) as $place) {
            if ($isRange($place) && ! $isRange($place - 1) && ! $isRange($place + 1) && $numbers[$place]['value'] < $numbers[$place + 1]['value']) {
                [$numbers[$place]['bound'], $numbers[$place + 1]['bound']] = [self::LOWER, self::UPPER];
            }
        }
        // Words between the numbers of a range belong to the whole range.
        foreach ($numbers as $place => $number) {
            if ($place > 0 && ($found[$place - 1]['chain'][0] !== null || preg_match(self::RANGE_GOES_ON, $number['words']) === 1)) {
                $numbers[$place]['words'] = $numbers[$place - 1]['words'];
            }
        }

        return $numbers;
    }

    /** @param array{value: float, words: string, after: string} $number */
    private static function bound(array $number): ?string
    {
        foreach (self::BEFORE as $bound => $words) {
            if (preg_match('/(?<!\p{L})(?:'.$words.')'.self::ABOUT, $number['words']) === 1) {
                return $bound === self::UPPER && $number['value'] < 0 ? self::DOWN_TO : $bound;
            }
        }

        return array_find_key(self::AFTER, static fn (string $words): bool => preg_match('/^\s*(?:[%°″"]?\p{L}*[²³.]?\s*)?'.$words.'/ui', $number['after']) === 1);
    }

    private function unit(string $word, string $locale): ?string
    {
        return $word === '' ? null : $this->units[$locale.'|'.$word] ??= MeasureUnits::fromLabels([$locale => 'x, '.$word]);
    }
}
