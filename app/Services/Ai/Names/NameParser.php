<?php

namespace App\Services\Ai\Names;

use Illuminate\Support\Str;
use Illuminate\Translation\MessageSelector;

/** Takes a supplier name apart by rules. What no rule can place is returned as extra words and never dropped silently. */
final class NameParser
{
    /** Spellings of a unit => its name in every language; a list holds the plural forms in the order of the framework. */
    private const UNITS = [
        'см|cm' => ['uk' => 'см', 'ru' => 'см', 'en' => 'cm', 'de' => 'cm'],
        'мм|mm' => ['uk' => 'мм', 'ru' => 'мм', 'en' => 'mm', 'de' => 'mm'],
        'кг|kg' => ['uk' => 'кг', 'ru' => 'кг', 'en' => 'kg', 'de' => 'kg'],
        'мл|ml' => ['uk' => 'мл', 'ru' => 'мл', 'en' => 'ml', 'de' => 'ml'],
        'шт|pcs|stk' => ['uk' => 'шт', 'ru' => 'шт', 'en' => 'pcs', 'de' => 'Stk.'],
        'місяців|місяці|місяць|міс|месяцев|месяца|месяц|мес|months|month|monate|monat' => [
            'uk' => ['місяць', 'місяці', 'місяців'], 'ru' => ['месяц', 'месяца', 'месяцев'], 'en' => ['month', 'months'], 'de' => ['Monat', 'Monate'],
        ],
        'г|гр|g' => ['uk' => 'г', 'ru' => 'г', 'en' => 'g', 'de' => 'g'],
        'л|l' => ['uk' => 'л', 'ru' => 'л', 'en' => 'l', 'de' => 'l'],
    ];

    /** Marks the place of a known article number: a private character no name holds. */
    private const CODE = "\u{E000}";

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

    public function parse(string $original, NameProduct $product): NameFacts
    {
        // The dictionary is matched without the letter "ё".
        $text = str_replace('ё', 'е', self::withoutLatinLookalikes(self::oneApostrophe(Str::squish($original))));
        // A name in quotes or asterisks may hold any word, so types, colours and sizes are not looked for in it.
        $quoted = [];
        $text = (string) preg_replace_callback('/«[^»]*»|"[^"]*"|“[^”]*”|\*[^*]+\*/u', static function (array $match) use (&$quoted): string {
            $quoted[] = $match[0];

            return ' ';
        }, $text);

        $codes = array_filter([$product->sku, ...$product->codes], filled(...));
        foreach (array_filter([$product->model, $product->brand, ...$codes], filled(...)) as $known) {
            $pattern = '/(?<![\p{L}\p{N}])'.preg_quote(self::oneApostrophe($known), '/').'(?![\p{L}\p{N}])/iu';
            $isCode = in_array($known, $codes, true);
            $text = (string) preg_replace_callback(
                $pattern,
                // A colour is expected after a number inside the name, not after one in front of it.
                static fn (array $match): string => $isCode && preg_match('/\p{L}/u', substr($text, 0, $match[0][1])) === 1 ? ' '.self::CODE.' ' : ' ',
                $text,
                flags: PREG_OFFSET_CAPTURE,
            );
            $quoted = array_values(array_filter($quoted, static fn (string $item): bool => preg_match($pattern, $item) !== 1));
        }
        $extra = [];
        // It looks like an article number, but the product does not have it: «3D Коляска».
        $text = (string) preg_replace_callback('/^\s*((?=\S*\d)[A-Z0-9-]+)\s+(?=\p{Cyrillic})/u', static function (array $match) use (&$extra): string {
            $extra[] = $match[1];

            return ' ';
        }, $text);
        $brand = filled($product->brand) ? null : ($this->brands->take($text)['id'] ?? null);
        $text = (string) preg_replace('/(?<!\p{L})(?:т\.\s*м\.|тм|модель|model)(?!\p{L})/iu', ' ', $text);
        $firstWord = trim((string) preg_replace('/^[^\p{L}\p{N}]*([^\s,;]+).*$/us', '$1', $text), ' .,;');

        // A type word leads the name. Latin words may stand before a Cyrillic type, or before a type that ends the first part.
        $type = $this->types->take($text, '^[^\p{L}\p{N}]*')
            ?? $this->types->take($text, '^[^,\p{Cyrillic}]*(?=\p{Cyrillic})')
            ?? $this->types->take($text, '^[^,\p{Cyrillic}]*', '\s*(?:,|$)');
        $tail = $this->takeTail($text);
        $originalColor = $this->takeColor($text);

        [$model, $rest] = self::rest($text);
        if ($type === null) {
            // Already reported as an unknown type.
            $rest = array_values(array_diff($rest, [$firstWord]));
        }

        return new NameFacts(
            $type,
            $firstWord,
            $brand,
            $model,
            $originalColor,
            $originalColor === null ? null : $this->colors->row($originalColor),
            $tail,
            [...$extra, ...$rest, ...$quoted],
        );
    }

