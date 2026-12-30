<?php

namespace App\Services\Ai\Attributes;

/**
 * Reads whether a page affirms or denies what a model quotes: «Дощовик: ні» is no proof of «yes», and «Дощовик: так» is none
 * of «no», however much of the line the model copied. Read in the sentence of the page, because a denial may stand before,
 * after or inside the quote, or in the heading of a list. What can be read both ways proves nothing.
 */
final class DenialReader
{
    /** Lines above an item in which the heading of its list is looked for. */
    private const int HEADING = 12;

    private const string SENTENCE = '/(?<=[;!•·\n])|(?<=\.)(?=\s)/u';

    /** @var array<string, mixed>|null */
    private static ?array $words = null;

    /**
     * Whether the page answers a question of yes or no this way.
     *
     * @param  string  $line  the line of the page around the quote
     * @param  int  $from  where the quote starts in it
     * @param  int  $to  where it ends
     * @param  string  $before  the page above that line
     * @param  string  $behind  the page under it
     */
    public static function answers(bool $isYes, string $label, string $line, int $from, int $to, string $before = '', string $behind = ''): bool
    {
        [$line, $isListDenied] = self::prepare($line, $before, $behind);
        $sentences = self::touched(self::split(self::SENTENCE, $line), $from, $to);
        $named = array_filter($sentences, static fn (array $sentence): bool => self::names($label, $sentence[1]));
        $sentences = $named === [] ? $sentences : $named;
        if ($sentences === []) {
            return false;
        }
        $isTurned = self::has('denial', $label);

        return array_all($sentences, static function (array $sentence) use ($isYes, $label, $from, $to, $isListDenied, $isTurned): bool {
            [$start, $text] = $sentence;
            if (self::has('unknown', $text)) {
                return false;
            }
            $clauses = self::clauses($text);
            $own = array_filter($clauses, static fn (array $clause): bool => self::names($label, $clause[1]));
            $own = $own === [] ? self::touched($clauses, $from - $start, $to - $start) : $own;
            $answers = array_map(static fn (array $clause): array => self::answer($clause[1]), $own);
            $given = array_unique(array_column(array_filter($answers, static fn (array $answer): bool => $answer[0] !== null), 0));
            if ($given !== []) {
                // «Not suitable for running: yes» answers another question.
                return count($given) === 1 && $given[array_key_first($given)] === $isYes
                    && ($isTurned || ! array_any($answers, static fn (array $answer): bool => $answer[0] !== null && self::has('denial', $answer[1])));
            }
            if ($isTurned) {
                return $isYes && self::has('denial', $text);
            }
            if ($isYes) {
                // «Without a cover, bag» denies the bag too; «a cover, bag, without a net» does not.
                $end = max(array_map(static fn (array $clause): int => $clause[0] + strlen($clause[1]), $own));

                return ! $isListDenied && ! self::has('denial', substr($text, 0, $end)) && ! self::has('denies', $text) && ! self::has('absent', $text)
                    && self::answer($text)[0] !== false;
            }

            // «Rain cover, without a net» denies the net only; «Rain cover, net: not included» denies both.
            return $isListDenied || self::has('absent', $text) || array_all($own, static fn (array $clause): bool => self::has('denial', $clause[1]));
        });
    }

    /** Whether the page denies a value of a list or a text at the quote: «без амортизації», «не шкіра, а тканина». */
    public static function denies(string $value, string $line, int $from, int $to, string $before = '', string $behind = ''): bool
    {
        [$line, $isListDenied] = self::prepare($line, $before, $behind);
        $sentences = self::touched(self::split(self::SENTENCE, $line), $from, $to);
        if (self::has('denial', $value)) {
            // «Без капюшона» is stated by a denial only.
            return ! array_any($sentences, static fn (array $sentence): bool => self::has('denial', $sentence[1]) || self::has('absent', $sentence[1]) || self::answer($sentence[1])[0] === false);
        }
        if ($isListDenied) {
            return true;
        }
        $places = [];
        foreach ($sentences as [$start, $text]) {
            foreach (self::touched(self::clauses($text), $from - $start, $to - $start) as $clause) {
                $places[] = [$clause[1], $text];
            }
        }
        $named = array_filter($places, static fn (array $place): bool => self::names($value, $place[0]));
        $isDenied = static function (array $place) use ($value): bool {
            [$clause, $sentence] = $place;
            $ahead = self::firstName($value, $clause);

            return self::has('absent', $sentence) || self::answer($clause)[0] === false || self::has('denial', $ahead === null ? $clause : substr($clause, 0, $ahead));
        };

        // In another language the word is not found, and any denial in the quote may be about it.
        return $named !== [] ? array_all($named, $isDenied) : array_any($places, $isDenied);
    }

    /** Whether a number or a word at this place is denied: «не підходить від народження», but not «вага без люльки 7 кг». */
    public static function deniesNumber(string $line, int $from, int $to): bool
    {
        $line = self::mask($line);
        foreach (self::touched(self::split(self::SENTENCE, $line), $from, $to) as [$start, $text]) {
            foreach (self::touched(self::clauses($text), $from - $start, $to - $start) as [$offset, $clause]) {
                $behind = substr($clause, max(0, $to - $start - $offset));
                $ahead = substr($clause, 0, max(0, $from - $start - $offset));
                // «Not for children over 22 kg» states the limit.
                $isLimit = preg_match('/(?<!\p{L})(?:'.self::words()['limit'].')\s+$/iu', $ahead) === 1;
                if ((! $isLimit && self::has('denies', $ahead))
                    || preg_match('/^[^\p{L}\d]*(?:\p{L}+\.?\s+){0,2}(?:'.self::words()['denies'].')(?!\p{L})/iu', $behind) === 1) {
                    return true;
                }
            }
        }

        return false;
    }

