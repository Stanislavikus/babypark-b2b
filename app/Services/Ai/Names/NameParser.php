<?php

namespace App\Services\Ai\Names;

use App\Enums\AiNameWordKind;
use Illuminate\Support\Str;
use Illuminate\Translation\MessageSelector;

/** Takes a supplier name apart by rules. What no rule can place is returned as extra words and never dropped silently. */
final class NameParser
{
    /** Marks the place of a known article number: a private character no name holds. */
    private const CODE = "\u{E000}";

    private const PREPOSITION = '(?<![\p{L}\p{N}])(?:для|до|на|з|із|зі|від|під|в|у|с|со|к|от|под|for|to|with|für|zu|mit|na|do|dla|z)(?![\p{L}\p{N}])';

    private const NUMBER = '\d+(?:[.,]\d+)?';

    private const LATIN = [
        'а' => 'a', 'е' => 'e', 'і' => 'i', 'о' => 'o', 'р' => 'p', 'с' => 'c', 'у' => 'y', 'х' => 'x',
        'А' => 'A', 'В' => 'B', 'Е' => 'E', 'І' => 'I', 'К' => 'K', 'М' => 'M', 'Н' => 'H', 'О' => 'O', 'Р' => 'P', 'С' => 'C', 'Т' => 'T', 'Х' => 'X',
    ];

    private readonly WordList $types;

    private readonly WordList $colors;

    private readonly WordList $brands;

    private readonly WordList $values;

    private readonly WordList $services;

    /** @var array<string, array<string, list<string>>> pattern of the spellings => forms per language */
    private readonly array $units;

    /**
     * @param  array<string, mixed>  $settings
     * @param  list<string>  $brands  brands the shop already has
     */
    public function __construct(array $settings, array $brands = [])
    {
        $this->brands = new WordList(array_map(static fn (string $brand): array => ['id' => $brand, 'words' => [], 'also' => [$brand]], $brands));
        $this->types = new WordList($settings['types']);
        $this->colors = new WordList($settings['colors']);
        $isService = static fn (array $row): bool => $row['kind'] === AiNameWordKind::Service->value;
        $this->services = new WordList(self::asSuppliersWrite(array_filter($settings['values'], $isService)));
        $this->values = new WordList(self::asSuppliersWrite(array_filter($settings['values'], static fn (array $row): bool => ! $isService($row))));
        $this->units = self::units($settings['units']);
    }

    /**
     * A free word is recognised in the language of the original only: «Dog» for buyers must not be cut out of a model name.
     *
     * @param  array<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private static function asSuppliersWrite(array $rows): array
    {
        return array_values(array_map(static fn (array $row): array => [
            ...$row,
            'words' => [$row['words'][NameSettings::languages()[0]]],
            'texts' => $row['words'],
        ], $rows));
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, array<string, list<string>>> pattern of all spellings of a unit => its forms by language
     */
    public static function units(array $rows): array
    {
        $units = [];
        foreach ($rows as $row) {
            $forms = array_map(static fn (string $words): array => array_map(trim(...), explode('/', $words)), $row['words']);
            $spellings = array_filter([...array_merge(...array_values($forms)), ...array_map(trim(...), explode(',', $row['also']))], filled(...));
            usort($spellings, static fn (string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));
            $patterns = array_map(
                static fn (string $word): string => (mb_strlen($word) === 1 ? '(?-i:' : '(?:').preg_quote(rtrim($word, '.'), '/').')',
                array_unique($spellings),
            );
            if ($patterns !== []) {
                $units[implode('|', $patterns)] = $forms;
            }
        }

        return $units;
    }

    /** @param list<string> $known values already taken from fields: they are not read once more */
    public function parse(string $original, NameProduct $product, array $known = []): NameFacts
    {
        // The dictionary is matched without the letter "ё".
        $text = str_replace('ё', 'е', self::withoutLatinLookalikes(self::oneApostrophe(Str::squish($original))));
        // A name in quotes or asterisks may hold any word, so types, colours and sizes are not looked for in it.
        $quoted = [];
        $text = (string) preg_replace_callback('/«[^»]*»|(?<!\d)"[^"]*"|“[^”]*”|\*[^*]+\*/u', static function (array $match) use (&$quoted): string {
            $quoted[] = $match[0];

            return ' ';
        }, $text);

        $removed = [];
        while (($service = $this->services->take($text)) !== null) {
            $removed[] = $service['found'];
        }
        $text = (string) preg_replace('/^[\s.,;:!-]+/u', '', $text);

        $codes = array_filter([$product->sku, ...$product->codes], filled(...));
        foreach (array_filter([$product->model, $product->brand, ...$codes, ...$known], filled(...)) as $word) {
            $pattern = '/(?<![\p{L}\p{N}])'.preg_quote(self::oneApostrophe($word), '/').'(?![\p{L}\p{N}])/iu';
            $isCode = in_array($word, $codes, true);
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
            ?? $this->types->take($text, '^[^,\p{Cyrillic}]*', '\s*(?:,|$)')
            ?? $this->confirmedType($product);
        $values = [];
        foreach ($quoted as $index => $item) {
            $row = $this->values->row(self::unquoted($item));
            if ($row !== null) {
                $values[$row['id']] ??= [...$row, 'words' => $row['texts'], 'found' => self::unquoted($item), 'quoted' => true];
                unset($quoted[$index]);
            }
        }
        while (($value = $this->values->take($text)) !== null) {
            $values[$value['id']] ??= [...$value, 'words' => $value['texts'], 'quoted' => false];
        }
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
            [...$extra, ...$rest, ...array_values($quoted)],
            array_values($values),
            $removed,
        );
    }