    /** Price lists mix alphabets: a Latin "i" inside «сiтка» breaks every comparison. */
    public static function withoutLatinLookalikes(string $text): string
    {
        return (string) preg_replace_callback(
            '/[\p{L}\']*\p{Cyrillic}[\p{L}\']*/u',
            static fn (array $match): string => strtr($match[0], ['i' => 'і', 'I' => 'І', 'a' => 'а', 'e' => 'е', 'o' => 'о', 'p' => 'р', 'c' => 'с', 'x' => 'х', 'y' => 'у']),
            $text,
        );
    }

    private static function oneApostrophe(string $text): string
    {
        return str_replace(['’', 'ʼ', '`', '‘'], "'", $text);
    }

    /** Takes out the colour exactly as the supplier wrote it, known to the dictionary or not. */
    private function takeColor(string &$text): ?string
    {
        $end = '(?=\s*(?:[,;()'.self::CODE.']|\s[-–—]\s|$))';
        $words = '(\p{L}[\p{L}\'-]*(?:\s+\p{L}[\p{L}\'-]*){0,2})';
        // Named as a colour, or written right after the article number of this product.
        foreach (['/(?<!\p{L})(?:колір|цвет|colou?r|farbe)\s*:?\s+'.$words.$end.'/iu', '/'.self::CODE.'\s*'.$words.$end.'/iu'] as $pattern) {
            if (preg_match($pattern, $text, $match, PREG_OFFSET_CAPTURE) === 1) {
                [$color, $at] = $match[1];
                $text = substr($text, 0, $match[0][1]).' '.substr($text, $at + strlen($color));

                return $color;
            }
        }

        $before = $text;
        $found = $this->colors->take($text);
        if ($found === null) {
            return null;
        }
        $color = $found['found'];
        // «Petrol Blue» and «Grey Lime» are names of their own, not blue and grey.
        $latin = '\p{Latin}[\p{Latin}\'-]*';
        $compounds = [
            '/(?:[,;]|\s[-–—]\s)\s*('.$latin.'(?:\s+'.$latin.'){0,2})'.$end.'/iu',
            '/(?<!\p{L})((?:(?:dark|light|темно|світло|светло)[\s-]+)?'.preg_quote($color, '/').'(?:\s+'.$latin.'){0,2})(?![\p{L}\p{N}])/iu',
        ];
        foreach ($compounds as $pattern) {
            preg_match_all($pattern, $before, $matches, PREG_OFFSET_CAPTURE);
            foreach ($matches[1] as [$name, $at]) {
                if (mb_strlen($name) > mb_strlen($color) && mb_stripos($name, $color) !== false) {
                    $text = substr($before, 0, $at).' '.substr($before, $at + strlen($name));

                    return $name;
                }
            }
        }

        return $color;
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
        $size = static fn (array $match): array => [
            'uk' => 'розмір '.$match[1], 'ru' => 'размер '.$match[1], 'en' => 'size '.$match[1], 'de' => 'Größe '.$match[1],
        ];
        $take('/(?<!\p{L})(?:розмір|размер|size|größe)\s+([\p{L}\p{N}\/-]+)/iu', $size);
        // A letter size standing alone between commas or dashes.
        $take('/(?<=[,;]\s|\s[-–—]\s)(XXS|XS|S|M|L|XL|XXL|XXXL)(?=\s*(?:$|[,;]|\s[-–—]\s))/u', $size);
        foreach (self::UNITS as $spellings => $unit) {
            $take(
                '/(?<![\p{L}\p{N}])('.self::NUMBER.'(?:\s*[×xх*–-]\s*'.self::NUMBER.')*)\s*(?:'.$spellings.')(?!\p{L})\.?/iu',
                static function (array $match) use ($unit): array {
                    $texts = [];
                    foreach ($unit as $locale => $name) {
                        $texts[$locale] = $match[1].' '.(is_array($name) ? self::plural($locale, $match[1], $name) : $name);
                    }

                    return $texts;
                },
            );
        }
        usort($found, static fn (array $a, array $b): int => $a['at'] <=> $b['at']);

        return array_column($found, 'texts');
    }

    /**
     * The form of a word that agrees with the last number of a range: "0-3 місяці", "3-6 місяців".
     *
     * @param  list<string>  $forms
     */
    private static function plural(string $locale, string $number, array $forms): string
    {
        preg_match('/'.self::NUMBER.'$/', $number, $last);
        $last = $last[0] ?? '';

        return ctype_digit($last) ? $forms[(new MessageSelector)->getPluralIndex($locale, (int) $last)] : $forms[count($forms) - 1];
    }

    /**
     * A model is the longest run of Latin words and numbers with at least one letter.
     *
     * @return array{0: string|null, 1: list<string>}
     */
    private static function rest(string $text): array
    {
        $words = preg_split('/\s+/u', trim(str_replace([',', ';', self::CODE], ' , ', $text)), flags: PREG_SPLIT_NO_EMPTY) ?: [];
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

        return [$best === null ? null : rtrim(implode(' ', $runs[$best]), '-'), $extra];
    }
}
