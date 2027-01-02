<?php

namespace App\Services\Catalog;

use App\Enums\ProductLifecycleStatus;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Workspace;
use App\Services\Catalog\Classification\CategoryDecision;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class MasterProductDraftCreator
{
    public function create(Workspace $workspace, array $input, ?CategoryDecision $category = null): Product
    {
        $parsed = $this->parseInput($workspace, $input);

        return DB::transaction(function () use ($workspace, $parsed, $category): Product {
            $lockedWorkspace = $this->lockWorkspace($workspace, $parsed['brand_id']);
            $product = $this->insertProduct($lockedWorkspace, $parsed, $category);

            ProductVariant::withoutWorkspaceScope()->create([
                'workspace_id' => $lockedWorkspace->id,
                'product_id' => $product->id,
                'onec_guid' => null,
                'sku' => $parsed['sku'],
                'barcode_ean' => $parsed['ean'],
                'attributes' => [],
                'is_active' => true,
            ]);

            return $product->fresh(['variants', 'productType']);
        });
    }

    /**
     * @param  list<array{sku?: ?string, barcode_ean?: ?string, attributes?: array<string, string>}>  $variants
     * @return array{product: Product, variants: list<ProductVariant>}
     */
    public function createWithVariants(Workspace $workspace, array $input, array $variants, ?CategoryDecision $category = null): array
    {
        if ($variants === []) {
            $product = $this->create($workspace, $input, $category);

            return [
                'product' => $product,
                'variants' => $product->variants->all(),
            ];
        }

        $parsed = $this->parseInput($workspace, $input);

        return DB::transaction(function () use ($workspace, $parsed, $variants, $category): array {
            $lockedWorkspace = $this->lockWorkspace($workspace, $parsed['brand_id']);
            $product = $this->insertProduct($lockedWorkspace, $parsed, $category);

            $createdVariants = [];

            foreach ($variants as $variantInput) {
                $variantSku = $this->nullableTrimmedString($variantInput['sku'] ?? null);
                $variantEan = $this->nullableTrimmedString($variantInput['barcode_ean'] ?? null);
                $attributes = is_array($variantInput['attributes'] ?? null) ? $variantInput['attributes'] : [];

                $createdVariants[] = ProductVariant::withoutWorkspaceScope()->create([
                    'workspace_id' => $lockedWorkspace->id,
                    'product_id' => $product->id,
                    'onec_guid' => null,
                    'sku' => $variantSku,
                    'barcode_ean' => $variantEan,
                    'attributes' => $attributes,
                    'is_active' => true,
                ]);
            }

            return [
                'product' => $product->fresh(['variants', 'productType']),
                'variants' => $createdVariants,
            ];
        });
    }

    /**
     * @return array{
     *     name: string,
     *     sku: ?string,
     *     ean: ?string,
     *     brand_id: ?string,
     *     category_id: mixed,
     *     merchant_type: ?string,
     *     description: ?string,
     *     url: ?string,
     *     lifecycle: ProductLifecycleStatus,
     *     physical: array<string, mixed>,
     * }
     */
    private function parseInput(Workspace $workspace, array $input): array
    {
        $name = trim((string) ($input['name'] ?? ''));

        if ($name === '') {
            throw new InvalidArgumentException('Product name is required.');
        }

        $sku = $this->nullableTrimmedString($input['sku'] ?? null);
        $ean = $this->nullableTrimmedString($input['barcode_ean'] ?? null);
        $brandId = filled($input['brand_id'] ?? null) ? (string) $input['brand_id'] : null;
        $categoryId = $input['category_id'] ?? null;
        $merchantType = $this->nullableTrimmedString($input['merchant_type'] ?? null);
        $description = $this->nullableTrimmedString($input['description'] ?? null);
        $url = $this->nullableTrimmedString($input['url'] ?? null);
        $lifecycle = ProductLifecycleStatus::tryFrom((string) ($input['lifecycle_status'] ?? ''))
            ?? ProductLifecycleStatus::Draft;
        $physical = [
            'net_weight' => $input['net_weight'] ?? null,
            'gross_weight' => $input['gross_weight'] ?? null,
            'width_mm' => $input['width_mm'] ?? null,
            'height_mm' => $input['height_mm'] ?? null,
            'depth_mm' => $input['depth_mm'] ?? null,
            'volume_m3' => $input['volume_m3'] ?? null,
            'package_quantity' => $input['package_quantity'] ?? null,
            'package_type' => $this->nullableTrimmedString($input['package_type'] ?? null),
            'units_per_box' => $input['units_per_box'] ?? null,
            'boxes_per_pallet' => $input['boxes_per_pallet'] ?? null,
            'lead_time_days' => $input['lead_time_days'] ?? null,
        ];

        if ($categoryId !== null && $categoryId !== '') {
            $categoryExists = Category::withoutWorkspaceScope()
                ->where('workspace_id', $workspace->id)
                ->whereKey($categoryId)
                ->exists();

            if (! $categoryExists) {
                throw new InvalidArgumentException('Product category must belong to the active workspace.');
            }

            if (! in_array(
                (int) $categoryId,
                app(CategoryHierarchyService::class)->effectiveActiveIds((string) $workspace->id),
                true,
            )) {
                throw new InvalidArgumentException('Product category must be active in the full category path.');
            }
        } else {
            $categoryId = null;
        }

        if ($brandId !== null) {
            $brandExists = Brand::withoutWorkspaceScope()
                ->where('workspace_id', $workspace->id)
                ->whereKey($brandId)
                ->where('is_active', true)
                ->exists();

            if (! $brandExists) {
                throw new InvalidArgumentException('Product brand must be an active Brand in the active workspace.');
            }
        }

        return [
            'name' => $name,
            'sku' => $sku,
            'ean' => $ean,
            'brand_id' => $brandId,
            'category_id' => $categoryId,
            'merchant_type' => $merchantType,
            'description' => $description,
            'url' => $url,
            'lifecycle' => $lifecycle,
            'physical' => $physical,
        ];
    }

    private function lockWorkspace(Workspace $workspace, ?string $brandId): Workspace
    {
        $lockedWorkspace = Workspace::query()
            ->whereKey($workspace->id)
            ->lockForUpdate()
            ->firstOrFail();

        if ($brandId !== null) {
            $lockedBrand = Brand::withoutWorkspaceScope()
                ->where('workspace_id', $lockedWorkspace->id)
                ->whereKey($brandId)
                ->where('is_active', true)
                ->lockForUpdate()
                ->first();

            if (! $lockedBrand instanceof Brand) {
                throw new InvalidArgumentException('Product brand must be an active Brand in the active workspace.');
            }
        }

        return $lockedWorkspace;
    }

    /**
     * @param  array{
     *     name: string,
     *     sku: ?string,
     *     ean: ?string,
     *     brand_id: ?string,
     *     category_id: mixed,
     *     merchant_type: ?string,
     *     description: ?string,
     *     url: ?string,
     *     lifecycle: ProductLifecycleStatus,
     *     physical: array<string, mixed>,
     * }  $parsed
     */
    private function insertProduct(Workspace $lockedWorkspace, array $parsed, ?CategoryDecision $category): Product
    {
        $product = new Product([
            'workspace_id' => $lockedWorkspace->id,
            'onec_guid' => null,
            'sku' => $parsed['sku'],
            'barcode_ean' => $parsed['ean'],
            'name' => $parsed['name'],
            'category_id' => $parsed['category_id'],
            'brand_id' => $parsed['brand_id'],
            'merchant_type' => $parsed['merchant_type'],
            'description' => $parsed['description'],
            'url' => $parsed['url'],
            ...$parsed['physical'],
            'is_active' => $parsed['lifecycle']->compatibilityIsActive(),
            'lifecycle_status' => $parsed['lifecycle'],
        ]);
        $product->decideCategory($category ?? CategoryDecision::unknown())->save();

        return $product;
    }

    private function nullableTrimmedString(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);

        return $value === '' ? null : $value;
    }
}