    public static function isQuoted(string $text): bool
    {
        return preg_match('/^(?:«.*»|".*"|“.*”|\*.*\*)$/us', $text) === 1;
    }

    public static function unquoted(string $text): string
    {
        return self::isQuoted($text) ? trim(mb_substr($text, 1, -1)) : $text;
    }

    /** Price lists mix alphabets: a Latin "i" inside «сiтка» breaks every comparison. */
    public static function withoutLatinLookalikes(string $text): string
    {
        return (string) preg_replace_callback(
            '/[\p{L}\']*\p{Cyrillic}[\p{L}\']*/u',
            static fn (array $match): string => self::isLatinWithLookalikes($match[0]) ? strtr($match[0], self::LATIN) : strtr($match[0], ['i' => 'і', 'I' => 'І', 'a' => 'а', 'e' => 'е', 'o' => 'о', 'p' => 'р', 'c' => 'с', 'x' => 'х', 'y' => 'у']),
            $text,
        );
    }

    /** «Сruiserfix» with a Cyrillic first letter is a Latin word, «сiтка» is not. */
    private static function isLatinWithLookalikes(string $word): bool
    {
        return preg_match_all('/\p{Latin}/u', $word) > preg_match_all('/\p{Cyrillic}/u', $word)
            && preg_match('/\p{Cyrillic}/u', strtr($word, self::LATIN)) !== 1;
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
        // «Orange/Silver» is one value: a half of it must not stay with the model.
        if (preg_match('/(?<![\p{L}\p{N}\/])(?:[\p{L}-]+\/)*'.preg_quote($color, '/').'(?:\/[\p{L}-]+)*(?![\p{L}\p{N}\/])/iu', $before, $pair, PREG_OFFSET_CAPTURE) === 1
            && str_contains($pair[0][0], '/')) {
            $text = substr($before, 0, $pair[0][1]).' '.substr($before, $pair[0][1] + strlen($pair[0][0]));

            return $pair[0][0];
        }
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

    /** @return array<string, array<string, mixed>> every type of goods this word may mean, by id */
    public function typesOf(string $word): array
    {
        return $this->types->all($word);
    }

    /**
     * The type of goods of a name that starts with other words: «Складаний силіконовий кошик-пароварка». Good enough for a
     * category, not for a name. After a preposition a word says what the thing is for: «Чохол для коляска-люлька» is no stroller.
     *
     * @return array<string, mixed>|null
     */
    public function typeInside(string $original): ?array
    {
        $text = str_replace('ё', 'е', self::withoutLatinLookalikes(self::oneApostrophe(Str::squish($original))));
        $text = (string) preg_replace('/«[^»]*»|"[^"]*"|“[^”]*”|\*[^*]+\*/u', ' ', $text);
        $before = '^(?:(?!'.self::PREPOSITION.').)*?';

        return $this->types->take($text, $before);
    }

    /**
     * The type of a name that states none, «Revit»: what the card says, else the manufacturer. Several different answers are none.
     *
     * @return array<string, mixed>|null the word found in the name is empty
     */
    private function confirmedType(NameProduct $product): ?array
    {
        $rows = array_merge([], ...array_map(fn (string $word): array => array_values($this->types->all($word)), $product->types));
        foreach ($rows === [] ? $product->titles : [] as $title) {
            $title = self::withoutLatinLookalikes(self::oneApostrophe($title));
            // A set names several types: «Коляска й автокрісло».
            while (($row = $this->typeInside($title)) !== null) {
                $rows[] = $row;
                $shorter = (string) preg_replace('/'.preg_quote($row['found'], '/').'/iu', ' ', $title, 1);
                if ($shorter === $title) {
                    break;
                }
                $title = $shorter;
            }
        }
        $rows = array_column($rows, null, 'id');

        return count($rows) === 1 ? [...reset($rows), 'found' => ''] : null;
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
        $take('/(?<![\p{L}-])(?:розмір|размер|size|größe)\s+([xsmlхсмл]{1,4}|\p{L}*\d[\p{L}\p{N}\/-]*)(?![\p{L}\p{N}])/iu', $size);
        // A letter size standing alone between commas or dashes.
        $take('/(?<=[,;]\s|\s[-–—]\s)(XXS|XS|S|M|L|XL|XXL|XXXL)(?=\s*(?:$|[,;]|\s[-–—]\s))/u', $size);
        foreach ($this->units as $spellings => $unit) {
            $take(
                '/(?<![\p{L}\p{N}])('.self::NUMBER.'(?:\s*[×xх*–-]\s*'.self::NUMBER.')*)\s*(?:'.$spellings.')(?![\p{L}\p{N}])(?!(?<=\d(?-i:[A-Z]))-\d)\.?/iu',
                // «18V-50» is an article number, not 18 volts.
                static function (array $match) use ($unit): array {
                    $number = (string) preg_replace(['/\s*[×xх*]\s*/u', '/\s*[–-]\s*/u'], [' × ', '–'], $match[1]);
                    $texts = [];
                    foreach ($unit as $locale => $forms) {
                        $texts[$locale] = $number.' '.self::plural($locale, $match[1], $forms);
                    }

                    return $texts;
                },
            );
        }
        // A double size: «92/98».
        $take('/(?<=\s)(\d{2,3}\/\d{2,3})(?=\s|$|[,;)])/u', static fn (array $match): array => array_fill_keys(NameSettings::languages(), $match[1]));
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
        $index = ctype_digit($last) ? (new MessageSelector)->getPluralIndex($locale, (int) $last) : count($forms) - 1;

        return $forms[min($index, count($forms) - 1)];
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
