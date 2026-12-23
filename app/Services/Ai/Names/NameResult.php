<?php

namespace App\Services\Ai\Names;

use App\Enums\AiNameProblem;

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

    public function isReady(): bool
    {
        return $this->problems === [];
    }
}
