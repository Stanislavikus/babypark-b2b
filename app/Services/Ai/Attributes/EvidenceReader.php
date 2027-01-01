<?php

namespace App\Services\Ai\Attributes;

use App\Support\Fields\MeasureUnits;

/**
 * Checks by code what a page really states at the place a model quotes. The quote only finds the place: numbers, their signs
 * and units, and a denial are read from the page itself, because a model may change, cut or turn round what it copies.
 * What can be read in two ways proves nothing.
 */
final class EvidenceReader
{
    /** Words of the page a model may drop inside a long quote, as a part of the quote. It may not add or change any. */
    private const float DROPPED = 0.2;

    /** Places of the same words that are looked at; a page repeats a short quote in menus. */
    private const int PLACES = 100;

    /** Bytes of the page above and under the line of a quote: the heading of a list, the next cell of a table. */
    private const array NEAR = [1500, 40];

    /** Bytes of the line around a quote in which the unit and the name of a number are looked for. */
    private const int AROUND = 300;

    /** Weight and age are rounded when they are brought from one system to another: 50 lb is 22.7 kg. */
    private const float CONVERTED = 0.012;

    private const string SPACE = '[ \t\x{00A0}\x{202F}\x{2009}]';

    /** «1 250», «1'250,5», «7,5», «1.250,50». */
    private const string NUMBER = '/(?<!\d)[1-9]\d{0,2}(?:[ \x{00A0}\x{202F}\x{2009}\'’]\d{3})+(?!\d)(?:[.,]\d+)?|\d+(?:[.,]\d+)*(?:\s?[¼½¾])?|[¼½¾]/u';

    /** What stands between the numbers of one size or range, which share the unit written once: «60 x 50 cm», «-20...+50 °C». */
    private const string TOGETHER = '/^\s*(?:([×xх*])|[\/–—÷~-]|\.{2,3}|…|до|to|bis|do|по)\s*[+−–-]?\s*$/iu';

    /** Units in which «A x B» are two sides; anywhere else the first number counts pieces: «2 x 500 Вт». */
    private const array SIDES = ['length', 'picture', 'area'];

    /** Families in which a number may be below zero; in all others a dash before a number is only a dash. */
    private const array SIGNED = ['temperature', 'optics', 'sound', 'voltage', 'current', 'angle', 'share'];

    /** @var array<string, mixed>|null */
    private static ?array $words = null;

    /** @var array{0: string, 1: ?string} the last text and the sign its decimals are written with */
    private array $decimal = ['', null];

    /** @var array{string, list<list<string>>} the last page and the names of its limits */
    private array $limits = ['', []];

    /**
     * @param  string  $value  as the field keeps it
     * @param  string  $text  the text of the page
     * @return string|null why the quote proves nothing; null when the page states the value there
     */
    public function objection(AttributeField $field, string $value, string $quote, string $text): ?string
    {
        if (preg_match('/[\p{L}\d]/u', $quote) !== 1) {
            return 'no_quote';
        }
        $places = array_slice(self::places($quote, $text), 0, self::PLACES);
        if ($places === []) {
            return 'quote_not_on_page';
        }
        if ($field->isNumber() && $field->options === []) {
            return array_any($places, fn (array $place): bool => $this->states($field, (float) $value, $place, $text)) ? null : 'value_not_in_quote';
        }
        $shown = (string) ($field->options[$value] ?? $value);
        $isYesOrNo = self::is('yes', $shown) || self::is('no', $shown);
        // The same words may stand in a menu and in the table that denies them: every place of them counts.
        $isDenied = array_any($places, static function (array $place) use ($field, $shown, $isYesOrNo, $text): bool {
            $around = self::around($place, $text);

            return $isYesOrNo ? DenialReader::answers(self::is('no', $shown), $field->label, ...$around) : DenialReader::denies($shown, ...$around);
        });
        if ($isDenied || ($isYesOrNo && ! array_any($places, static fn (array $place): bool => DenialReader::answers(self::is('yes', $shown), $field->label, ...self::around($place, $text))))) {
            return 'denied_on_page';
        }
        if (! $isYesOrNo && $this->namesAnother($field, $shown, $quote)) {
            return 'value_not_in_quote';
        }
        if ($field->options === [] && preg_match_all('/\d+/', $value, $digits) > 0) {
            // A text with numbers («60 x 50 cm») has them from the page.
            $isStated = static fn (array $place): bool => array_diff($digits[0], array_map(static fn (array $word): string => substr($text, $word[0], $word[1] - $word[0]), $place)) === [];

            return $field->type === 'boolean' || array_any($places, $isStated) ? null : 'value_not_in_quote';
        }

        return null;
    }

