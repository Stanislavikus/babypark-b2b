<?php

namespace App\Support\RemoteCatalog\Import;

use App\Enums\ProductLifecycleStatus;

final readonly class RemoteCatalogImportSkuMatch
{
    public function __construct(
        public string $productId,
        public ?string $variantId,
        public bool $productActive,
        public bool $variantActive,
        public ProductLifecycleStatus $lifecycleStatus,
        public string $matchedSku,
    ) {}

    public function isActivePlatformMatch(): bool
    {
        return $this->productActive
            && $this->variantActive
            && $this->variantId !== null;
    }
}
