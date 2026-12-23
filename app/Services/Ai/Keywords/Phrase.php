<?php

namespace App\Services\Ai\Keywords;

/** A search phrase as a list of words that can be compared with other phrases. */
final readonly class Phrase
{
    /** Endings of Ukrainian, Russian and English words, longest first. Enough to match forms, not a full stemmer. */
    private const ENDING = '/(?:ами|ями|ими|ого|ому|ему|ной|ая|яя|ої|ою|ий|ый|ой|ій|ое|ые|их|ых|ів|ов|ев|ей|ам|ям|ах|ях|ies|es|s|[аеєиіїоуюяйьыэ])$/u';

    private const GLUE = ['для', 'в', 'у', 'на', 'з', 'із', 'с', 'и', 'і', 'та', 'по', 'the', 'a', 'for', 'in', 'of'];

    /** @param list<string> $words */
    private function __construct(public string $text, public array $words) {}

    public static function of(string $text): self
    {
        $text = self::normalize($text);
        preg_match_all("/[\p{L}\p{N}]+(?:'[\p{L}\p{N}]+)*/u", $text, $matches);

        return new self($text, $matches[0]);
    }

    public static function normalize(string $text): string
    {
        $text = str_replace(['’', 'ʼ', '`', '‘', 'ё'], ["'", "'", "'", "'", 'е'], mb_strtolower(trim($text)));

        return (string) preg_replace('/\s+/u', ' ', $text);
    }

    /** Whole words only; "model 2" and "model2" are the same. */
    public function contains(string $needle): bool
    {
        return self::hasRun($this->words, implode('', self::of($needle)->words));
    }

    /** Like contains(), in any grammatical form. */
    public function containsForm(string $needle): bool
    {
        return self::hasRun($this->stems(), implode('', self::of($needle)->stems()));
    }

    /** @param list<string> $needles */
    public function containsAny(array $needles): bool
    {
        return array_any($needles, fn (string $needle): bool => $this->contains($needle));
    }

    /** @param list<string> $needles */
    public function containsAnyForm(array $needles): bool
    {
        return array_any($needles, fn (string $needle): bool => $this->containsForm($needle));
    }

    /**
     * The same for phrases that differ only in word order, form or the given words.
     *
     * @param  list<string>  $ignored
     */
    public function similarityKey(array $ignored = []): string
    {
        $skip = array_merge(self::GLUE, ...array_map(static fn (string $word): array => self::of($word)->words, $ignored));
        $words = array_values(array_diff($this->words, $skip)) ?: $this->words;
        // "model 2" and "model2" must meet: a number joins the word before it.
        $joined = [];
        foreach ($words as $word) {
            if ($joined !== [] && preg_match('/^\d+$/', $word) === 1) {
                $joined[array_key_last($joined)] .= $word;
            } else {
                $joined[] = $word;
            }
        }
        $stems = array_values(array_unique(array_map(self::stem(...), $joined)));
        sort($stems);

        return implode(' ', $stems);
    }

    /** @return list<string> */
    private function stems(): array
    {
        return array_map(self::stem(...), $this->words);
    }

    private static function stem(string $word): string
    {
        $stem = (string) preg_replace(self::ENDING, '', $word);

        return mb_strlen($stem) >= 4 ? $stem : $word;
    }

    /** @param list<string> $words */
    private static function hasRun(array $words, string $needle): bool
    {
        if ($needle === '') {
            return false;
        }

        foreach (array_keys($words) as $start) {
            $run = '';
            for ($i = $start; $i < count($words) && strlen($run) < strlen($needle); $i++) {
                $run .= $words[$i];
            }
            if ($run === $needle) {
                return true;
            }
        }

        return false;
    }
}
