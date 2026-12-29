<?php

namespace App\Services\Ai\BuyerVoice;

use App\Enums\BuyerVoiceMode;
use App\Models\Workspace;
use App\Services\Ai\Process\ProcessSettings;
use App\Services\Ai\Process\ProcessVersions;

/** Settings of the questions of buyers and their answers. An answer always comes from characteristics of the product. */
final readonly class QuestionSettings implements ProcessSettings
{
    public const PROCESS = 'questions';

    /** Groups of the settings screen. */
    public const GROUPS = [
        'collect' => ['from_reviews', 'skip_words'],
        'answer' => ['full_sentence'],
        'decide' => ['mode', 'ask_words'],
    ];

    /**
     * @param  list<string>  $skipWords
     * @param  list<string>  $askWords
     */
    private function __construct(
        public bool $fromReviews,
        public array $skipWords,
        public bool $fullSentence,
        public BuyerVoiceMode $mode,
        public array $askWords,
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
            'from_reviews' => true,
            // Answered by the shop itself and not by a characteristic of a product, whatever the trade.
            'skip_words' => ['ціна', 'доставка', 'гарантія', 'цена', 'гарантия', 'price', 'delivery', 'shipping', 'warranty'],
            'full_sentence' => true,
            'mode' => BuyerVoiceMode::Trial->value,
            'ask_words' => [],
        ];
    }

    /** @param array<string, mixed> $settings */
    public static function from(array $settings): self
    {
        $settings = self::normalize($settings);

        return new self(
            fromReviews: $settings['from_reviews'],
            skipWords: $settings['skip_words'],
            fullSentence: $settings['full_sentence'],
            mode: BuyerVoiceMode::from($settings['mode']),
            askWords: $settings['ask_words'],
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
                $key === 'mode' => BuyerVoiceMode::tryFrom((string) $value)->value ?? $default,
                default => ReviewSettings::words((array) $value),
            };
        }

        return $result;
    }
}
