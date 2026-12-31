<?php

namespace App\Services\ProductImport;

use App\Enums\AttributeStorageType;
use App\Models\Brand;
use App\Models\Category;
use App\Models\FieldBinding;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Workspace;
use App\Services\Catalog\CategoryHierarchyService;

final class ProductImportApplyContext
{
    /** @var array<string, array<int, true>> article or barcode in small letters => products */
    private array $productsBySku = [];

    /** @var array<string, array<int, true>> */
    private array $productsByGtin = [];

    /** @var array<string, true> */
    private array $existingSkus;

    /** @var array<string, list<string>> */
    private array $brandsByNormalizedName;

    /** @var array<string, list<int>> */
    private array $categoriesByNormalizedName;

    /** @var array<string, array{binding_id: string, object_type: string, storage_type: AttributeStorageType}> */
    private array $dynamicBindingsByCode;

    /** @var array<string, true> */
    private array $notAppliedFieldCodes;

    /**
     * @param  array<int, array<string, mixed>>  $sessionMapping
     */
    public function __construct(
        public readonly Workspace $workspace,
        array $sessionMapping,
    ) {
        $this->existingSkus = $this->loadExistingSkus($workspace);
        $this->brandsByNormalizedName = $this->loadBrands($workspace);
        $this->categoriesByNormalizedName = $this->loadCategories($workspace);
        [$this->dynamicBindingsByCode, $this->notAppliedFieldCodes] = $this->classifyMappings($sessionMapping);
    }

    public function skuExists(string $sku): bool
    {
        return isset($this->existingSkus[mb_strtolower($sku)]);
    }

    /**
     * The product a row is about: by the article, then by the barcode. Null when there is none, false when they fit several products
     * or name different ones.
     */
    public function existingProduct(?string $sku, ?string $gtin): int|false|null
    {
        $byGtin = $this->productsByGtin[self::gtin((string) $gtin) ?? ''] ?? [];
        $found = $this->productsBySku[mb_strtolower((string) $sku)] ?? [];
        $isKnown = $found !== [] || $byGtin !== [];
        $found = $found === [] || $byGtin === [] ? $found + $byGtin : array_intersect_key($found, $byGtin);

        return match (true) {
            count($found) === 1 => array_key_first($found),
            default => $isKnown ? false : null,
        };
    }

    /** A barcode without leading zeros: a spreadsheet drops them, and an UPC is an EAN with a zero before it. */
    private static function gtin(string $value): ?string
    {
        $digits = ltrim((string) preg_replace('/\.0+$|\s+/', '', $value), '0');

        return preg_match('/^\d{7,14}$/', $digits) === 1 ? $digits : null;
    }

    public function registerSku(string $sku): void
    {
        $this->existingSkus[mb_strtolower($sku)] = true;
    }

    /**
     * @return array{0: ?string, 1: bool}
     */
    public function resolveBrandId(?string $raw): array
    {
        if ($raw === null || trim($raw) === '') {
            return [null, false];
        }

        $key = $this->normalizeComparableName($raw);
        $matches = $this->brandsByNormalizedName[$key] ?? [];

        if (count($matches) === 1) {
            return [$matches[0], false];
        }

        return [null, true];
    }

    /**
     * @return array{0: ?int, 1: bool}
     */
    public function resolveCategoryId(?string $raw): array
    {
        if ($raw === null || trim($raw) === '') {
            return [null, false];
        }

        $key = $this->normalizeComparableName($raw);
        $matches = $this->categoriesByNormalizedName[$key] ?? [];

        if (count($matches) === 1) {
            return [$matches[0], false];
        }

        return [null, true];
    }

    /**
     * @return array<string, true>
     */
    public function notAppliedFieldCodes(): array
    {
        return $this->notAppliedFieldCodes;
    }

    /**
     * @return array{binding_id: string, object_type: string, storage_type: AttributeStorageType}|null
     */
    public function dynamicBindingForCode(string $code): ?array
    {
        return $this->dynamicBindingsByCode[$code] ?? null;
    }

