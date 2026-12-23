<?php

namespace App\Services\Ai\Names;

use Illuminate\Support\Str;

/** Takes a supplier name apart by rules. What no rule can place is returned as extra words and never dropped silently. */
final class NameParser
{
    /** Spellings of a unit => its name in every language. */
    private const UNITS = [
        'см|cm' => ['uk' => 'см', 'ru' => 'см', 'en' => 'cm', 'de' => 'cm'],
        'мм|mm' => ['uk' => 'мм', 'ru' => 'мм', 'en' => 'mm', 'de' => 'mm'],
        'кг|kg' => ['uk' => 'кг', 'ru' => 'кг', 'en' => 'kg', 'de' => 'kg'],
        'мл|ml' => ['uk' => 'мл', 'ru' => 'мл', 'en' => 'ml', 'de' => 'ml'],
        'шт|pcs|stk' => ['uk' => 'шт', 'ru' => 'шт', 'en' => 'pcs', 'de' => 'Stk.'],
        'місяців|міс|месяцев|мес|months|monate' => ['uk' => 'місяців', 'ru' => 'месяцев', 'en' => 'months', 'de' => 'Monate'],
        'г|гр|g' => ['uk' => 'г', 'ru' => 'г', 'en' => 'g', 'de' => 'g'],
        'л|l' => ['uk' => 'л', 'ru' => 'л', 'en' => 'l', 'de' => 'l'],
    ];

    private const NUMBER = '\d+(?:[.,]\d+)?';

    private readonly WordList $types;

    private readonly WordList $colors;

    private readonly WordList $brands;

    /**
     * @param  array<string, mixed>  $settings
     * @param  list<string>  $brands  brands the shop already has
     */
    public function __construct(array $settings, array $brands = [])
    {
        $this->brands = new WordList(array_map(static fn (string $brand): array => ['id' => $brand, 'words' => [], 'also' => [$brand]], $brands));
        $this->types = new WordList($settings['types']);
        $this->colors = new WordList($settings['colors']);
    }

    public function parse(NameProduct $product): NameFacts
    {
        // The dictionary is matched without the letter "ё".
        $text = str_replace(['’', 'ʼ', '`', '‘', 'ё'], ["'", "'", "'", "'", 'е'], Str::squish($product->name));
        // An article number of the supplier in front of the name.
        $text = (string) preg_replace('/^(?=\S*\d)[A-Z0-9-]+\s+(?=\p{L})/u', '', $text);
        // A name in quotes may hold any word, so types, colours and sizes are not looked for in it.
        $quoted = [];
        $text = (string) preg_replace_callback('/«[^»]*»|"[^"]*"|“[^”]*”/u', static function (array $match) use (&$quoted): string {
            $quoted[] = $match[0];

            return ' ';
        }, $text);

        foreach ([$product->model, $product->brand, $product->sku] as $known) {
            if (filled($known)) {
                $known = str_replace(['’', 'ʼ', '`', '‘'], "'", $known);
                $text = (string) preg_replace('/(?<![\p{L}\p{N}])'.preg_quote($known, '/').'(?![\p{L}\p{N}])/iu', ' ', $text);
                $quoted = array_values(array_filter($quoted, static fn (string $item): bool => mb_stripos($item, $known) === false));
            }
        }
        $brand = filled($product->brand) ? null : ($this->brands->take($text)['id'] ?? null);
        $text = (string) preg_replace('/(?<!\p{L})(?:т\.\s*м\.|тм|модель|model)(?!\p{L})/iu', ' ', $text);
        $firstWord = trim((string) preg_replace('/^[^\p{L}\p{N}]*([^\s,;]+).*$/us', '$1', $text), ' .,;');

        // A type word leads the name or, after Latin words only, closes the part before the first comma.
        $type = $this->types->take($text, '^[^\p{L}\p{N}]*')
            ?? $this->types->take($text, '^[^,\p{Cyrillic}]*', '\s*(?:,|$)');
        $tail = $this->takeTail($text);
        $color = $this->colors->take($text);

        [$model, $extra] = self::rest($text);
        if ($type === null) {
            // Already reported as an unknown type.
            $extra = array_values(array_diff($extra, [$firstWord]));
        }

        return new NameFacts($type, $firstWord, $brand, $model, $color, $tail, [...$extra, ...$quoted]);
    }

    /** @return array<string, mixed>|null */
    public function color(string $label): ?array
    {
        return $this->colors->row($label);
    }

    /** @return list<array<string, string>> */
    private function takeTail(string &$text): array
    {
        $found = [];
        $take = static function (string $pattern, callable $texts) use (&$text, &$found): void {
            $text = (string) preg_replace_callback($pattern, static function (array $match) use ($texts, &$found): string {
                $found[] = ['at' => $match[0][1], 'texts' => $texts(array_column($match, 0))];

                // The same length keeps the places of the other finds.
                return str_repeat(' ', strlen($match[0][0]));
            }, $text, flags: PREG_OFFSET_CAPTURE);
        };

        $take('/(?<![\p{L}\p{N}])(\d)\s*-?\s*(?:в|in)\s*-?\s*1(?!\p{N})/iu', static fn (array $match): array => [
            'uk' => $match[1].' в 1', 'ru' => $match[1].' в 1', 'en' => $match[1].'-in-1', 'de' => $match[1].'-in-1',
        ]);
        $take('/(?<!\p{L})(?:розмір|размер|size|größe)\s+([\p{L}\p{N}\/-]+)/iu', static fn (array $match): array => [
            'uk' => 'розмір '.$match[1], 'ru' => 'размер '.$match[1], 'en' => 'size '.$match[1], 'de' => 'Größe '.$match[1],
        ]);
        foreach (self::UNITS as $spellings => $unit) {
            $take(
                '/(?<![\p{L}\p{N}])('.self::NUMBER.'(?:\s*[×xх*–-]\s*'.self::NUMBER.')*)\s*(?:'.$spellings.')(?!\p{L})\.?/iu',
                static fn (array $match): array => array_map(static fn (string $name): string => $match[1].' '.$name, $unit),
            );
        }
        usort($found, static fn (array $a, array $b): int => $a['at'] <=> $b['at']);

        return array_column($found, 'texts');
    }

    /**
     * A model is the longest run of Latin words and numbers with at least one letter.
     *
     * @return array{0: string|null, 1: list<string>}
     */
    private static function rest(string $text): array
    {
        $words = preg_split('/\s+/u', trim(str_replace([',', ';'], ' , ', $text)), flags: PREG_SPLIT_NO_EMPTY) ?: [];
        $runs = [[]];
        $extra = [];
        foreach ($words as $word) {
            if (preg_match('/[\p{L}\p{N}]/u', $word) !== 1) {
                $runs[] = [];
            } elseif (preg_match('/\p{Cyrillic}/u', $word) === 1) {
                $extra[] = $word;
                $runs[] = [];
            } else {
                $runs[array_key_last($runs)][] = $word;
            }
        }
        $best = null;
        foreach ($runs as $index => $run) {
            if (preg_match('/\p{L}/u', implode('', $run)) === 1 && ($best === null || count($run) > count($runs[$best]))) {
                $best = $index;
            }
        }
        foreach ($runs as $index => $run) {
            if ($index !== $best) {
                array_push($extra, ...$run);
            }
        }

        return [$best === null ? null : implode(' ', $runs[$best]), $extra];
    }
}
