<?php

namespace App\Services\ProductImport;

use App\Enums\AttributeStorageType;
use App\Models\Brand;
use App\Models\Category;
use App\Models\FieldBinding;
use App\Models\FieldDefinition;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Workspace;
use App\Services\Catalog\CategoryHierarchyService;
use App\Support\Fields\Gs1Gtin;

final class ProductImportApplyContext
{
    /** @var array<string, array<int, true>> article or barcode in small letters => products */
    private array $productsBySku = [];

    /** @var array<string, array<int, true>> */
    private array $productsByGtin = [];

    /** @var array<int, string> product => stamp of its article and barcode and of those of its variants, as they were read */
    private array $identities = [];

    /** @var array<int, true> products that have a barcode of their own */
    private array $withGtin = [];

    /** The articles of the file are ours, not those of a supplier. */
    private readonly bool $hasOwnArticles;

    /** @var array<int, array<string, array<string, list<int>>>> product => field => value => rows of the file */
    private array $claims = [];

    /** @var array{fields: array<string, string>, rows: array<int, array{int, string}>}|null */
    private ?array $plan = null;

    /** @var array<string, string>|null */
    private ?array $stamps = null;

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
        $this->hasOwnArticles = array_any($sessionMapping, static fn (array $definition): bool => ($definition['code'] ?? '') === 'sku' && ($definition['is_ours'] ?? false));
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
     * The product a row is about. A barcode tells it for certain. An article alone does only when the file is known to carry our
     * articles: a supplier may give the same number to something else.
     *
     * @return array{product: int|null, reason: string|null} neither when the product is new; a reason when nobody can be sure
     */
    public function match(?string $sku, ?string $gtin): array
    {
        $none = static fn (?string $reason): array => ['product' => null, 'reason' => $reason];
        $bySku = $this->productsBySku[mb_strtolower((string) $sku)] ?? [];
        $digits = self::gtin((string) $gtin);
        $isGiven = ! in_array(trim((string) $gtin), ['', '0'], true);
        if ($isGiven && ($digits === null || ! Gs1Gtin::isValid(str_pad($digits, 14, '0', STR_PAD_LEFT)))) {
            // Digits of the right length with a wrong last one are a misprint; anything else may be a code of the shop for a new product.
            return $none($bySku === [] && ($digits === null || ! in_array(strlen(trim((string) $gtin)), [8, 12, 13, 14], true)) ? null : 'bad_barcode');
        }
        $byGtin = $isGiven ? $this->productsByGtin[$digits] ?? [] : [];
        if (count($byGtin) > 1 || ($byGtin !== [] && $bySku !== [] && array_intersect_key($byGtin, $bySku) === [])) {
            return $none('several');
        }
        if ($byGtin !== []) {
            return ['product' => array_key_first($byGtin), 'reason' => null];
        }

        return match (true) {
            $bySku === [] => $none(null),
            count($bySku) > 1 => $none('several'),
            ! $this->hasOwnArticles => $none('article_only'),
            $isGiven && isset($this->withGtin[array_key_first($bySku)]) => $none('other_barcode'),
            default => ['product' => array_key_first($bySku), 'reason' => null],
        };
    }

    /** Nobody has changed the article or the barcode of the product since the file was compared with the catalogue. Locks the product. */
    public function isStill(int $productId): bool
    {
        Product::withoutWorkspaceScope()->where('workspace_id', $this->workspace->id)->whereKey($productId)->lockForUpdate()->value('id');

        return self::stampOf($this->readIdentities($this->workspace, [$productId])[$productId] ?? []) === $this->identityOf($productId);
    }

    public function identityOf(int $productId): string
    {
        return $this->identities[$productId] ?? self::stampOf([]);
    }

    /**
     * What a person saw before the file was applied. A row that is now about another product and a field that now means something else
     * are left out.
     *
     * @param  array{fields: array<string, string>, rows: array<int, array{int, string}>}|null  $plan
     */
    public function expect(?array $plan): void
    {
        $this->plan = $plan;
    }

    public function isAsPlanned(int $row, ?int $productId): bool
    {
        return $this->plan === null || ($this->plan['rows'][$row] ?? null) === ($productId === null ? null : [$productId, $this->identityOf($productId)]);
    }

    public function isFieldAsPlanned(string $code): bool
    {
        return $this->plan === null || ($this->plan['fields'][$code] ?? null) === ($this->fieldStamps()[$code] ?? null);
    }

    /** @param list<array{string, string}> $identity */
    private static function stampOf(array $identity): string
    {
        sort($identity);

        return hash('xxh128', json_encode($identity, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
    }

    /** What the file says about one characteristic of one product, in all its rows. */
    public function claim(int $productId, string $code, string $value, int $row): void
    {
        $this->claims[$productId][$code][$value][] = $row;
    }

    /** @return list<int>|null the rows that say different things; null when they agree */
    public function conflict(int $productId, string $code): ?array
    {
        $claims = $this->claims[$productId][$code] ?? [];

        return count($claims) < 2 ? null : array_slice(array_values(array_unique(array_merge(...array_values($claims)))), 0, 10);
    }

    public function labelOf(string $code): string
    {
        return $this->dynamicBindingsByCode[$code]['definition']->localizedLabel(app()->getLocale());
    }

    /** @return array<string, string> field => everything about it that changes the meaning of a value */
    public function fieldStamps(): array
    {
        return $this->stamps ??= array_map(static fn (array $binding): string => self::stampOfField($binding['definition']), $this->dynamicBindingsByCode);
    }

    public static function stampOfField(FieldDefinition $definition): string
    {
        return hash('xxh128', json_encode([$definition->data_type?->value, $definition->measureUnit(), $definition->is_safety, $definition->validation_rules, $definition->status?->value], JSON_THROW_ON_ERROR));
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
        foreach ($this->readIdentities($workspace) as $product => $pairs) {
            $this->identities[$product] = self::stampOf($pairs);
            foreach ($pairs as [$sku, $barcode]) {
                if ($sku !== '') {
                    $skus[mb_strtolower($sku)] = true;
                    $this->productsBySku[mb_strtolower($sku)][$product] = true;
                }
                if (($gtin = self::gtin($barcode)) !== null) {
                    $this->productsByGtin[$gtin][$product] = true;
                    $this->withGtin[$product] = true;
                }
            }
        }

        return $skus;
    }

    /**
     * @param  list<int>|null  $productIds
     * @return array<int, list<array{string, string}>> product => article and barcode of it and of its variants
     */
    private function readIdentities(Workspace $workspace, ?array $productIds = null): array
    {
        $found = [];
        foreach ([[Product::class, 'id'], [ProductVariant::class, 'product_id']] as [$model, $owner]) {
            $query = $model::withoutWorkspaceScope()->where('workspace_id', $workspace->id)->when($productIds !== null, static fn ($query) => $query->whereIn($owner, $productIds));
            foreach ($query->toBase()->select([$owner.' as product', 'sku', 'barcode_ean'])->cursor() as $row) {
                $found[(int) $row->product][] = [(string) $row->sku, (string) $row->barcode_ean];
            }
        }

        return $found;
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
