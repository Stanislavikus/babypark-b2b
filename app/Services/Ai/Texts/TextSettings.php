<?php

namespace App\Services\Ai\Texts;

use App\Enums\ContentRule;
use App\Services\Ai\Process\ProcessSettings;

/**
 * Which texts are written, in which languages, and where it differs (ADR-049, ADR-053, ADR-054, ADR-059): named sets for
 * brands, categories and channels hold differences only. The exception of one product is in ProductContentSetting.
 */
final class TextSettings implements ProcessSettings
{
    public const string ON = 'on';

    public const string OFF = 'off';

    /** Kept only on the screen: a rule that is not listed is inherited. */
    public const string INHERIT = 'inherit';

    public const int MAX_WISHES = 500;

    /** What a set can be given to; one brand, category or channel belongs to one set. */
    public const array TARGETS = ['brands', 'categories', 'channels'];

    public static function process(): string
    {
        return 'texts';
    }

    public static function defaults(): array
    {
        return [
            'rules' => ContentRule::switchableValues(),
            // None means every language of the shop, so a language added later is not forgotten.
            'languages' => [],
            'sets' => [
                ['id' => 'economy', 'name' => '', 'rules' => ['description' => self::OFF], 'brands' => [], 'categories' => [], 'channels' => []],
                ['id' => 'full', 'name' => '', 'rules' => array_fill_keys(ContentRule::switchableValues(), self::ON), 'brands' => [], 'categories' => [], 'channels' => []],
            ],
            'channels' => [],
        ];
    }

    public static function platformOnly(): array
    {
        return [];
    }

    public static function normalize(array $input): array
    {
        $strings = static fn (mixed $values): array => array_values(array_unique(array_map(strval(...), array_filter((array) $values, is_scalar(...)))));
        $sets = $channels = [];
        $taken = array_fill_keys(self::TARGETS, []);

        foreach (array_values((array) ($input['sets'] ?? [])) as $number => $set) {
            $clean = [
                'id' => trim((string) ($set['id'] ?? '')) ?: 'set-'.substr(sha1($number.json_encode($set)), 0, 8),
                'name' => mb_substr(trim((string) ($set['name'] ?? '')), 0, 80),
                'rules' => self::rules((array) ($set['rules'] ?? [])),
            ];
            foreach (self::TARGETS as $target) {
                $clean[$target] = array_values(array_diff($strings($set[$target] ?? []), $taken[$target]));
                $taken[$target] = [...$taken[$target], ...$clean[$target]];
            }
            $sets[] = $clean;
        }

        foreach ((array) ($input['channels'] ?? []) as $channel) {
            $id = (string) ($channel['id'] ?? '');
            $wishes = mb_substr(trim((string) ($channel['wishes'] ?? '')), 0, self::MAX_WISHES);
            $ownTexts = (bool) ($channel['own_texts'] ?? false);
            if ($id !== '' && ($ownTexts || $wishes !== '')) {
                $channels[$id] = ['id' => $id, 'own_texts' => $ownTexts, 'wishes' => $wishes];
            }
        }
        ksort($channels);

        return [
            'rules' => array_values(array_intersect(ContentRule::switchableValues(), $strings($input['rules'] ?? []))),
            'languages' => array_values(array_intersect((array) config('content_locales.locales', []), $strings($input['languages'] ?? []))),
            'sets' => $sets,
            'channels' => array_values($channels),
        ];
    }

    /**
     * Differences only, in the order of the rules.
     *
     * @param  array<string, mixed>  $rules
     * @return array<string, 'on'|'off'>
     */
    public static function rules(array $rules): array
    {
        $clean = [];
        foreach (ContentRule::switchableValues() as $rule) {
            if (in_array($rules[$rule] ?? null, [self::ON, self::OFF], true)) {
                $clean[$rule] = $rules[$rule];
            }
        }

        return $clean;
    }

    /** @param array{id: string, name: string} $set */
    public static function setName(array $set): string
    {
        return match (true) {
            $set['name'] !== '' => $set['name'],
            in_array($set['id'], ['economy', 'full'], true) => __('ai.texts.sets.'.$set['id']),
            default => __('ai.texts.sets.unnamed'),
        };
    }
}
