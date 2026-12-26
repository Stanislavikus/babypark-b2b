<?php

namespace App\Services\Ai\Keywords;

use App\Enums\AiSearchIntent;
use App\Services\Ai\Process\ProcessSettings;

/**
 * Settings of the keywords process: the built-in standard and who may change what. The standard names no client,
 * brand or product category; those live in the versions of a workspace.
 */
final readonly class KeywordSettings implements ProcessSettings
{
    public const PROCESS = 'keywords';

    /** Country code => location code of the search data service. */
    public const COUNTRIES = ['UA' => 2804, 'PL' => 2616, 'DE' => 2276, 'CZ' => 2203, 'RO' => 2642, 'GB' => 2826, 'US' => 2840];

    public const LANGUAGES = ['uk', 'ru', 'en', 'pl', 'de', 'cs', 'ro'];

    /** Groups of the settings screen. */
    public const GROUPS = [
        'collect' => ['country', 'languages', 'competitor_phrases'],
        'clean' => ['remove_foreign_brands', 'foreign_brands', 'stop_words', 'always_keep'],
        'select' => ['min_demand', 'intents', 'use_category_phrases', 'merge_similar', 'demand_max_age_days'],
        'words' => ['question_words', 'compare_words', 'buy_words'],
    ];

    /** Changed only in the platform standard. */
    public const PLATFORM_ONLY = ['competitor_phrases', 'merge_similar', 'demand_max_age_days'];

    /**
     * @param  list<string>  $languages
     * @param  list<string>  $foreignBrands
     * @param  list<string>  $stopWords
     * @param  list<string>  $alwaysKeep
     * @param  list<AiSearchIntent>  $intents
     * @param  list<string>  $questionWords
     * @param  list<string>  $compareWords
     * @param  list<string>  $buyWords
     */
    private function __construct(
        public string $country,
        public array $languages,
        public bool $competitorPhrases,
        public bool $removeForeignBrands,
        public array $foreignBrands,
        public array $stopWords,
        public array $alwaysKeep,
        public int $minDemand,
        public array $intents,
        public bool $useCategoryPhrases,
        public bool $mergeSimilar,
        public int $demandMaxAgeDays,
        public array $questionWords,
        public array $compareWords,
        public array $buyWords,
    ) {}

    public static function process(): string
    {
        return self::PROCESS;
    }

    public static function platformOnly(): array
    {
        return self::PLATFORM_ONLY;
    }

    /** @return array<string, mixed> */
    public static function defaults(): array
    {
        return [
            'country' => 'UA',
            'languages' => ['uk', 'ru'],
            'competitor_phrases' => true,
            'remove_foreign_brands' => true,
            'foreign_brands' => [],
            'stop_words' => [
                'ремонт', 'запчастини', 'запчасти', 'оренда', 'аренда', 'прокат', 'бу', 'б/у', 'вживаний', 'своїми руками',
                'своими руками', 'скачати', 'скачать', 'olx', 'repair', 'spare parts', 'rental', 'used',
            ],
            'always_keep' => [],
            'min_demand' => 10,
            'intents' => [AiSearchIntent::Buy->value, AiSearchIntent::Compare->value],
            'use_category_phrases' => false,
            'merge_similar' => true,
            'demand_max_age_days' => 30,
            'question_words' => [
                'як', 'що', 'чому', 'навіщо', 'який', 'яка', 'яке', 'які', 'скільки', 'коли', 'де', 'чи можна',
                'как', 'что', 'почему', 'зачем', 'какой', 'какая', 'какие', 'сколько', 'когда', 'где', 'можно ли',
                'how', 'what', 'why', 'which', 'when', 'where',
            ],
            'compare_words' => [
                'чи', 'або', 'проти', 'порівняння', 'порівняти', 'відмінності', 'рейтинг', 'відгуки',
                'или', 'против', 'сравнение', 'сравнить', 'отличия', 'отзывы', 'vs', 'versus', 'review', 'reviews',
            ],
            'buy_words' => [
                'купити', 'ціна', 'замовити', 'вартість', 'знижка', 'акція', 'інтернет-магазин',
                'купить', 'цена', 'заказать', 'стоимость', 'скидка', 'акция', 'интернет-магазин', 'buy', 'price', 'order', 'sale',
            ],
        ];
    }

    /** @param array<string, mixed> $settings */
    public static function from(array $settings): self
    {
        $settings = [...self::defaults(), ...array_intersect_key($settings, self::defaults())];

        return new self(
            country: $settings['country'],
            languages: $settings['languages'],
            competitorPhrases: $settings['competitor_phrases'],
            removeForeignBrands: $settings['remove_foreign_brands'],
            foreignBrands: $settings['foreign_brands'],
            stopWords: $settings['stop_words'],
            alwaysKeep: $settings['always_keep'],
            minDemand: $settings['min_demand'],
            intents: array_map(AiSearchIntent::from(...), $settings['intents']),
            useCategoryPhrases: $settings['use_category_phrases'],
            mergeSimilar: $settings['merge_similar'],
            demandMaxAgeDays: $settings['demand_max_age_days'],
            questionWords: $settings['question_words'],
            compareWords: $settings['compare_words'],
            buyWords: $settings['buy_words'],
        );
    }

    public static function normalize(array $input): array
    {
        $result = [];

        foreach (self::defaults() as $key => $default) {
            $value = $input[$key] ?? $default;
            $result[$key] = match (true) {
                is_bool($default) => (bool) $value,
                is_int($default) => max(0, (int) $value),
                $key === 'country' => array_key_exists((string) $value, self::COUNTRIES) ? (string) $value : $default,
                $key === 'languages' => array_values(array_intersect(self::LANGUAGES, (array) $value)) ?: $default,
                $key === 'intents' => array_values(array_intersect(
                    array_column(AiSearchIntent::cases(), 'value'),
                    array_diff((array) $value, [AiSearchIntent::Product->value]),
                )),
                default => self::words((array) $value),
            };
        }
        $result['demand_max_age_days'] = max(1, $result['demand_max_age_days']);

        return $result;
    }

    public function locationCode(): int
    {
        return self::COUNTRIES[$this->country];
    }

    /**
     * @param  array<mixed>  $words
     * @return list<string>
     */
    private static function words(array $words): array
    {
        $words = array_map(static fn (mixed $word): string => mb_substr(Phrase::normalize((string) $word), 0, 80), $words);

        return array_values(array_unique(array_filter($words, static fn (string $word): bool => $word !== '')));
    }
}
