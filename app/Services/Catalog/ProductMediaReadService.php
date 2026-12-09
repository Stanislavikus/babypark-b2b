<?php

namespace App\Services\Catalog;

use App\Models\MediaAsset;
use App\Models\Product;
use App\Models\ProductMedia;
use App\Services\Media\MediaAssetSourceResolver;
use Illuminate\Support\Collection;

final class ProductMediaReadService
{
    public function __construct(
        private readonly MediaAssetSourceResolver $sourceResolver,
    ) {}

    /**
     * @return Collection<int, ProductMedia>
     */
    public function productMedia(Product $product): Collection
    {
        return ProductMedia::withoutWorkspaceScope()
            ->where('workspace_id', $product->workspace_id)
            ->where('product_id', $product->id)
            ->whereNull('locale')
            ->with(['asset' => fn ($query) => $query->withoutGlobalScopes()])
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();
    }

    /**
     * First-class media source references in gallery order.
     *
     * null means this Product has no first-class associations and the legacy JSON path
     * remains authoritative for compatibility.
     *
     * @return list<string|null>|null
     */
    public function firstClassSourceReferences(Product $product): ?array
    {
        $hasFirstClassMedia = ProductMedia::withoutWorkspaceScope()
            ->where('workspace_id', $product->workspace_id)
            ->where('product_id', $product->id)
            ->exists();

        if (! $hasFirstClassMedia) {
            return null;
        }

        return $this->productMedia($product)
            ->map(fn (ProductMedia $item): ?string => $this->sourceReference($item->asset))
            ->values()
            ->all();
    }

    /**
     * @return list<string>
     */
    public function orderedUrls(Product $product): array
    {
        $firstClass = $this->firstClassSourceReferences($product);

        if ($firstClass !== null) {
            return collect($firstClass)
                ->filter(fn ($url): bool => is_string($url) && trim($url) !== '')
                ->map(fn (string $url): string => trim($url))
                ->values()
                ->all();
        }

        $images = $product->images;

        if (is_string($images)) {
            $images = json_decode($images, true);
        }

        if (! is_array($images)) {
            return [];
        }

        return collect($images)
            ->filter(fn ($url): bool => is_string($url) && trim($url) !== '')
            ->map(fn (string $url): string => trim($url))
            ->unique()
            ->values()
            ->all();
    }

    public function firstImageUrl(Product $product): ?string
    {
        return $this->orderedUrls($product)[0] ?? null;
    }

    /**
     * @param  Collection<int, Product>  $products
     * @return array<int, list<string>>
     */
    public function orderedUrlsByProductId(Collection $products): array
    {
        if ($products->isEmpty()) {
            return [];
        }

        $workspaceIds = $products->pluck('workspace_id')->unique()->values();
        if ($workspaceIds->count() !== 1) {
            throw new \InvalidArgumentException('Bulk media reads must target a single workspace.');
        }

        $workspaceId = (string) $workspaceIds->first();
        $productIds = $products->pluck('id')->map(fn ($id): int => (int) $id)->all();

        $firstClassProductIds = ProductMedia::withoutWorkspaceScope()
            ->where('workspace_id', $workspaceId)
            ->whereIn('product_id', $productIds)
            ->whereNull('locale')
            ->distinct()
            ->pluck('product_id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        $firstClassSet = array_flip($firstClassProductIds);
        $mediaRows = $firstClassProductIds === []
            ? collect()
            : ProductMedia::withoutWorkspaceScope()
                ->where('workspace_id', $workspaceId)
                ->whereIn('product_id', $firstClassProductIds)
                ->whereNull('locale')
                ->with(['asset' => fn ($query) => $query->withoutGlobalScopes()])
                ->orderBy('sort_order')
                ->orderBy('id')
                ->get()
                ->groupBy(fn (ProductMedia $item): int => (int) $item->product_id);

        $urlsByProductId = [];
        foreach ($products as $product) {
            $productId = (int) $product->id;
            if (array_key_exists($productId, $firstClassSet)) {
                $urlsByProductId[$productId] = ($mediaRows->get($productId) ?? collect())
                    ->map(fn (ProductMedia $item): ?string => $this->sourceReference($item->asset))
                    ->filter(fn (?string $url): bool => is_string($url) && trim($url) !== '')
                    ->map(fn (string $url): string => trim($url))
                    ->values()
                    ->all();

                continue;
            }

            $images = $product->images;
            if (is_string($images)) {
                $images = json_decode($images, true);
            }

            if (! is_array($images)) {
                $urlsByProductId[$productId] = [];

                continue;
            }

            $urlsByProductId[$productId] = collect($images)
                ->filter(fn ($url): bool => is_string($url) && trim($url) !== '')
                ->map(fn (string $url): string => trim($url))
                ->unique()
                ->values()
                ->all();
        }

        return $urlsByProductId;
    }

    public function sourceReference(?MediaAsset $asset): ?string
    {
        return $this->sourceResolver->sourceReference($asset);
    }
}