    /**
     * @param  array<int, array<string, mixed>>  $sessionMapping
     * @return array{0: array<string, array{binding_id: string, object_type: string, storage_type: AttributeStorageType}>, 1: array<string, true>}
     */
    private function classifyMappings(array $sessionMapping): array
    {
        $bindingIds = [];
        foreach ($sessionMapping as $definition) {
            $bindingId = $definition['binding_id'] ?? null;
            if (is_string($bindingId) && $bindingId !== '') {
                $bindingIds[$bindingId] = true;
            }
        }

        $bindings = FieldBinding::query()
            ->whereIn('id', array_keys($bindingIds))
            ->with('fieldDefinition')
            ->get()
            ->keyBy(fn (FieldBinding $binding): string => (string) $binding->getKey());

        $dynamic = [];
        $notApplied = [];

        foreach ($sessionMapping as $definition) {
            $code = (string) ($definition['code'] ?? '');
            if ($code === '' || $code === 'price') {
                $notApplied[$code === '' ? 'unknown' : $code] = true;

                continue;
            }

            if (in_array($code, self::NOT_APPLIED_CODES, true)) {
                $notApplied[$code] = true;

                continue;
            }

            if (in_array($code, ['brand', 'category'], true)) {
                continue;
            }

            if (in_array($code, self::CREATOR_FIELD_CODES, true)) {
                continue;
            }

            $bindingId = (string) ($definition['binding_id'] ?? '');
            $binding = $bindings->get($bindingId);
            $fieldDefinition = $binding?->fieldDefinition;
            if ($fieldDefinition?->is_localizable === true) {
                $notApplied[$code] = true;

                continue;
            }

            if ($binding && $binding->storage_type === AttributeStorageType::Dynamic) {
                if (! ProductImportFieldCoercion::isImportableDynamicDataType($fieldDefinition?->data_type)) {
                    $notApplied[$code] = true;

                    continue;
                }

                $dynamic[$code] = [
                    'binding_id' => $bindingId,
                    'object_type' => $binding->object_type?->value ?? (string) $binding->object_type,
                    'storage_type' => $binding->storage_type,
                    'data_type' => $fieldDefinition->data_type?->value ?? (string) $fieldDefinition->data_type,
                    'definition' => $fieldDefinition,
                ];

                continue;
            }

            $notApplied[$code] = true;
        }

        return [$dynamic, $notApplied];
    }

    /** @return array<string, true> */
    private function loadExistingSkus(Workspace $workspace): array
    {
        $skus = [];
        foreach ([[Product::class, 'id'], [ProductVariant::class, 'product_id']] as [$model, $owner]) {
            foreach ($model::withoutWorkspaceScope()->where('workspace_id', $workspace->id)->toBase()->select([$owner.' as product', 'sku', 'barcode_ean'])->cursor() as $row) {
                if ((string) $row->sku !== '') {
                    $skus[mb_strtolower($row->sku)] = true;
                    $this->productsBySku[mb_strtolower($row->sku)][(int) $row->product] = true;
                }
                if (($gtin = self::gtin((string) $row->barcode_ean)) !== null) {
                    $this->productsByGtin[$gtin][(int) $row->product] = true;
                }
            }
        }

        return $skus;
    }

    /** @return array<string, list<string>> */
    private function loadBrands(Workspace $workspace): array
    {
        $map = [];
        $brands = Brand::withoutWorkspaceScope()
            ->where('workspace_id', $workspace->id)
            ->where('is_active', true)
            ->get(['id', 'name']);

        foreach ($brands as $brand) {
            $key = $this->normalizeComparableName((string) $brand->name);
            $map[$key][] = (string) $brand->id;
        }

        return $map;
    }

    /** @return array<string, list<int>> */
    private function loadCategories(Workspace $workspace): array
    {
        $activeIds = app(CategoryHierarchyService::class)->effectiveActiveIds((string) $workspace->id);
        $activeLookup = array_fill_keys($activeIds, true);
        $map = [];

        $categories = Category::withoutWorkspaceScope()
            ->where('workspace_id', $workspace->id)
            ->get();

        foreach ($categories as $category) {
            if (! isset($activeLookup[(int) $category->id])) {
                continue;
            }

            foreach ($category->localizedNames() as $name) {
                $trimmed = trim((string) $name);
                if ($trimmed === '') {
                    continue;
                }
                $key = $this->normalizeComparableName($trimmed);
                $map[$key][] = (int) $category->id;
            }
        }

        foreach ($map as $key => $ids) {
            $map[$key] = array_values(array_unique($ids));
        }

        return $map;
    }

    private function normalizeComparableName(string $value): string
    {
        $value = trim($value);
        if (class_exists(\Normalizer::class)) {
            $normalized = \Normalizer::normalize($value, \Normalizer::FORM_KC);
            if (is_string($normalized)) {
                $value = $normalized;
            }
        }
        $value = mb_convert_case($value, MB_CASE_FOLD, 'UTF-8');

        return preg_replace('/\s+/u', ' ', $value) ?? $value;
    }

    private const CREATOR_FIELD_CODES = [
        'name',
        'sku',
        'gtin',
        'url',
        'merchant_type',
        'description',
        'net_weight',
        'gross_weight',
        'width_mm',
        'height_mm',
        'depth_mm',
        'volume_m3',
        'package_quantity',
        'package_type',
        'units_per_box',
        'boxes_per_pallet',
        'lead_time_days',
    ];

    private const NOT_APPLIED_CODES = [
        'price',
        'sale_price',
        'cost_price',
        'unit',
        'min_order_quantity',
        'order_step',
        'barcode_box',
        'meta_title',
        'meta_description',
        'availability',
        'image',
        'images',
        'tags',
        'status',
        'internal_product_id',
        'onec_guid',
        'recommended_retail_price',
        'synced_at',
        'variant_attributes',
        'identifier_exists',
        'rozetka_category_id',
    ];
}
