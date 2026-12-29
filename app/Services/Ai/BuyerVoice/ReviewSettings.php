<?php

namespace App\Services\Ai\BuyerVoice;

use App\Enums\BuyerVoiceMode;
use App\Models\Workspace;
use App\Services\Ai\Keywords\Phrase;
use App\Services\Ai\Process\ProcessSettings;
use App\Services\Ai\Process\ProcessVersions;

/**
 * Settings of the summary of reviews. A shop may ask for more proof than the platform, never for less.
 */
final readonly class ReviewSettings implements ProcessSettings
{
    public const PROCESS = 'reviews';

    /** Groups of the settings screen. */
    public const GROUPS = [
        'collect' => ['outside'],
        'select' => ['min_reviews', 'min_shops', 'min_repeats', 'skip_words', 'ask_words'],
        'show' => ['blocks', 'show_counts'],
        'decide' => ['mode'],
    ];

    public const BLOCK_SHORT = 'short';

    public const BLOCK_LIST = 'list';

    /** Fewer reviews, or all of them from one shop, say nothing about a model, and one voice is not an opinion of buyers. */
    public const LEAST = ['min_reviews' => 10, 'min_shops' => 2, 'min_repeats' => 3];

    /**
     * @param  list<string>  $skipWords
     * @param  list<string>  $askWords
     * @param  list<string>  $blocks
     */
    private function __construct(
        public bool $outside,
        public int $minReviews,
        public int $minShops,
        public int $minRepeats,
        public array $skipWords,
        public array $askWords,
        public array $blocks,
        public bool $showCounts,
        public BuyerVoiceMode $mode,
    ) {}

    public static function process(): string
    {
        return self::PROCESS;
    }

    public static function platformOnly(): array
    {
        return [];
    }

    /** @return array<string, mixed> */
    public static function defaults(): array
    {
        return [
            'outside' => true,
            ...self::LEAST,
            'skip_words' => [],
            'ask_words' => [],
            'blocks' => [self::BLOCK_SHORT, self::BLOCK_LIST],
            'show_counts' => true,
            'mode' => BuyerVoiceMode::Trial->value,
        ];
    }

    /** @param array<string, mixed> $settings */
    public static function from(array $settings): self
    {
        $settings = self::normalize($settings);

        return new self(
            outside: $settings['outside'],
            minReviews: $settings['min_reviews'],
            minShops: $settings['min_shops'],
            minRepeats: $settings['min_repeats'],
            skipWords: $settings['skip_words'],
            askWords: $settings['ask_words'],
            blocks: $settings['blocks'],
            showCounts: $settings['show_counts'],
            mode: BuyerVoiceMode::from($settings['mode']),
        );
    }

    public static function inForce(Workspace $workspace): self
    {
        return self::from(ProcessVersions::of(self::class)->settings($workspace));
    }

    public static function normalize(array $input): array
    {
        $result = [];
        foreach (self::defaults() as $key => $default) {
            $value = $input[$key] ?? $default;
            $result[$key] = match (true) {
                is_bool($default) => (bool) $value,
                is_int($default) => min(1_000, max(self::LEAST[$key], (int) $value)),
                $key === 'blocks' => array_values(array_unique(array_intersect((array) $value, $default))) ?: $default,
                $key === 'mode' => BuyerVoiceMode::tryFrom((string) $value)->value ?? $default,
                default => self::words((array) $value),
            };
        }

        return $result;
    }

    /**
     * @param  array<mixed>  $words
     * @return list<string>
     */
    public static function words(array $words): array
    {
        $words = array_map(static fn (mixed $word): string => mb_substr(Phrase::normalize((string) $word), 0, 80), $words);

        return array_values(array_unique(array_filter($words, static fn (string $word): bool => $word !== '')));
    }

    /**
     * The first of the words that stands in one of the texts, in any form.
     *
     * @param  list<string>  $words
     * @param  array<string>  $texts
     */
    public static function wordIn(array $words, array $texts): ?string
    {
        foreach ($texts as $text) {
            $phrase = Phrase::of($text);
            foreach ($words as $word) {
                if ($phrase->containsForm($word)) {
                    return $word;
                }
            }
        }

        return null;
    }
}
