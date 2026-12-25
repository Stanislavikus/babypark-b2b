<?php

namespace App\Support\Sync\ProductChannel;

use App\Enums\ProductChannelIntakeMode;

/** The owner's answer to "do new products enter this channel by themselves?". */
final readonly class ProductChannelIntakeRule
{
    /**
     * @param  list<int>  $categoryIds  subcategories are included; empty = any category
     * @param  list<string>  $brandIds  empty = any brand
     * @param  bool  $checkPending  products were added while a check could not start
     */
    public function __construct(
        public ProductChannelIntakeMode $mode = ProductChannelIntakeMode::Manual,
        public array $categoryIds = [],
        public array $brandIds = [],
        public int $afterProductId = 0,
        public ?int $setByUserId = null,
        public bool $checkPending = false,
    ) {}

    /** @param  ?array<string, mixed>  $payload */
    public static function fromPayload(?array $payload): self
    {
        $ids = static fn (mixed $value): array => is_array($value) ? array_values($value) : [];

        return new self(
            mode: ProductChannelIntakeMode::tryFrom((string) ($payload['mode'] ?? '')) ?? ProductChannelIntakeMode::Manual,
            categoryIds: array_map('intval', $ids($payload['category_ids'] ?? null)),
            brandIds: array_map('strval', $ids($payload['brand_ids'] ?? null)),
            afterProductId: (int) ($payload['after_product_id'] ?? 0),
            setByUserId: isset($payload['set_by_user_id']) ? (int) $payload['set_by_user_id'] : null,
            checkPending: (bool) ($payload['check_pending'] ?? false),
        );
    }

    /** @return ?array<string, mixed> */
    public function payload(): ?array
    {
        return $this->mode === ProductChannelIntakeMode::Manual ? null : [
            'mode' => $this->mode->value,
            'category_ids' => $this->categoryIds,
            'brand_ids' => $this->brandIds,
            'after_product_id' => $this->afterProductId,
            'set_by_user_id' => $this->setByUserId,
            'check_pending' => $this->checkPending,
        ];
    }

    public function isAutomatic(): bool
    {
        return $this->mode !== ProductChannelIntakeMode::Manual;
    }
}
