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
     * @param  list<array{problem: AiNameProblem, detail: string}>  $problems
     */
    public function __construct(
        public NameProduct $product,
        public NameFacts $facts,
        public array $names,
        public array $problems,
    ) {}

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

    public function isReady(): bool
    {
        return $this->problems === [];
    }
}
