<?php

namespace App\Support\Sync\ProductChannel;

use App\Enums\ProductChannelProblemKind;

/** One problem and all products of the channel that have it. */
final readonly class ProductChannelProblemGroup
{
    /**
     * @param  list<int>  $productIds
     */
    public function __construct(
        public string $key,
        public ProductChannelProblemKind $kind,
        public string $title,
        public bool $isBlocking,
        public array $productIds,
        public int $proposalCount = 0,
        public ?string $actionLabel = null,
        public ?string $actionUrl = null,
    ) {}

    /** @return array{key: string, kind: string, title: string, blocking: bool, count: int, proposals: int, action_label: ?string, action_url: ?string} */
    public function toSummary(): array
    {
        return [
            'key' => $this->key,
            'kind' => $this->kind->value,
            'title' => $this->title,
            'blocking' => $this->isBlocking,
            'count' => count($this->productIds),
            'proposals' => $this->proposalCount,
            'action_label' => $this->actionLabel,
            'action_url' => $this->actionUrl,
        ];
    }
}
