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
        $lookupKeys = [];
        foreach ($skus as $sku) {
            $normalized = mb_strtolower(trim($sku));
            if ($normalized === '') {
                continue;
            }
            $lookupKeys[$normalized] = true;
        }

        if ($lookupKeys === []) {
            return new self([]);
        }

        $keys = array_keys($lookupKeys);
        $index = [];

        $variants = ProductVariant::withoutWorkspaceScope()
            ->where('workspace_id', $workspace->id)
            ->whereNotNull('sku')
            ->where(function ($query) use ($keys): void {
                foreach ($keys as $key) {
                    $query->orWhereRaw('LOWER(TRIM(sku)) = ?', [$key]);
                }
            })
            ->with(['product' => static fn ($query) => $query->withoutGlobalScopes()])
            ->get(['id', 'product_id', 'sku', 'is_active']);

        foreach ($variants as $variant) {
            $sku = trim((string) $variant->sku);
            $lookup = mb_strtolower($sku);
            if ($sku === '' || ! isset($lookupKeys[$lookup])) {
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

            $index[$lookup][] = $match;
        }

        $products = Product::withoutWorkspaceScope()
            ->where('workspace_id', $workspace->id)
            ->whereNotNull('sku')
            ->where(function ($query) use ($keys): void {
                foreach ($keys as $key) {
                    $query->orWhereRaw('LOWER(TRIM(sku)) = ?', [$key]);
                }
            })
            ->get(['id', 'sku', 'is_active', 'lifecycle_status']);

        foreach ($products as $product) {
            $sku = trim((string) $product->sku);
            $lookup = mb_strtolower($sku);
            if ($sku === '' || ! isset($lookupKeys[$lookup])) {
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

            $index[$lookup][] = $match;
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

        return $this->matchesByLookupKey[mb_strtolower($trimmed)] ?? [];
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
