<?php

namespace Tests\Support;

use App\Models\ConnectorAccount;
use App\Models\Product;
use App\Services\Sync\AdobeProductClassificationReadService;
use App\Support\Sync\AdobeProductEffectiveClassification;

final class SpyAdobeProductClassificationReadService
{
    public int $resolveForProductIdsCalls = 0;

    public function __construct(
        private readonly AdobeProductClassificationReadService $inner,
    ) {}

    /**
     * @param  list<int>  $productIds
     * @return array<string, AdobeProductEffectiveClassification>
     */
    public function resolveForProductIds(ConnectorAccount $account, array $productIds): array
    {
        $this->resolveForProductIdsCalls++;

        return $this->inner->resolveForProductIds($account, $productIds);
    }

    public function resolve(ConnectorAccount $account, Product $product): AdobeProductEffectiveClassification
    {
        return $this->inner->resolve($account, $product);
    }
}
