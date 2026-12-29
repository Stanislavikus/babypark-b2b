<?php

namespace App\Services\Ai\Texts;

use App\Enums\ContentRule;

/** What a person has chosen before the start, for one product or for many. */
final readonly class TextLaunch
{
    /**
     * @param  list<string>  $rules  values of ContentRule
     * @param  list<string>  $languages  empty = all languages of the shop
     * @param  bool  $byRules  writes for a product only what its settings switch on
     */
    public function __construct(
        public array $rules,
        public array $languages = [],
        public ?string $channelId = null,
        public bool $withFilled = false,
        public bool $byRules = true,
    ) {}

    /** @param array<string, mixed> $data form or stored data */
    public static function from(array $data): self
    {
        $ready = array_column(array_filter(ContentRule::cases(), static fn (ContentRule $rule): bool => $rule->isReady() && $rule->isLaunched()), 'value');

        return new self(
            rules: array_values(array_intersect($ready, (array) ($data['rules'] ?? []))),
            languages: array_values(array_map(strval(...), (array) ($data['languages'] ?? []))),
            channelId: filled($data['channel'] ?? null) ? (string) $data['channel'] : null,
            withFilled: (bool) ($data['with_filled'] ?? false),
            byRules: (bool) ($data['by_rules'] ?? true),
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return ['rules' => $this->rules, 'languages' => $this->languages, 'channel' => $this->channelId, 'with_filled' => $this->withFilled, 'by_rules' => $this->byRules];
    }

    public function has(ContentRule $rule): bool
    {
        return in_array($rule->value, $this->rules, true);
    }
}