    /** Whether the page names the part of the product a proven number belongs to; true for a field about the product itself. */
    public function namesPart(AttributeField $field, string $value, string $quote, string $text): bool
    {
        return ($field->part === [] && ! MeasuredPart::isLimit($field))
            || array_any(array_slice(self::places($quote, $text), 0, self::PLACES), fn (array $place): bool => $this->states($field, (float) $value, $place, $text, true));
    }

    /** The words for «yes» or «no» in all languages, as a piece of a regular expression; a page writes 0 and 1 for other things too. */
    public static function word(string $answer): string
    {
        return self::words()[$answer];
    }

    /** Whether a text is the word «yes» or «no» in any language. */
    public static function is(string $answer, string $text): bool
    {
        return trim($text) === ($answer === 'yes' ? '1' : '0') || preg_match('/^(?:'.self::words()[$answer].')$/iu', trim($text)) === 1;
    }

    /**
     * Where the words of a quote stand on the page one after another, whatever signs are between them.
     *
     * @return list<list<array{int, int}>> for every place the start and the end of each word
     */
    private static function places(string $quote, string $text): array
    {
        preg_match_all('/\p{L}+|\d+/u', $quote, $found);
        $words = $found[0];
        $places = self::find($words, '', $text);
        if ($places !== [] || count($words) < 5) {
            return $places;
        }

        // A model drops a word of a long line.
        $allowed = (int) floor(count($words) * self::DROPPED);

        return array_values(array_filter(
            self::find($words, '(?:(?:\p{L}+|\d+)[^\p{L}\d]+){0,'.min(3, $allowed).'}?', $text),
            static fn (array $place): bool => (int) preg_match_all('/\p{L}+|\d+/u', substr($text, $place[0][0], end($place)[1] - $place[0][0])) - count($words) <= $allowed,
        ));
    }

    /**
     * @param  list<string>  $words
     * @return list<list<array{int, int}>>
     */
    private static function find(array $words, string $dropped, string $text): array
    {
        $pattern = '';
        foreach ($words as $i => $word) {
            $class = ctype_digit($word) ? '\d' : '\p{L}';
            // «7кг» and «7 кг» are the same words.
            $gap = $i === 0 ? '' : '[^\p{L}\d]*'.$dropped;
            $pattern .= $gap.'(?<!'.$class.')('.preg_quote($word, '/').')(?!'.$class.')';
        }
        if (preg_match_all('/'.$pattern.'/iu', $text, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) === false) {
            return [];
        }

        return array_map(static fn (array $match): array => array_map(
            static fn (array $group): array => [$group[1], $group[1] + strlen($group[0])],
            array_slice($match, 1),
        ), $matches);
    }

    /**
     * «Рама: сталь» does not state «Алюміній»: the quote names exactly one option of the list, and it is another one.
     * An option with a slash is named by each of its sides: «EVA» is «EVA / plastic» and not «Polyurethane».
     */
    private function namesAnother(AttributeField $field, string $shown, string $quote): bool
    {
        if (DenialReader::names($shown, $quote)) {
            return false;
        }
        $words = ' '.ValueMatcher::words($quote).' ';
        $named = array_filter($field->options, static fn (string $label): bool => array_any(
            [$label, ...explode('/', $label)],
            static fn (string $name): bool => preg_match('/\p{L}{3}/u', $name) === 1 && str_contains($words, ' '.ValueMatcher::words($name).' '),
        ));

        return count($named) === 1 && ValueMatcher::words(reset($named)) !== ValueMatcher::words($shown);
    }

