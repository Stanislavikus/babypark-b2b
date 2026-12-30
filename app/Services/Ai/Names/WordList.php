<?php

namespace App\Services\Ai\Names;

use App\Services\Ai\Keywords\Phrase;

/** Dictionary rows found in a text by any of their words, the longest first. */
final class WordList
{
    /** @var array<string, array<string, mixed>> normalized word => row */
    private array $rows = [];

    /** @var array<string, array<string, array<string, mixed>>> normalized word => every row that has it, by id */
    private array $all = [];

    private string $pattern = '';

    /** @param list<array<string, mixed>> $rows */
    public function __construct(array $rows)
    {
        foreach ($rows as $row) {
            foreach ([...array_values($row['words']), ...(is_array($row['also']) ? $row['also'] : explode(',', $row['also']))] as $forms) {
                foreach (explode('/', $forms) as $word) {
                    $word = Phrase::normalize($word);
                    if ($word !== '') {
                        $this->rows[$word] ??= $row;
                        $this->all[$word][$row['id']] = $row;
                    }
                }
            }
        }
        $words = array_map(static fn (string|int $word): string => preg_quote((string) $word, '/'), array_keys($this->rows));
        usort($words, static fn (string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));
        $this->pattern = '(?<![\p{L}\p{N}\'-])('.implode('|', $words).')(?![\p{L}\p{N}\'-])';
    }

    /** @return array<string, mixed>|null */
    public function row(string $word): ?array
    {
        return $this->rows[Phrase::normalize($word)] ?? null;
    }

    /** @return array<string, array<string, mixed>> all rows with this word, whatever their order in the dictionary */
    public function all(string $word): array
    {
        return $this->all[Phrase::normalize($word)] ?? [];
    }

    /**
     * Finds the first word and cuts it out of the text.
     *
     * @return array<string, mixed>|null the row with the word as it was written under "found"
     */
    public function take(string &$text, string $before = '', string $after = ''): ?array
    {
        if ($this->rows === [] || preg_match('/'.$before.$this->pattern.$after.'/iu', $text, $match, PREG_OFFSET_CAPTURE) !== 1) {
            return null;
        }
        [$word, $offset] = $match[1];
        $text = substr($text, 0, $offset).' '.substr($text, $offset + strlen($word));

        return [...$this->row($word), 'found' => $word];
    }
}
