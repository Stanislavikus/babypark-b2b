<?php

namespace App\Services\Ai\Attributes;

use App\Support\Fields\MeasureUnits;

/**
 * What a number on a page says besides its value: the lower or the upper end of a range, a limit, or the size of a thing that
 * is folded or packed. A page is right about 105 cm and still says nothing about the smallest height.
 */
final class NumberMeaning
{
    public const string LEAST = 'least';

    public const string MOST = 'most';

    /** Letters before and after a number in which words say what it measures. */
    private const int BESIDE = 60;

    /** A unit may stand between the ends of a range: «from 6 months to 4 years». */
    private const string UNIT = '(?:\s*[\p{L}″"\'′°]{1,12}\.?)?';

    /** @var array<string, mixed>|null */
    private static ?array $words = null;

    /** Which end of a range a field keeps, as its name says it; null for a plain value and for a name with both. */
    public static function limit(AttributeField $field): ?string
    {
        // «Runtime, min» names minutes, «Вага (мін)» in kilograms the lower end.
        $label = $field->unit !== null && preg_match('/^(.*?)[\s,(\[]+([^\s,()\[\]]+)[)\].]*\s*$/us', $field->label, $part) === 1
            && in_array($field->unit, MeasureUnits::after($part[2], [$field->unit]) ?? [], true) ? $part[1] : $field->label;
        $ends = [];
        foreach ([self::LEAST, self::MOST] as $end) {
            // «Вік_від (міс)»: such a short word says it only at the end of a name.
            if (preg_match(self::inName($end), $label) === 1) {
                $ends[] = $end;
            }
        }

        return count($ends) === 1 ? $ends[0] : null;
    }

    private static function inName(string $end): string
    {
        return '/(?<!\p{L})(?:'.self::words()[$end].')(?!\p{L})|[\s_-](?:'.self::words()[$end.'_from_here'].')\s*(?=[(,\[]|$)/iu';
    }

    /**
     * Why a number is no value of the field, though it stands on the page.
     *
     * @param  list<array{int, int, float, bool}>  $numbers  start, end and value of every number of the line in the unit of the field
     * @param  string  $heading  the heading under which the line stands
     */
    public static function contradicts(AttributeField $field, string $line, array $numbers, int $i, string $heading): bool
    {
        [$from, $to] = $numbers[$i];
        $previous = $i === 0 ? 0 : $numbers[$i - 1][1];
        $next = $numbers[$i + 1][0] ?? null;

        return self::isOtherEnd($field, self::end($line, $numbers, $i))
            || self::isOfAnother($field, $line, $from, $to, $previous, $next, $heading);
    }

    /** The same for a zero said in words: «from birth» is where an age starts. */
    public static function contradictsZero(AttributeField $field, string $line, int $from, int $to, string $heading): bool
    {
        preg_match_all('/\d+(?:[.,]\d+)?/', $line, $digits, PREG_OFFSET_CAPTURE);
        $previous = 0;
        $next = null;
        foreach ($digits[0] as [$digit, $at]) {
            if ($at < $from) {
                $previous = $at + strlen($digit);
            } elseif ($at >= $to) {
                $next ??= $at;
            }
        }

        return self::limit($field) === self::MOST || self::isOfAnother($field, $line, $from, $to, $previous, $next, $heading);
    }

    private static function isOtherEnd(AttributeField $field, ?string $end): bool
    {
        $wanted = self::limit($field);

        // «Load» may well be «up to 120 kg». But when the product has a field for the greatest weight, «max. 22 kg» is a value of
        // that field and not the weight of the thing itself.
        return $end !== null && ($wanted === null ? in_array($end, $field->endsElsewhere, true) : $end !== $wanted);
    }

