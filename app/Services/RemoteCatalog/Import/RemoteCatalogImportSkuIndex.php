<?php

namespace App\Services\RemoteCatalog\Import;

use App\Enums\ProductLifecycleStatus;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Workspace;
use App\Support\RemoteCatalog\Import\RemoteCatalogImportSkuMatch;
use Illuminate\Support\Facades\DB;

final class RemoteCatalogImportSkuIndex
{
    public const WHERE_IN_CHUNK = 500;

    /** @var array<string, list<RemoteCatalogImportSkuMatch>> */
    private array $matchesByLookupKey = [];

    /**
     * @param  list<string>  $skus
     */
    public static function build(Workspace $workspace, array $skus, ?int $whereInChunk = null): self
    {
        $lookupKeys = [];
        $trimmedSkus = [];
        foreach ($skus as $sku) {
            $trimmed = trim($sku);
            $normalized = mb_strtolower($trimmed);
            if ($normalized === '') {
                continue;
            }
            $lookupKeys[$normalized] = true;
            $trimmedSkus[$trimmed] = true;
        }

        if ($lookupKeys === []) {
            return new self([]);
        }

        $chunkSize = max(1, $whereInChunk ?? self::WHERE_IN_CHUNK);
        $skuList = array_map('strval', array_keys($trimmedSkus));
        $index = [];

        foreach (array_chunk($skuList, $chunkSize) as $chunk) {
            $variants = ProductVariant::withoutWorkspaceScope()
                ->where('workspace_id', $workspace->id)
                ->whereNotNull('sku')
                ->tap(static fn ($query) => self::constrainSkuChunk($query, $chunk))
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
                ->tap(static fn ($query) => self::constrainSkuChunk($query, $chunk))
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

    /**
     * @param  list<string>  $chunk
     */
    private static function constrainSkuChunk($query, array $chunk): void
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            $normalized = array_values(array_unique(array_map(
                static fn (string $sku): string => mb_strtolower(trim($sku)),
                $chunk,
            )));
            $query->whereIn(DB::raw('LOWER(TRIM(sku))'), $normalized);

            return;
        }

        $query->whereIn('sku', $chunk);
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
