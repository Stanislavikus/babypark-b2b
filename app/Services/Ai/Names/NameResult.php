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

    /** @param list<string> $locales languages the remark is about, empty for all */
    public function with(AiNameProblem $problem, string $detail, array $locales = []): self
    {
        return new self($this->product, $this->facts, $this->names, [...$this->problems, ['problem' => $problem, 'detail' => $detail, ...($locales === [] ? [] : ['locales' => $locales])]], $this->variants);
    }

    /**
     * Marks different products that would get the same name. It is a warning: two products may rightly share a name.
     *
     * @param  list<self>  $results
     * @param  list<self>  $neighbours  other products of the shop: a product gets the same answer alone and in a list
     * @return list<self>
     */
    public static function markSameNames(array $results, array $neighbours = []): array
    {
        $keys = [];
        foreach ([...$results, ...$neighbours] as $result) {
            foreach (array_filter($result->names) as $locale => $name) {
                $keys[$locale][mb_strtolower($name)][$result->product->key] = true;
            }
        }

        return array_map(static function (self $result) use ($keys): self {
            $same = $locales = [];
            foreach (array_filter($result->names) as $locale => $name) {
                $others = array_diff_key($keys[$locale][mb_strtolower($name)], [$result->product->key => true]);
                if ($others !== []) {
                    $locales[] = $locale;
                    $same += $others;
                }
            }

            return $same === [] ? $result : $result->with(AiNameProblem::SameName, (string) count($same), $locales);
        }, $results);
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