    /**
     * @param  list<array{int, int, float, bool}>  $numbers
     */
    private static function end(string $line, array $numbers, int $i): ?string
    {
        $isRange = static fn (int $low): bool => isset($numbers[$low], $numbers[$low + 1]) && $numbers[$low][2] < $numbers[$low + 1][2]
            && preg_match('/^'.self::UNIT.'\s*(?:[–—‑‐-]|\.{2,3}|…|'.self::words()['to'].')\s*[+−–-]?\s*$/iu', substr($line, $numbers[$low][1], $numbers[$low + 1][0] - $numbers[$low][1])) === 1;
        if ($isRange($i)) {
            return self::LEAST;
        }
        if ($i > 0 && $isRange($i - 1)) {
            return self::MOST;
        }
        [$from, $to] = $numbers[$i];
        // «0+», «0 міс.+»
        if (preg_match('/^'.self::UNIT.'\s?\+(?!\s*\d)/u', substr($line, $to)) === 1) {
            return self::LEAST;
        }
        $end = self::endBefore(substr($line, 0, $from));
        if ($end !== null) {
            return $end;
        }

        // «Максимальна вага дитини: 22 кг»
        $start = $i === 0 ? 0 : $numbers[$i - 1][1];
        $before = substr($line, $start, $from - $start);
        // The dot of «макс. вага» ends no sentence.
        $short = '(?<!\p{L})(?:'.self::words()['least'].'|'.self::words()['most'].')\.\s(*SKIP)(*FAIL)';
        $clause = preg_split('/'.$short.'|[.;|!?]\s|[;|]/iu', $before) ?: [''];
        $clause = (string) end($clause);
        $named = array_filter([self::LEAST, self::MOST], static fn (string $end): bool => preg_match('/(?<!\p{L})(?:'.self::words()[$end].')(?!\p{L})/iu', $clause) === 1);

        return count($named) === 1 ? array_values($named)[0] : null;
    }

    /** The end the words right before a number name: «до 22 кг», «up to approx. 22 kg», «від 6 міс», «≤ 13 kg». */
    private static function endBefore(string $before): ?string
    {
        foreach ([self::MOST => 'to', self::LEAST => 'from'] as $end => $short) {
            if (preg_match('/(?:(?<!\p{L})(?:'.self::words()[$end].'|'.self::words()[$short].')(?:\s*,'.self::UNIT.')?|'.self::words()[$end.'_signs'].')\s*[:.]*\s*(?:(?:'.self::words()['about'].')\.?\s*){0,2}$/iu', $before) === 1) {
                return $end;
            }
        }
        // «до 12 років (150 см)», «до 36 кг/150 см»: the same end in another measure.
        if (preg_match('/^(.*?)(?<![\d.,])\d+(?:[.,]\d+)?'.self::UNIT.'\s*[(\/]\s*$/us', $before, $same) !== 1) {
            return null;
        }

        return preg_match('/\d'.self::UNIT.'\s*[–—‑‐-]\s*$/u', $same[1]) === 1 ? self::MOST : self::endBefore($same[1]);
    }

    private static function isOfAnother(AttributeField $field, string $line, int $from, int $to, int $previous, ?int $next, string $heading): bool
    {
        $near = self::near($line, $from, $to, $previous, $next);
        if (array_any($field->otherMeasures, static fn (string $words): bool => self::namesAll($words, $near))) {
            return true;
        }
        $state = self::state($near) ?? self::state(self::withoutExcluded($heading));

        return $state !== null && $state !== self::state($field->label) && ($state !== 'unfolded' || self::state($field->label) !== null);
    }

    /**
     * The words that belong to a number: they belong to the nearest one, «with the carrycot 13.5 kg, with the seat 13.1 kg».
     */
    private static function near(string $line, int $from, int $to, int $previous, ?int $next): string
    {
        $behind = preg_split('/[.,;|!?]\s|[;|]/u', substr($line, $to, $next === null ? null : max(0, $next - $to))) ?: [''];

        // «З люлькою від народження» is a zero with words of its own.
        return self::withoutExcluded(mb_substr(self::ahead($line, $from, $previous), -self::BESIDE).' '.substr($line, $from, $to - $from).' '.mb_substr($behind[0], 0, self::BESIDE));
    }

