<?php

namespace App\Services\RemoteCatalog\Import;

use App\Enums\ProductLifecycleStatus;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Workspace;
use App\Support\RemoteCatalog\Import\RemoteCatalogImportSkuMatch;

final class RemoteCatalogImportSkuIndex
{
    /** @var array<string, list<RemoteCatalogImportSkuMatch>> */
    private array $matchesByLookupKey = [];

    /**
     * @param  list<string>  $skus
     */
    public static function build(Workspace $workspace, array $skus): self
    {
        $trimmed = [];
        foreach ($skus as $sku) {
            $normalized = trim($sku);
            if ($normalized === '') {
                continue;
            }
            $trimmed[$normalized] = true;
        }

        if ($trimmed === []) {
            return new self([]);
        }

        $lookupKeys = array_map(static fn (string $sku): string => mb_strtolower($sku), array_keys($trimmed));

        $index = [];

        $variants = ProductVariant::withoutWorkspaceScope()
            ->where('workspace_id', $workspace->id)
            ->whereNotNull('sku')
            ->whereIn('sku', array_keys($trimmed))
            ->with(['product' => static fn ($query) => $query->withoutGlobalScopes()])
            ->get(['id', 'product_id', 'sku', 'is_active']);

        foreach ($variants as $variant) {
            $sku = trim((string) $variant->sku);
            if ($sku === '' || ! isset($trimmed[$sku])) {
                continue;
            }

            $product = $variant->product;
            if ($product === null || (string) $product->workspace_id !== (string) $workspace->id) {
                continue;
            }

            $lifecycle = self::resolveLifecycleStatus($product->lifecycle_status);

            $match = new RemoteCatalogImportSkuMatch(
                productId: (string) $product->id,
                variantId: (string) $variant->id,
                productActive: (bool) $product->is_active,
                variantActive: (bool) $variant->is_active,
                lifecycleStatus: $lifecycle,
                matchedSku: $sku,
            );

            $index[mb_strtolower($sku)][] = $match;
        }

        $products = Product::withoutWorkspaceScope()
            ->where('workspace_id', $workspace->id)
            ->whereNotNull('sku')
            ->whereIn('sku', array_keys($trimmed))
            ->get(['id', 'sku', 'is_active', 'lifecycle_status']);

        foreach ($products as $product) {
            $sku = trim((string) $product->sku);
            if ($sku === '' || ! isset($trimmed[$sku])) {
                continue;
            }

            $lifecycle = self::resolveLifecycleStatus($product->lifecycle_status);

            $match = new RemoteCatalogImportSkuMatch(
                productId: (string) $product->id,
                variantId: null,
                productActive: (bool) $product->is_active,
                variantActive: false,
                lifecycleStatus: $lifecycle,
                matchedSku: $sku,
            );

            $index[mb_strtolower($sku)][] = $match;
        }

        return new self($index);
    }

    /**
     * @param  array<string, list<RemoteCatalogImportSkuMatch>>  $matchesByLookupKey
     */
    private function __construct(array $matchesByLookupKey)
    {
        $this->matchesByLookupKey = $matchesByLookupKey;
    }

    /**
     * @return list<RemoteCatalogImportSkuMatch>
     */
    public function exactMatches(string $sku): array
    {
        $trimmed = trim($sku);
        if ($trimmed === '') {
            return [];
        }

        $matches = $this->matchesByLookupKey[mb_strtolower($trimmed)] ?? [];

        return array_values(array_filter(
            $matches,
            static fn (RemoteCatalogImportSkuMatch $match): bool => $match->matchedSku === $trimmed,
        ));
    }

    private static function resolveLifecycleStatus(mixed $status): ProductLifecycleStatus
    {
        if ($status instanceof ProductLifecycleStatus) {
            return $status;
        }

        if (is_string($status) && $status !== '') {
            return ProductLifecycleStatus::tryFrom($status) ?? ProductLifecycleStatus::Draft;
        }

        return ProductLifecycleStatus::Draft;
    }
}