    /** Whether words of a text stand in another one, in any grammatical form: the start of a word is enough. */
    public static function names(string $name, string $text): bool
    {
        return self::firstName($name, $text) !== null;
    }

    private static function firstName(string $name, string $text): ?int
    {
        preg_match_all('/\p{L}{3,}/u', $name, $found);
        $stems = array_map(static fn (string $word): string => mb_substr($word, 0, max(3, min(6, mb_strlen($word) - 2))), $found[0]);
        // «Захист від бічних ударів» is not named by «від» alone.
        $long = array_filter($stems, static fn (string $stem): bool => mb_strlen($stem) > 3);
        $stems = $long === [] ? $stems : $long;

        return $stems !== [] && preg_match('/(?<!\p{L})(?:'.implode('|', $stems).')/iu', $text, $match, PREG_OFFSET_CAPTURE) === 1 ? $match[0][1] : null;
    }

    /** @return array{?bool, string} the answer that stands for itself in a clause, and what is asked before it */
    private static function answer(string $clause): array
    {
        [$yes, $no, $yesSigns, $noSigns] = [EvidenceReader::word('yes'), EvidenceReader::word('no'), self::words()['yes_signs'], self::words()['no_signs']];
        // «Дощовик: ні», «Дощовик - так», «Дощовик ні», «Чи є дощовик? Ні», «Дощовик ✓»
        if (preg_match('/^(.*?)(?:[:=?|\t]\s*|\s[–—-]\s*)(?:(?<yes>'.$yes.')|(?<no>'.$no.'))(?![\p{L}\d])(?!\s*[:=])/ius', $clause, $match, PREG_UNMATCHED_AS_NULL) !== 1
            && preg_match('/^(.*[\p{L}\d)].*?)\s(?:(?<yes>'.$yes.')|(?<no>'.$no.'))[\s.;!|]*$/ius', $clause, $match, PREG_UNMATCHED_AS_NULL) !== 1
            && preg_match('/^(.*[\p{L})].*?)[\s:=|]+(?:(?<yes>'.$yesSigns.')|(?<no>'.$noSigns.'))[\s.;!|]*$/ius', $clause, $match, PREG_UNMATCHED_AS_NULL) !== 1) {
            return [null, ''];
        }
        // «так / ні» offers both.
        $rest = substr($clause, strlen($match[0]));
        if (preg_match('/^\s*(?:\/|або|или|or|oder)\s*(?:'.$yes.'|'.$no.')(?![\p{L}\d])/iu', $rest) === 1) {
            return [null, ''];
        }

        return [$match['yes'] !== null, $match[1]];
    }

    /** @return array{string, bool} the line with an answer written under it, and whether the heading of its list denies it */
    private static function prepare(string $line, string $before, string $behind): array
    {
        // Two cells of a table: the name on one line, the answer alone on the next one.
        $alone = '\s*(?:'.EvidenceReader::word('yes').'|'.EvidenceReader::word('no').'|'.self::words()['yes_signs'].'|'.self::words()['no_signs'].')[^\S\n|]*(?=[\n|]|$)';
        if (preg_match('/^\n'.$alone.'/iu', $behind, $next) === 1) {
            $line .= $next[0];
        }
        $line = (string) preg_replace_callback('/[\n|](?='.$alone.')/iu', static fn (): string => ':', $line);

        $isListDenied = false;
        foreach (array_slice(array_reverse(explode("\n", rtrim($before, "\n"))), 0, self::HEADING) as $above) {
            if (preg_match('/:\s*$/u', $above) === 1) {
                $isListDenied = self::has('absent', self::mask($above));
                break;
            }
        }

        return [self::mask($line), $isListDenied];
    }

    /** Takes out what only looks like a denial: «не більше 15 кг», «not only». The length stays. */
    private static function mask(string $text): string
    {
        return (string) preg_replace_callback('/(?<!\p{L})(?:'.self::words()['no_denial'].')(?!\p{L})/iu', static fn (array $match): string => str_repeat(' ', strlen($match[0])), $text);
    }

    private static function has(string $kind, string $text): bool
    {
        $words = $kind === 'denial' ? self::words()['denies'].'|'.self::words()['without'] : self::words()[$kind];

        return preg_match('/(?<!\p{L})(?:'.$words.')(?!\p{L})/iu', self::mask($text)) === 1;
    }

    /** @return list<array{int, string}> */
    private static function clauses(string $sentence): array
    {
        return self::split('/(?<=,)(?!\d)|(?<=\|)|(?<=\s)(?=(?:'.self::words()['contrast'].')\s)/iu', $sentence);
    }

    /** @return list<array{int, string}> where a part starts, and the part */
    private static function split(string $pattern, string $text): array
    {
        return array_map(static fn (array $part): array => [$part[1], $part[0]], preg_split($pattern, $text, -1, PREG_SPLIT_NO_EMPTY | PREG_SPLIT_OFFSET_CAPTURE) ?: []);
    }

    /**
     * @param  list<array{int, string}>  $parts
     * @return list<array{int, string}>
     */
    private static function touched(array $parts, int $from, int $to): array
    {
        return array_values(array_filter($parts, static fn (array $part): bool => $part[0] < $to && $from < $part[0] + strlen($part[1])));
    }

    /** @return array<string, mixed> */
    private static function words(): array
    {
        return self::$words ??= require dirname(__DIR__, 4).'/resources/data/evidence_words.php';
    }
}
