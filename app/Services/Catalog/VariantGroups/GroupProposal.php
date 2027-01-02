<?php

namespace App\Services\Catalog\VariantGroups;

use App\Enums\VariantGroupProblem;

/** Products proposed as variants of one product. It holds only variants that exist: no combination is made up. */
final readonly class GroupProposal
{
    /**
     * @param  string  $fingerprint  changes with the products, their compared values and the rule, not with a price or a stock
     * @param  list<GroupItem>  $items
     * @param  array<string, GroupValue>  $common  characteristics all products share
     * @param  list<string>  $axes  characteristics the buyer chooses by
     * @param  list<array{problem: VariantGroupProblem, code: string, detail: string}>  $problems
     * @param  bool  $fromSource  the group is given by the source and not found by the rule
     * @param  string|null  $beginning  the names only begin alike: a question for a person, never an answer
     */
    public function __construct(
        public string $fingerprint,
        public array $items,
        public array $common,
        public array $axes,
        public array $problems,
        public bool $fromSource = false,
        public ?string $beginning = null,
    ) {}

    /** The common product that already exists, when the rest can be added to it. */
    public function existing(): ?GroupItem
    {
        return array_find($this->items, static fn (GroupItem $item): bool => $item->isGroup());
    }

    /** @return list<int> */
    public function productIds(): array
    {
        return array_column($this->items, 'id');
    }

    public function needsDecision(): bool
    {
        return array_any($this->problems, static fn (array $item): bool => $item['problem']->needsDecision());
    }

    public function state(): string
    {
        return match (true) {
            $this->needsDecision() => 'decide',
            $this->problems !== [] => 'check',
            default => 'ready',
        };
    }
}
