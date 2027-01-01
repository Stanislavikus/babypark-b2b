<?php

namespace App\Services\Ai\Names;

use App\Enums\AiNameAction;
use App\Enums\AiNameProblem;
use App\Enums\LocalizedValueOrigin;
use App\Enums\TranslationState;

final readonly class NameResult
{
    /**
     * @param  array<string, string|null>  $names  language => composed name, null where it cannot be composed
     * @param  list<array{problem: AiNameProblem, detail: string, locales?: list<string>}>  $problems  locales when it is about some languages only
     * @param  list<self>  $variants
     */
    public function __construct(
        public NameProduct $product,
        public NameFacts $facts,
        public array $names,
        public array $problems,
        public array $variants = [],
    ) {}

    public function with(AiNameProblem $problem, string $detail): self
    {
        return new self($this->product, $this->facts, $this->names, [...$this->problems, ['problem' => $problem, 'detail' => $detail]], $this->variants);
    }

    /**
     * Marks different products that would get the same name. It is a warning: two products may rightly share a name.
     *
     * @param  list<self>  $results
     * @return list<self>
     */
    public static function markSameNames(array $results): array
    {
        $keys = [];
        foreach ($results as $index => $result) {
            foreach (array_filter($result->names) as $locale => $name) {
                $keys[$locale.mb_strtolower($name)][] = $index;
            }
        }
        $others = [];
        foreach ($keys as $indexes) {
            foreach (count($indexes) > 1 ? $indexes : [] as $index) {
                $others[$index] = ($others[$index] ?? []) + array_fill_keys(array_diff($indexes, [$index]), true);
            }
        }
        foreach ($others as $index => $same) {
            $results[$index] = $results[$index]->with(AiNameProblem::SameName, (string) count($same));
        }

        return $results;
    }

    public function lacksData(): bool
    {
        return array_any($this->problems, static fn (array $item): bool => $item['problem']->isMissingData());
    }

    public function action(string $locale, bool $keepManual): AiNameAction
    {
        $value = $this->product->values[$locale] ?? null;
        $isEmpty = $value === null || $value->state === TranslationState::Missing;

        return match (true) {
            $keepManual && ! $isEmpty && $value->origin === LocalizedValueOrigin::Manual => AiNameAction::Keep,
            $this->names[$locale] === null => AiNameAction::Blocked,
            $isEmpty => AiNameAction::Create,
            $value->text === $this->names[$locale] => AiNameAction::Same,
            $value->state === TranslationState::Outdated, $value->origin === LocalizedValueOrigin::AiAccepted => AiNameAction::Update,
            default => AiNameAction::Replace,
        };
    }

    /** Nothing speaks against the name in this language, so it can be used without a person. */
    public function isCertainIn(string $locale): bool
    {
        return array_all($this->problems, static fn (array $item): bool => $item['problem']->isHarmless()
            || (isset($item['locales']) && ! in_array($locale, $item['locales'], true)));
    }

    public function isReady(): bool
    {
        return $this->problems === [];
    }
}
