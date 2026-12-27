<?php

namespace App\Services\Ai\Names;

use App\Enums\AiNameBlock;
use App\Enums\AiNameSeparator;
use App\Enums\AiNameWordKind;
use App\Services\Ai\Process\ProcessSettings;
use Illuminate\Support\Str;

/**
 * Settings of the product name process. The built-in standard holds the order of blocks, common colours and units of
 * measure; product types and other words belong to a workspace, because the platform names no product category.
 */
final readonly class NameSettings implements ProcessSettings
{
    public const PROCESS = 'name';

    /** Grammatical gender of a type word; colour forms follow this order. */
    public const FORMS = ['m', 'f', 'n', 'p'];

    /** Languages where a colour agrees with the type word. */
    public const AGREEING = ['uk', 'ru'];

    public const DICTIONARIES = ['types', 'values', 'colors', 'units'];

    public const MAX_WORDS = 300;

    private const WORD_LENGTH = 120;

    private const VARIANTS_LENGTH = 500;

    private const AFFIX_LENGTH = 30;

    /** Forms per language, then the filter colour of a shade. */
    private const COLORS = [
        ['black', 'чорний/чорна/чорне/чорні', 'чёрный/чёрная/чёрное/чёрные', 'black', 'schwarz'],
        ['white', 'білий/біла/біле/білі', 'белый/белая/белое/белые', 'white', 'weiß'],
        ['grey', 'сірий/сіра/сіре/сірі', 'серый/серая/серое/серые', 'grey', 'grau'],
        ['beige', 'бежевий/бежева/бежеве/бежеві', 'бежевый/бежевая/бежевое/бежевые', 'beige', 'beige'],
        ['brown', 'коричневий/коричнева/коричневе/коричневі', 'коричневый/коричневая/коричневое/коричневые', 'brown', 'braun'],
        ['blue', 'синій/синя/синє/сині', 'синий/синяя/синее/синие', 'blue', 'blau'],
        ['light_blue', 'блакитний/блакитна/блакитне/блакитні', 'голубой/голубая/голубое/голубые', 'light blue', 'hellblau'],
        ['green', 'зелений/зелена/зелене/зелені', 'зелёный/зелёная/зелёное/зелёные', 'green', 'grün'],
        ['mint', 'м’ятний/м’ятна/м’ятне/м’ятні', 'мятный/мятная/мятное/мятные', 'mint', 'mintgrün'],
        ['red', 'червоний/червона/червоне/червоні', 'красный/красная/красное/красные', 'red', 'rot'],
        ['pink', 'рожевий/рожева/рожеве/рожеві', 'розовый/розовая/розовое/розовые', 'pink', 'rosa'],
        ['purple', 'фіолетовий/фіолетова/фіолетове/фіолетові', 'фиолетовый/фиолетовая/фиолетовое/фиолетовые', 'purple', 'lila'],
        ['yellow', 'жовтий/жовта/жовте/жовті', 'жёлтый/жёлтая/жёлтое/жёлтые', 'yellow', 'gelb'],
        ['orange', 'помаранчевий/помаранчева/помаранчеве/помаранчеві', 'оранжевый/оранжевая/оранжевое/оранжевые', 'orange', 'orange'],
        ['anthracite', 'антрацитовий/антрацитова/антрацитове/антрацитові', 'антрацитовый/антрацитовая/антрацитовое/антрацитовые', 'anthracite', 'anthrazit', 'grey'],
        ['coffee', 'кавовий/кавова/кавове/кавові', 'кофейный/кофейная/кофейное/кофейные', 'coffee', 'kaffeebraun', 'brown'],
        ['dark_brown', 'темно-коричневий/темно-коричнева/темно-коричневе/темно-коричневі', 'тёмно-коричневый/тёмно-коричневая/тёмно-коричневое/тёмно-коричневые', 'dark brown', 'dunkelbraun', 'brown'],
    ];

    /** Name per language, then supplier spellings. A unit of one letter is matched with its case. Forms after a slash follow the number: one, few, many. */
    private const UNITS = [
        ['mm', 'мм', 'мм', 'mm', 'mm'],
        ['cm', 'см', 'см', 'cm', 'cm'],
        ['m', 'м', 'м', 'm', 'm'],
        ['inch', 'дюйм/дюйми/дюймів', 'дюйм/дюйма/дюймов', 'in', 'Zoll', 'inch,″'],
        ['g', 'г', 'г', 'g', 'g', 'гр'],
        ['kg', 'кг', 'кг', 'kg', 'kg'],
        ['ml', 'мл', 'мл', 'ml', 'ml'],
        ['l', 'л', 'л', 'l', 'l', 'Л,L'],
        ['w', 'Вт', 'Вт', 'W', 'W'],
        ['v', 'В', 'В', 'V', 'V'],
        ['mah', 'мА·год', 'мА·ч', 'mAh', 'mAh', 'мач,маг,мАгод'],
        ['mb', 'МБ', 'МБ', 'MB', 'MB'],
        ['gb', 'ГБ', 'ГБ', 'GB', 'GB', 'гіг'],
        ['tb', 'ТБ', 'ТБ', 'TB', 'TB'],
        ['pcs', 'шт', 'шт', 'pcs', 'Stk.', 'stk'],
        ['month', 'місяць/місяці/місяців', 'месяц/месяца/месяцев', 'month/months', 'Monat/Monate', 'міс,мес'],
        ['year', 'рік/роки/років', 'год/года/лет', 'year/years', 'Jahr/Jahre', 'року'],
    ];

    /** @return list<string> */
    public static function languages(): array
    {
        return array_values((array) config('content_locales.locales'));
    }

    public static function process(): string
    {
        return self::PROCESS;
    }

    public static function platformOnly(): array
    {
        return [];
    }

    public static function defaults(): array
    {
        $order = array_column(AiNameBlock::STANDARD, 'value');
        $orders = [
            'de' => ['brand', 'type', 'model', 'extra', 'color', 'tail'],
            'en' => ['brand', 'model', 'type', 'extra', 'color', 'tail'],
        ];

        $words = static fn (array $row): array => array_map(
            static fn (string $locale): string => ['uk' => $row[1], 'ru' => $row[2], 'en' => $row[3], 'de' => $row[4]][$locale] ?? '',
            self::byLanguage(),
        );

        return [
            'blocks' => array_map(static fn (string $locale): array => $orders[$locale] ?? $order, self::byLanguage()),
            'type_blocks' => [],
            'block_options' => [],
            'max_length' => 150,
            'required' => ['type', 'brand', 'model'],
            'keep_manual' => true,
            'trust_color_field' => false,
            // New products of a source created after this moment are filled by the dictionary; empty = never.
            'prepare_since' => '',
            'types' => [],
            'values' => [],
            'colors' => array_map(static fn (array $row): array => ['id' => $row[0], 'words' => $words($row), 'also' => '', 'base' => $row[5] ?? ''], self::COLORS),
            'units' => array_map(static fn (array $row): array => ['id' => $row[0], 'words' => $words($row), 'also' => $row[5] ?? ''], self::UNITS),
        ];
    }

    public static function normalize(array $input): array
    {
        $defaults = self::defaults();
        $input = [...$defaults, ...array_intersect_key($input, $defaults)];
        $types = self::dictionary('types', $input['types']);
        $known = array_flip(array_column($types, 'id'));

        return [
            'blocks' => self::orders($input['blocks'], $defaults['blocks']),
            'type_blocks' => array_map(
                static fn (mixed $orders): array => self::orders($orders, $defaults['blocks']),
                array_intersect_key((array) $input['type_blocks'], $known),
            ),
            'block_options' => self::options($input['block_options']),
            'max_length' => min(255, max(30, (int) $input['max_length'])),
            'required' => array_values(array_diff(self::blocks($input['required']), [AiNameBlock::Extra->value])),
            'keep_manual' => (bool) $input['keep_manual'],
            'trust_color_field' => (bool) $input['trust_color_field'],
            'prepare_since' => self::moment($input['prepare_since']),
            'types' => $types,
            'values' => self::dictionary('values', $input['values']),
            'colors' => self::dictionary('colors', $input['colors']),
            'units' => self::dictionary('units', $input['units']),
        ];
    }

    /**
     * @param  array<string, mixed>  $settings
     * @return array<string, list<string>> language => order of blocks for the type
     */
    public static function ordersFor(array $settings, ?string $typeId): array
    {
        return $settings['type_blocks'][$typeId ?? ''] ?? $settings['blocks'];
    }

    /** @return array{separator: string, prefix: array<string, string>, suffix: array<string, string>} how a part is written */
    public static function optionsFor(array $settings, string $block): array
    {
        return $settings['block_options'][$block] ?? [
            'separator' => AiNameBlock::separator($block)->value,
            'prefix' => array_map(static fn (): string => '', self::byLanguage()),
            'suffix' => array_map(static fn (): string => '', self::byLanguage()),
        ];
    }

    /**
     * @param  array<string, mixed>  $settings
     * @return list<string> parts used by any rule in any language
     */
    public static function usedBlocks(array $settings): array
    {
        return array_values(array_unique(array_merge(...array_map(
            static fn (array $orders): array => array_merge(...array_values($orders)),
            [$settings['blocks'], ...array_values($settings['type_blocks'])],
        ))));
    }

    /**
     * The found word is kept as a spelling too, so the shown name can be changed without losing recognition.
     *
     * @return array{id: string, words: array<string, string>, also: string, gender: array<string, string>, without_model: bool, note: string, base: string, kind: string, field: string, category: int|null}
     */
    public static function newWord(string $word = ''): array
    {
        return [
            'id' => Str::lower(Str::random(10)),
            'words' => [...array_fill_keys(self::languages(), ''), self::languages()[0] => $word],
            'also' => $word,
            'gender' => array_fill_keys(self::AGREEING, self::FORMS[0]),
            'without_model' => false,
            'note' => '',
            'base' => '',
            'kind' => AiNameWordKind::Translate->value,
            'field' => '',
            'category' => null,
        ];
    }

    /** @return array<string, string> */
    private static function byLanguage(): array
    {
        return array_combine(self::languages(), self::languages());
    }

    /**
     * @param  array<string, list<string>>  $defaults
     * @return array<string, list<string>>
     */
    private static function orders(mixed $orders, array $defaults): array
    {
        $result = [];
        foreach ($defaults as $locale => $default) {
            $result[$locale] = self::blocks(is_array($orders) ? ($orders[$locale] ?? $default) : $default) ?: $default;
        }

        return $result;
    }

    /** @return list<string> */
    private static function blocks(mixed $blocks): array
    {
        $blocks = array_filter((array) $blocks, AiNameBlock::isBlock(...));

        return array_values(array_unique($blocks));
    }

    /** @return array<string, array<string, mixed>> only what differs from the usual look of a part */
    private static function options(mixed $rows): array
    {
        $result = [];
        foreach ((array) $rows as $block => $row) {
            if (! is_array($row) || ! AiNameBlock::isBlock($block)) {
                continue;
            }
            $texts = static fn (string $key): array => array_map(
                static fn (string $locale): string => self::text($row[$key][$locale] ?? '', self::AFFIX_LENGTH),
                self::byLanguage(),
            );
            $options = [
                'separator' => (AiNameSeparator::tryFrom(is_string($row['separator'] ?? null) ? $row['separator'] : '') ?? AiNameBlock::separator($block))->value,
                'prefix' => $texts('prefix'),
                'suffix' => $texts('suffix'),
            ];
            if ($options !== self::optionsFor(['block_options' => []], $block)) {
                $result[$block] = $options;
            }
        }
        ksort($result);

        return $result;
    }

    /** @return list<array<string, mixed>> */
    private static function dictionary(string $dictionary, mixed $rows): array
    {
        $result = [];
        foreach (array_slice((array) $rows, 0, self::MAX_WORDS) as $row) {
            $id = is_array($row) && is_string($row['id'] ?? null) ? $row['id'] : '';
            if (preg_match('/^[a-z0-9_]{1,40}$/', $id) !== 1 || isset($result[$id])) {
                continue;
            }
            $words = [];
            foreach (self::languages() as $locale) {
                $words[$locale] = self::text($row['words'][$locale] ?? '');
            }
            $also = self::text($row['also'] ?? '', self::VARIANTS_LENGTH);
            if (implode('', $words).$also === '') {
                continue;
            }
            $result[$id] = ['id' => $id, 'words' => $words, 'also' => $also];
            if ($dictionary === 'types') {
                foreach (self::AGREEING as $locale) {
                    $gender = $row['gender'][$locale] ?? null;
                    $result[$id]['gender'][$locale] = in_array($gender, self::FORMS, true) ? $gender : self::FORMS[0];
                }
                $result[$id]['without_model'] = (bool) ($row['without_model'] ?? false);
                $result[$id]['note'] = self::text($row['note'] ?? '', self::VARIANTS_LENGTH);
                // A category of the shop itself; whose it is gets checked when it is used.
                $category = filter_var($row['category'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                $result[$id]['category'] = $category === false ? null : $category;
            } elseif ($dictionary === 'values') {
                $result[$id]['kind'] = (AiNameWordKind::tryFrom(is_string($row['kind'] ?? null) ? $row['kind'] : '') ?? AiNameWordKind::Translate)->value;
                $field = is_string($row['field'] ?? null) ? $row['field'] : '';
                $result[$id]['field'] = AiNameBlock::isBlock(AiNameBlock::FIELD.$field) ? $field : '';
            } elseif ($dictionary === 'colors') {
                $result[$id]['base'] = is_string($row['base'] ?? null) ? $row['base'] : '';
            }
        }
        if ($dictionary === 'colors') {
            // A filter colour is a row of the same list and has no filter colour of its own.
            $bases = array_filter($result, static fn (array $row): bool => $row['base'] === '' || $row['base'] === $row['id']);
            foreach ($result as $id => $row) {
                $result[$id]['base'] = $row['base'] !== $id && isset($bases[$row['base']]) ? $row['base'] : '';
            }
        }

        return array_values($result);
    }

    private static function moment(mixed $value): string
    {
        return is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}[+-]\d{2}:\d{2}$/', $value) === 1 && strtotime($value) !== false ? $value : '';
    }

    private static function text(mixed $text, int $length = self::WORD_LENGTH): string
    {
        return is_string($text) ? mb_substr(Str::squish($text), 0, $length) : '';
    }
}