    /** @param list<array{int, int}> $place */
    private function states(AttributeField $field, float $wanted, array $place, string $text, bool $mustNamePart = false): bool
    {
        // A field without a unit takes the usual ones of what its name measures: a screen in inches, a weight in no pounds.
        $units = $field->unit !== null ? [$field->unit] : MeasureUnits::suggestions([$field->label]);
        [$line, $start] = self::line($place, $text);
        $heading = self::heading($text, $start);

        foreach ($units === [] ? [null] : $units as $unit) {
            if ($wanted === 0.0 && $this->isZeroInWords($field, $unit, $place, $text, $heading)) {
                return true;
            }
            $numbers = $this->numbers($line, $unit, $units, $text);
            foreach ($numbers as $i => [$from, $to, $value, $isWritten]) {
                $isQuoted = array_any($place, static fn (array $word): bool => $word[0] < $start + $to && $word[1] > $start + $from);
                if ($isQuoted && (self::same($value, $wanted) || (! $isWritten && abs($value - $wanted) <= self::CONVERTED * abs($wanted)))
                    && ! DenialReader::deniesNumber($line, $from, $to)
                    && ! NumberMeaning::contradicts($field, $line, $numbers, $i, $heading)
                    && (! $mustNamePart || ($field->part === [] ? NumberMeaning::isLimitHere($field, $line, $numbers, $i) : NumberMeaning::namesPart($field, $line, $numbers, $i, $heading)))
                    && ! $this->isOfAnotherThing($field, $line, $numbers, $i, $unit, $units, $text)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * «Weight: 12 kg» is no limit when the same page says «Child weight: up to 21 kg»: the plain weight is one of the thing itself.
     * Only a name that is a part of the longer one tells it; any other plain number stays and disputes.
     *
     * @param  list<array{int, int, float, bool}>  $numbers
     * @param  list<string>  $units
     */
    private function isOfAnotherThing(AttributeField $field, string $line, array $numbers, int $i, ?string $unit, array $units, string $text): bool
    {
        if (! MeasuredPart::isLimit($field) || NumberMeaning::isLimitHere($field, $line, $numbers, $i)) {
            return false;
        }
        $own = NumberMeaning::labelOf($line, $numbers, $i);
        if ($own === []) {
            return false;
        }
        $names = static fn (array $words, array $other): bool => array_all($words, static fn (string $word): bool => DenialReader::names($word, implode(' ', $other)));
        $limits = array_filter($this->limits($field, $unit, $units, $text), static fn (array $label): bool => $names($own, $label));

        return $limits !== [] && ! array_any($limits, static fn (array $label): bool => $names($label, $own));
    }

    /**
     * @param  list<string>  $units
     * @return list<list<string>> the names of all numbers of a page that say themselves that they are this end of a range
     */
    private function limits(AttributeField $field, ?string $unit, array $units, string $text): array
    {
        $key = md5($text).$unit.NumberMeaning::limit($field);
        if ($this->limits[0] !== $key) {
            $found = [];
            foreach (explode("\n", $text) as $line) {
                if (preg_match('/\d/', $line) !== 1) {
                    continue;
                }
                $numbers = $this->numbers($line, $unit, $units, $text);
                foreach (array_keys($numbers) as $i) {
                    $found[] = NumberMeaning::limitedBy($field, $line, $numbers, $i) ?? [];
                }
            }
            $this->limits = [$key, array_values(array_filter($found))];
        }

        return $this->limits[1];
    }

    /**
     * The numbers of a line that can be values of a field in this unit, brought to it.
     *
     * @param  list<string>  $units
     * @return list<array{int, int, float, bool}> start, end, value, whether it is exactly as written
     */
    private function numbers(string $line, ?string $unit, array $units, string $text): array
    {
        $family = $unit === null ? null : MeasureUnits::family($unit);
        $comparable = $unit === null ? [] : [$unit, ...MeasureUnits::comparable($unit)];
        // «6-ти місяців» is «6 місяців».
        $line = (string) preg_replace_callback('/(?<=\d)\s?[-–]\s?(?:'.self::words()['endings'].')(?=[\s.,)]|$)/u', static fn (array $match): string => str_repeat(' ', strlen($match[0])), $line);
        preg_match_all(self::NUMBER, $line, $found, PREG_OFFSET_CAPTURE);
        $items = [];
        foreach ($found[0] as $i => [$token, $from]) {
            $to = $from + strlen($token);
            $before = substr($line, $i === 0 ? 0 : $items[$i - 1]['to'], $from - ($i === 0 ? 0 : $items[$i - 1]['to']));
            $after = substr($line, $to);
            [$scale, $after] = self::scale($after);
            $value = $this->read($token, $text);
            // «.5 kg»
            if ($value !== null && ctype_digit($token) && preg_match('/(?:^|\s)\.$/u', $before) === 1) {
                $value = (float) ('0.'.$token);
            }
            $items[$i] = [
                'from' => $from, 'to' => $to, 'before' => $before,
                'value' => $value === null ? null : self::signed($value * $scale, $before, $i > 0, $family),
                'units' => MeasureUnits::after($after, $units),
                'word' => preg_match('/^\s*-?\s*\p{L}/u', $after) === 1,
                // «M185», «3D», «10:30», «№ 7», «$7»
                'code' => preg_match($i > 0 ? '/^:$|(?:\p{L}|[№#\p{Sc}]\s?)$/u' : '/(?:\p{L}|[№#\p{Sc}]\s?)$/u', $before) === 1 && ! ($i > 0 && preg_match('/^\s*[xх]$/iu', $before) === 1),
                'part' => preg_match('/^(?::\d|\s?\p{Sc}|\p{L})/u', $after) === 1,
            ];
        }
        $this->join($items, $family);
        self::add($items, $comparable);

        $numbers = [];
        foreach ($items as $item) {
            if ($item['value'] === null) {
                continue;
            }
            if ($item['units'] === null || $unit === null) {
                // Without a unit the number must end its phrase: in «7 toys» it counts toys and no kilograms.
                $isCount = $unit === null || $family === 'count';
                if (! $item['code'] && (! $item['part'] || $item['units'] !== null) && ($isCount || ! $item['word'])) {
                    $numbers[] = [$item['from'], $item['to'], $item['value'], true];
                }

                continue;
            }
            $own = array_values(array_intersect($item['units'], $comparable));
            // A spelling with two meanings inside one measure is not read.
            $converted = count($own) === 1 ? MeasureUnits::convert($item['value'], $own[0], $unit) : null;
            if ($converted !== null) {
                $numbers[] = [$item['from'], $item['to'], $converted, self::isDecimalStep($own[0], $unit)];
            }
        }

        return $numbers;
    }

    /**
     * The unit written once for several numbers: after the last one, or in the words before the first one.
     *
     * @param  array<int, array<string, mixed>>  $items
     */
    private function join(array &$items, ?string $family): void
    {
        for ($i = count($items) - 2; $i >= 0; $i--) {
            if (preg_match(self::TOGETHER, $items[$i + 1]['before'], $sign) !== 1) {
                continue;
            }
            $items[$i]['word'] = $items[$i + 1]['word'];
            $items[$i]['part'] = false;
            $isPieces = ($sign[1] ?? '') !== '' && ! in_array($family, self::SIDES, true) && $family !== null;
            $items[$i]['units'] = $isPieces ? [] : $items[$i + 1]['units'];
        }
        $label = null;
        foreach ($items as $i => $item) {
            if ($i === 0 || preg_match(self::TOGETHER, $item['before']) !== 1) {
                $label = MeasureUnits::fromLabels([(string) preg_replace('/\s*[+−–—-]?$/u', '', $item['before'])]);
            }
            if ($label !== null && $item['units'] === null) {
                $items[$i]['units'] = [$label];
                $items[$i]['code'] = false;
            }
        }
    }

    /**
     * One value written with several numbers: «5 кг 200 г», «1 рік і 6 міс.», «1 1/2 in». Its parts alone prove nothing.
     *
     * @param  array<int, array<string, mixed>>  $items
     * @param  list<string>  $comparable
     */
    private static function add(array &$items, array $comparable): void
    {
        for ($i = 0, $count = count($items); $i < $count - 1; $i++) {
            [$one, $two] = [$items[$i], $items[$i + 1]];
            if ($one['value'] === null || $two['value'] === null) {
                continue;
            }
            $isFraction = $two['before'] === '/' && $one['value'] < $two['value'] && in_array($two['value'], [2.0, 4.0, 8.0, 16.0, 32.0, 64.0], true)
                && array_intersect($two['units'] ?? [], ['inch', 'ft', 'lb', 'oz']) !== [] && ($items[$i + 2]['before'] ?? '') !== '/' && $one['before'] !== '/';
            if ($isFraction) {
                $whole = $items[$i - 1] ?? null;
                $value = $one['value'] / $two['value'];
                if ($whole !== null && $whole['value'] !== null && preg_match('/^[\s-]$/u', $one['before']) === 1) {
                    $items[$i - 1] = [...$whole, 'value' => $whole['value'] + $value, 'units' => $two['units']];
                    $items[$i]['value'] = $items[$i + 1]['value'] = null;
                } else {
                    $items[$i]['value'] = $value;
                    $items[$i + 1]['value'] = null;
                }

                continue;
            }
            $large = array_values(array_intersect($one['units'] ?? [], $comparable));
            $small = array_values(array_intersect($two['units'] ?? [], $comparable));
            if (count($large) !== 1 || count($small) !== 1 || $large === $small
                || preg_match('/^\s*[\p{L}″"\'′]+\.?\s*,?\s*(?:і|й|и|та|and|und|et|y|e|i)?\s*$/iu', $two['before']) !== 1) {
                continue;
            }
            $steps = MeasureUnits::convert(1.0, $large[0], $small[0]);
            if ($steps > 1.0 && $two['value'] >= 0 && $two['value'] < $steps) {
                $sum = $one['value'] + (float) MeasureUnits::convert($two['value'], $small[0], $large[0]);
                $items[$i] = [...$one, 'value' => $sum, 'units' => $large];
                $items[$i + 1] = [...$two, 'value' => $sum, 'units' => $large];
                $i++;
            }
        }
    }

    /** Null when the sign cannot be told from a dash, or when the number is only a deviation: «20 ± 5». */
    private static function signed(float $value, string $before, bool $isAfterNumber, ?string $family): ?float
    {
        if (preg_match('/±\s*$/u', $before) === 1) {
            return $isAfterNumber && preg_match('/^[^\p{L}]*±\s*$/u', $before) === 1 ? null : $value;
        }
        if ($family !== null && ! in_array($family, self::SIGNED, true)) {
            return $value;
        }
        if (preg_match('/(?<!\p{L})(?:'.self::words()['minus'].')\s+$/iu', $before) === 1) {
            return -$value;
        }
        if (preg_match('/^(.*?)([−–—-])(\s*)$/us', $before, $dash) !== 1) {
            return $value;
        }
        $rest = $dash[1];
        // «5-20» is a range, also «-20 °C – 50 °C».
        if ($isAfterNumber && ($rest === '' || ($dash[3] !== '' && $dash[2] !== '−'))) {
            return $value;
        }
        // «5 -20» may be a range or two numbers, «Температура - 20» may be a dash or a minus.
        if (($isAfterNumber && trim($rest) === '' && $dash[2] !== '−') || ($dash[3] !== '' && $dash[2] !== '−')) {
            return null;
        }

        // «R-20» is a name.
        return preg_match('/\p{L}$/u', $rest) === 1 ? $value : -$value;
    }

    /**
     * The value of a number as it is written. «1,800» is 1800 or 1.8: the other numbers of the page tell which sign it uses for
     * decimals. Otherwise it stays unread.
     */
    private function read(string $token, string $text): ?float
    {
        if (preg_match('/^(.*?)\s?([¼½¾])$/u', $token, $parts) === 1) {
            $whole = $parts[1] === '' ? 0.0 : $this->read($parts[1], $text);

            return $whole === null ? null : $whole + ['¼' => 0.25, '½' => 0.5, '¾' => 0.75][$parts[2]];
        }
        $number = (string) preg_replace('/[^\d.,]/u', '', $token);
        if (preg_match('/^0\d/', $number) === 1) {
            return null;
        }
        if (ctype_digit($number)) {
            return (float) $number;
        }
        if (preg_match('/^\d{1,3}(?:([.,])\d{3})(?:\1\d{3})+$/', $number) === 1) {
            return (float) preg_replace('/\D/', '', $number);
        }
        if (preg_match('/^(\d{1,3}(?:([.,])\d{3})+)(?!\2)[.,](\d+)$/', $number, $parts) === 1) {
            return (float) (preg_replace('/\D/', '', $parts[1]).'.'.$parts[3]);
        }
        if (preg_match('/^(\d+)([.,])(\d+)$/', $number, $parts) !== 1) {
            return null;
        }
        $isDecimal = true;
        if (strlen($parts[3]) === 3 && strlen($parts[1]) <= 3 && $parts[1] !== '0' && $number === $token) {
            $sign = $this->decimalSign($text);
            $isDecimal = $sign === null ? null : $sign === $parts[2];
        }

        return $isDecimal === null ? null : (float) ($isDecimal ? $parts[1].'.'.$parts[3] : $parts[1].$parts[3]);
    }

    /** The sign before decimals on this page, null when it uses none or both. */
    private function decimalSign(string $text): ?string
    {
        $key = md5($text);
        if ($this->decimal[0] !== $key) {
            $isUsed = static fn (string $sign, string $other): bool => preg_match('/(?<![\p{L}\d.,])\d+'.$sign.'\d{1,2}(?![\d.,]*\d)|\d'.$other.'\d{3}'.$sign.'\d/u', $text) === 1;
            [$comma, $point] = [$isUsed(',', '\.'), $isUsed('\.', ',')];
            $this->decimal = [$key, $comma === $point ? null : ($comma ? ',' : '.')];
        }

        return $this->decimal[1];
    }

    /** @return array{int, string} «20 тис. мАг»: what the number is multiplied by, and the text behind that word */
    private static function scale(string $after): array
    {
        foreach (self::words()['scales'] as $scale => $words) {
            if (preg_match('/^'.self::SPACE.'*(?:'.$words.')(?!\p{L})\.?/iu', $after, $match) === 1) {
                return [$scale, substr($after, strlen($match[0]))];
            }
        }

        return [1, $after];
    }

    /** @param list<array{int, int}> $place */
    private function isZeroInWords(AttributeField $field, ?string $unit, array $place, string $text, string $heading): bool
    {
        $words = $unit === null ? null : (self::words()['zero'][MeasureUnits::family($unit)] ?? null);
        // «Weight: from birth to 18 kg»: a range of kilograms that starts with a birth starts with zero.
        $isStartOfRange = $unit !== null && $words === null;
        $words ??= implode('|', self::words()['zero']);
        [$line, $start] = self::line($place, $text);
        // «від народження», «from the day of birth», «для новонароджених», «birth to 4 years»; not «6 months from birth».
        $pattern = '/(?<!\p{L})(?:(?<!\d\s)(?:'.self::words()['from'].')\s+(?:\p{L}+\s+){0,3}?(?:'.$words.')|(?:'.self::words()['newborn'].')|(?:'.$words.')(?=\s*(?:[–—-]|до|to|bis|do|à|a|al|tot)\s*\d))(?!\p{L})/iu';
        preg_match_all($pattern, $line, $found, PREG_OFFSET_CAPTURE);

        return array_any($found[0], static function (array $match) use ($field, $unit, $isStartOfRange, $line, $start, $place, $heading): bool {
            [$from, $to] = [$match[1], $match[1] + strlen($match[0])];

            if ($isStartOfRange && (preg_match('/^\s*(?:[–—-]|до|to|bis|do|à|a|al|tot)\s*\d+(?:[.,]\d+)?(.*)/us', substr($line, $to), $upper) !== 1
                || ! in_array($unit, MeasureUnits::after($upper[1], [$unit]) ?? [], true))) {
                return false;
            }

            return $start + $from < end($place)[1] && $start + $to > $place[0][0]
                && preg_match('/\d\s*-?\s*\p{L}+\.?\s*$/u', substr($line, 0, $from)) !== 1
                && ! DenialReader::deniesNumber($line, $from, $to)
                && ! NumberMeaning::contradictsZero($field, $line, $from, $to, $heading);
        });
    }

    /** The heading of the section a line belongs to, as PageReader marks it; the line itself when it is one. */
    private static function heading(string $text, int $start): string
    {
        $at = strrpos("\n".substr($text, 0, $start), "\n## ");
        if ($at === false || $start - $at > self::NEAR[0]) {
            return '';
        }

        return self::whole(substr($text, $at, strcspn($text, "\n", $at)));
    }

    /**
     * The line of the page around a quote: a unit or a sign may stand right outside of what the model copied.
     *
     * @param  list<array{int, int}>  $place
     * @return array{string, int} the line and where it starts
     */
    private static function line(array $place, string $text): array
    {
        [$from, $to] = [$place[0][0], end($place)[1]];
        $start = strrpos(substr($text, 0, $from), "\n");
        $start = $start === false ? 0 : $start + 1;
        $end = strpos($text, "\n", $to);
        $end = $end === false ? strlen($text) : $end;
        if ($from - $start > self::AROUND) {
            // From a word that ends no number.
            $start = preg_match('/\p{L}\s/u', self::whole(substr($text, $from - self::AROUND, self::AROUND)), $word, PREG_OFFSET_CAPTURE) === 1
                ? $from - strlen(self::whole(substr($text, $from - self::AROUND, self::AROUND))) + $word[0][1] + strlen($word[0][0])
                : $from;
        }

        return [self::whole(substr($text, $start, min($end, $to + self::AROUND) - $start)), $start];
    }

    /**
     * @param  list<array{int, int}>  $place
     * @return array{string, int, int, string, string} the line, where the quote starts and ends in it, the page above and under it
     */
    private static function around(array $place, string $text): array
    {
        [$line, $start] = self::line($place, $text);

        return [
            $line, $place[0][0] - $start, end($place)[1] - $start,
            self::whole(substr($text, max(0, $start - self::NEAR[0]), min(self::NEAR[0], $start))),
            self::whole(substr($text, $start + strlen($line), self::NEAR[1])),
        ];
    }

    /** A piece of a text without halves of letters at its ends. */
    private static function whole(string $bytes): string
    {
        $bytes = (string) preg_replace('/^[\x80-\xBF]+/', '', $bytes);

        return mb_strcut($bytes, 0, strlen($bytes), 'UTF-8') === $bytes && mb_check_encoding($bytes, 'UTF-8')
            ? $bytes
            : (string) preg_replace('/[\xC0-\xFF][\x80-\xBF]*$/', '', $bytes);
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

    /** @return array<string, mixed> */
    private static function words(): array
    {
        return self::$words ??= require dirname(__DIR__, 4).'/resources/data/evidence_words.php';
    }
}