    /** The last piece with words before a number and after the one before it. */
    private static function ahead(string $line, int $from, int $previous): string
    {
        $pieces = array_filter(
            preg_split($previous === 0 ? '/[.;|!?]\s/u' : '/[.,;|!?]\s/u', substr($line, $previous, max(0, $from - $previous))) ?: [],
            static fn (string $part): bool => preg_match('/\p{L}{3}/u', $part) === 1,
        );

        return (string) end($pieces);
    }

    /** «Weight without packaging» is no weight of the package. */
    private static function withoutExcluded(string $text): string
    {
        return (string) preg_replace('/(?<!\p{L})(?:'.self::words()['without'].')\s+(?:(?:the|a|an|der|die|das|den)\s+)?\p{L}+/iu', ' ', $text);
    }

    /** A word that names nothing: «for», «від», «der». */
    public static function isSmall(string $word): bool
    {
        return preg_match('/^(?:'.self::words()['small'].')$/iu', $word) === 1;
    }

    /** «Максимальна», «up», «до». */
    public static function isEnd(string $word): bool
    {
        return preg_match('/^(?:'.implode('|', [self::words()['least'], self::words()['most'], self::words()['from'], self::words()['to'], self::words()['least_from_here'], self::words()['most_from_here']]).')$/iu', $word) === 1;
    }

    /**
     * Whether a number says itself that it is a limit: «up to 18 kg», «9 – 18 kg», or stands beside the name of what is limited.
     *
     * @param  list<array{int, int, float, bool}>  $numbers
     */
    public static function isLimitHere(AttributeField $field, string $line, array $numbers, int $i): bool
    {
        [$from, $to] = $numbers[$i];
        if (self::end($line, $numbers, $i) !== null) {
            return ! self::isLimitOfAnother($field, $line, $numbers, $i);
        }
        $near = self::near($line, $from, $to, $i === 0 ? 0 : $numbers[$i - 1][1], $numbers[$i + 1][0] ?? null);

        return array_any($field->limited, static fn (string $words): bool => self::namesAll($words, $near));
    }

    /**
     * «Max. weight of the basket: 5 kg» is a limit, but not the one of «max. weight of the child»: it names the weight and
     * another thing instead of the child. «Max. weight: 22 kg» names no other thing.
     *
     * @param  list<array{int, int, float, bool}>  $numbers
     */
    private static function isLimitOfAnother(AttributeField $field, string $line, array $numbers, int $i): bool
    {
        $words = self::labelOf($line, $numbers, $i);
        $label = implode(' ', $words);
        if (array_any($field->limited, static fn (string $name): bool => self::namesAll($name, $label))) {
            return false;
        }

        return array_any($field->limited, static function (string $name) use ($words): bool {
            $same = array_filter($words, static fn (string $word): bool => DenialReader::names($word, $name));

            return $same !== [] && count($same) < count($words);
        });
    }

    /**
     * What stands before a number without the words of an end: «Child weight: max. 18 kg» is about the child and the weight.
     *
     * @param  list<array{int, int, float, bool}>  $numbers
     * @return list<string>|null null for a number that does not say itself that it is this end of a range
     */
    public static function limitedBy(AttributeField $field, string $line, array $numbers, int $i): ?array
    {
        return self::end($line, $numbers, $i) !== self::limit($field) ? null
            : self::labelOf($line, $numbers, $i > 0 && self::end($line, $numbers, $i - 1) === self::LEAST && self::limit($field) === self::MOST ? $i - 1 : $i);
    }

    /**
     * @param  list<array{int, int, float, bool}>  $numbers
     * @return list<string> the words that name a number
     */
    public static function labelOf(string $line, array $numbers, int $i): array
    {
        preg_match_all('/\p{L}{3,}/u', self::ahead($line, $numbers[$i][0], $i === 0 ? 0 : $numbers[$i - 1][1]), $found);

        return array_values(array_filter($found[0], static fn (string $word): bool => ! self::isEnd($word) && ! self::isSmall($word) && ! self::isWhole($word)));
    }

