<?php

namespace App\Services\Ai\Names;

use App\Enums\AiNameBlock;
use App\Services\Ai\Process\ProcessSettings;
use Illuminate\Support\Str;

/**
 * Settings of the product name process. The built-in standard holds the order of blocks and common colours; product
 * types belong to a workspace, because the platform names no product category.
 */
final readonly class NameSettings implements ProcessSettings
{
    public const PROCESS = 'name';

    /** Grammatical gender of a type word; colour forms follow this order. */
    public const FORMS = ['m', 'f', 'n', 'p'];

    /** Languages where a colour agrees with the type word. */
    public const AGREEING = ['uk', 'ru'];

    public const MAX_WORDS = 300;

    private const WORD_LENGTH = 120;

    private const VARIANTS_LENGTH = 500;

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
            'de' => ['brand', 'type', 'model', 'color', 'tail'],
            'en' => ['brand', 'model', 'type', 'color', 'tail'],
        ];

        return [
            'blocks' => array_map(static fn (string $locale): array => $orders[$locale] ?? $order, self::byLanguage()),
            'type_blocks' => [],
            'max_length' => 150,
            'required' => ['type', 'brand', 'model'],
            'keep_manual' => true,
            'trust_color_field' => false,
            'types' => [],
            'colors' => array_map(static fn (array $color): array => [
                'id' => $color[0],
                'words' => array_map(
                    static fn (string $locale): string => ['uk' => $color[1], 'ru' => $color[2], 'en' => $color[3], 'de' => $color[4]][$locale] ?? '',
                    self::byLanguage(),
                ),
                'also' => '',
                'base' => $color[5] ?? '',
            ], self::COLORS),
        ];
    }

    public static function normalize(array $input): array
    {
        $defaults = self::defaults();
        $input = [...$defaults, ...array_intersect_key($input, $defaults)];
        $types = self::dictionary($input['types'], true);
        $known = array_flip(array_column($types, 'id'));

        return [
            'blocks' => self::orders($input['blocks'], $defaults['blocks']),
            'type_blocks' => array_map(
                static fn (mixed $orders): array => self::orders($orders, $defaults['blocks']),
                array_intersect_key((array) $input['type_blocks'], $known),
            ),
            'max_length' => min(255, max(30, (int) $input['max_length'])),
            'required' => self::blocks($input['required']),
            'keep_manual' => (bool) $input['keep_manual'],
            'trust_color_field' => (bool) $input['trust_color_field'],
            'types' => $types,
            'colors' => self::dictionary($input['colors'], false),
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

    /**
     * The found word is kept as a spelling too, so the shown name can be changed without losing recognition.
     *
     * @return array{id: string, words: array<string, string>, also: string, gender: array<string, string>, without_model: bool, note: string, base: string}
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
        $blocks = array_filter((array) $blocks, static fn (mixed $block): bool => is_string($block) && AiNameBlock::tryFrom($block) !== null);

        return array_values(array_unique($blocks));
    }

    /** @return list<array<string, mixed>> */
    private static function dictionary(mixed $rows, bool $isTypes): array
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
            if ($isTypes) {
                foreach (self::AGREEING as $locale) {
                    $gender = $row['gender'][$locale] ?? null;
                    $result[$id]['gender'][$locale] = in_array($gender, self::FORMS, true) ? $gender : self::FORMS[0];
                }
                $result[$id]['without_model'] = (bool) ($row['without_model'] ?? false);
                $result[$id]['note'] = self::text($row['note'] ?? '', self::VARIANTS_LENGTH);
            } else {
                $result[$id]['base'] = is_string($row['base'] ?? null) ? $row['base'] : '';
            }
        }
        if (! $isTypes) {
            // A filter colour is a row of the same list and has no filter colour of its own.
            $bases = array_filter($result, static fn (array $row): bool => $row['base'] === '' || $row['base'] === $row['id']);
            foreach ($result as $id => $row) {
                $result[$id]['base'] = $row['base'] !== $id && isset($bases[$row['base']]) ? $row['base'] : '';
            }
        }

        return array_values($result);
    }

    private static function text(mixed $text, int $length = self::WORD_LENGTH): string
    {
        return is_string($text) ? mb_substr(Str::squish($text), 0, $length) : '';
    }
}