    /** A word for the whole thing: «загальна», «виробу», «нетто». */
    public static function isWhole(string $word): bool
    {
        return preg_match('/^(?:'.self::words()['whole'].')$/iu', $word) === 1;
    }

    /**
     * Whether the page names what is measured at a number: beside it, or at the start of its line or in the heading above when the
     * number has no other name of its own. «Chassis width: 60 cm; wheelbase width: 50 cm» names the chassis for the first one only.
     *
     * @param  list<array{int, int, float, bool}>  $numbers
     */
    public static function namesPart(AttributeField $field, string $line, array $numbers, int $i, string $heading): bool
    {
        $isNamed = static fn (string $text): bool => array_any($field->part, static fn (string $words): bool => self::namesAll($words, $text));
        [$from, $to] = $numbers[$i];
        $previous = $i === 0 ? 0 : $numbers[$i - 1][1];
        $near = self::near($line, $from, $to, $previous, $numbers[$i + 1][0] ?? null);
        if ($isNamed($near)) {
            // «Seat width on the chassis» is a width of the seat.
            return array_any($field->part, static fn (string $words): bool => self::namesTogether($words, $near));
        }
        $words = self::words();
        $before = (string) preg_replace('/(?<!\p{L})(?:'.implode('|', [$words['least'], $words['most'], $words['from'], $words['to'], $words['about']]).')(?!\p{L})/iu', ' ', self::ahead($line, $from, $previous));
        preg_match_all('/\p{L}{3,}/u', $before, $own);
        // «60 – 65 cm», «60 cm (600 mm)»: the name of the number before it.
        if ($own[0] === [] && $i > 0) {
            return self::namesPart($field, $line, $numbers, $i - 1, $heading);
        }
        if (array_any($own[0], static fn (string $word): bool => ! self::isWhole($word) && ! array_any($field->part, static fn (string $words): bool => DenialReader::names($word, $words)))) {
            return false;
        }
        $lead = self::withoutExcluded(substr($line, 0, $numbers[0][0]));

        return $isNamed($near.' '.($i > 0 && $isNamed($lead) ? '' : $lead).' '.self::withoutExcluded($heading));
    }

    /**
     * Whether the words of a name stand together: in «ширина сидіння на шасі» and «seat width on the chassis» the width is one of
     * the seat. What follows the whole name only makes it more exact.
     */
    private static function namesTogether(string $words, string $text): bool
    {
        preg_match_all('/\p{L}{3,}/u', $words, $parts);
        preg_match_all('/\p{L}{2,}/u', $text, $found);
        $run = [];
        $isAfterAnother = $isSplit = false;
        foreach ($found[0] as $word) {
            $isPart = array_any($parts[0], static fn (string $part): bool => DenialReader::names($part, $word));
            if ($isPart) {
                $isSplit = $isSplit || ($run !== [] && end($run) === '');
                $run[] = $word;
                if (! ($isAfterAnother && $isSplit) && self::namesAll($words, implode(' ', $run))) {
                    return true;
                }
            } elseif (mb_strlen($word) < 3 || self::isSmall($word) || self::isWhole($word)) {
                $run = $run === [] ? [] : [...$run, ''];
            } else {
                [$run, $isSplit, $isAfterAnother] = [[], false, true];
            }
        }

        return false;
    }

    /** «Seat width» is not named by «width» alone. */
    private static function namesAll(string $words, string $text): bool
    {
        preg_match_all('/\p{L}{3,}/u', $words, $found);

        return $found[0] !== [] && array_all($found[0], static fn (string $word): bool => DenialReader::names($word, $text));
    }

    /** The state of a thing a text speaks of, null when it names none or several. */
    private static function state(string $text): ?string
    {
        $named = array_keys(array_filter(self::words()['states'], static fn (string $words): bool => preg_match('/(?<!\p{L})(?:'.$words.')(?!\p{L})/iu', $text) === 1));

        return count($named) === 1 ? $named[0] : null;
    }

    /** @return array<string, mixed> */
    private static function words(): array
    {
        return self::$words ??= require dirname(__DIR__, 4).'/resources/data/number_words.php';
    }
}
