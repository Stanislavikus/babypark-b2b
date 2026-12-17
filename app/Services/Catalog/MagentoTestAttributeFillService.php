<?php

namespace App\Services\Catalog;

use App\Enums\AttributeDataType;
use App\Enums\FieldObjectType;
use App\Enums\SyncConfigurationOperationalState;
use App\Enums\SyncDataDomain;
use App\Models\AdobeProductAttributeSet;
use App\Models\ConnectorAccount;
use App\Models\FieldBinding;
use App\Models\FieldDefinition;
use App\Models\FieldMapping;
use App\Models\FieldOptionMapping;
use App\Models\Product;
use App\Models\ProductFieldValue;
use App\Models\ProductType;
use App\Models\ProductTypeFieldPlacement;
use App\Models\ProductVariant;
use App\Models\SyncConfiguration;
use App\Models\VariantFieldValue;
use App\Services\Catalog\Exceptions\MagentoTestAttributeFillException;
use App\Services\Fields\GovernedDynamicFieldValueWriter;
use App\Services\Sync\AdobeProductClassificationReadService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class MagentoTestAttributeFillService
{
    public function __construct(
        private readonly AdobeProductClassificationReadService $classificationReadService,
        private readonly GovernedDynamicFieldValueWriter $fieldValueWriter,
    ) {}

    /**
     * @return array{
     *     products_found: int,
     *     products_changed: int,
     *     products_skipped: int,
     *     fields_filled: int,
     *     fields_unfillable: int,
     *     variants_found: int,
     *     variant_fields_filled: int,
     *     variant_fields_unfillable: int,
     *     variant_skus_assigned: int,
     *     variant_skus_skipped: int,
     * }
     */
    public function run(string $setName, string $skuPrefix, bool $apply): array
    {
        $accounts = ConnectorAccount::withoutWorkspaceScope()
            ->where('is_enabled', true)
            ->whereHas('connectorDefinition', fn ($query) => $query->where('code', 'adobe_commerce'))
            ->get();

        $productsFound = 0;
        $productsChanged = 0;
        $productsSkipped = 0;
        $fieldsFilled = 0;
        $fieldsUnfillable = 0;
        $variantsFound = 0;
        $variantFieldsFilled = 0;
        $variantFieldsUnfillable = 0;
        $variantSkusAssigned = 0;
        $variantSkusSkipped = 0;

        foreach ($accounts as $account) {
            $attributeSet = AdobeProductAttributeSet::withoutWorkspaceScope()
                ->where('workspace_id', $account->workspace_id)
                ->where('connector_account_id', $account->id)
                ->where('name', $setName)
                ->whereNull('missing_since')
                ->first();

            if ($attributeSet === null) {
                continue;
            }

            $productType = ProductType::withoutWorkspaceScope()
                ->where('workspace_id', $account->workspace_id)
                ->where('localized_labels->uk', (string) $attributeSet->name)
                ->first();

            if ($productType === null) {
                $productType = ProductType::withoutWorkspaceScope()
                    ->where('workspace_id', $account->workspace_id)
                    ->where('code', 'mg_type_'.str($attributeSet->name)->slug('_'))
                    ->first();
            }

            $syncConfiguration = $this->productsExportConfiguration($account);

            $candidates = Product::withoutWorkspaceScope()
                ->where('workspace_id', $account->workspace_id)
                ->where(function ($query) use ($skuPrefix): void {
                    $query->where('sku', 'like', $skuPrefix.'%')
                        ->orWhereHas('variants', fn ($variantQuery) => $variantQuery
                            ->where('is_active', true)
                            ->where('sku', 'like', $skuPrefix.'%'));
                })
                ->with(['variants' => fn ($query) => $query->where('is_active', true)->orderBy('id')])
                ->get();

            $classifications = $this->classificationReadService->resolveForProductIds(
                $account,
                $candidates->pluck('id')->map(static fn ($id): int => (int) $id)->all(),
            );

            foreach ($candidates as $product) {
                $classification = $classifications[(string) $product->id] ?? null;
                if ($classification === null || $classification->attributeSetName !== $setName) {
                    continue;
                }

                $activeVariants = $product->variants->values();
                if ($activeVariants->isEmpty()) {
                    continue;
                }

                $productsFound++;
                $variantsFound += $activeVariants->count();

                if ($productType === null) {
                    $productsSkipped++;

                    continue;
                }

                $requiredProductPlacements = $this->requiredPlacements($productType, FieldObjectType::Product);
                $requiredVariantPlacements = $this->requiredPlacements($productType, FieldObjectType::ProductVariant);

                $productFillPlan = $this->buildProductFillPlan($product, $requiredProductPlacements);
                $fieldsUnfillable += $productFillPlan['unfillable'];

                $variantFillPlans = [];
                foreach ($activeVariants as $variantIndex => $variant) {
                    $variantFillPlans[$variant->id] = $this->buildVariantFillPlan(
                        $account,
                        $attributeSet,
                        $syncConfiguration,
                        $variant,
                        $requiredVariantPlacements,
                        $variantIndex,
                    );
                    $variantFieldsUnfillable += $variantFillPlans[$variant->id]['unfillable'];
                }

                $skuPlans = $this->buildVariantSkuPlans($product, $activeVariants, $account->workspace_id);

                $hasProductWork = $productFillPlan['fillable'] > 0;
                $hasVariantFieldWork = collect($variantFillPlans)->contains(
                    static fn (array $plan): bool => $plan['fillable'] > 0,
                );
                $hasSkuWork = $apply && collect($skuPlans)->contains(
                    static fn (array $plan): bool => $plan['assign'],
                );

                if (! $hasProductWork && ! $hasVariantFieldWork && ! $hasSkuWork) {
                    $productsSkipped++;
                    $variantSkusSkipped += collect($skuPlans)->filter(
                        static fn (array $plan): bool => $plan['skipped'],
                    )->count();

                    continue;
                }

                if (! $apply) {
                    $productsChanged++;
                    $fieldsFilled += $productFillPlan['fillable'];
                    $variantFieldsFilled += collect($variantFillPlans)->sum('fillable');
                    $variantSkusSkipped += collect($skuPlans)->filter(
                        static fn (array $plan): bool => $plan['skipped'],
                    )->count();

                    continue;
                }

                DB::transaction(function () use (
                    $product,
                    $productType,
                    $requiredProductPlacements,
                    $productFillPlan,
                    $activeVariants,
                    $variantFillPlans,
                    $requiredVariantPlacements,
                    $skuPlans,
                    &$fieldsFilled,
                    &$variantFieldsFilled,
                    &$variantSkusAssigned,
                    &$variantSkusSkipped,
                    &$productsChanged,
                ): void {
                    $productTouched = false;

                    if ((string) $product->product_type_id !== (string) $productType->id) {
                        $product->product_type_id = $productType->id;
                        $product->save();
                    }

                    if ($productFillPlan['fillable'] > 0) {
                        foreach ($requiredProductPlacements as $placement) {
                            $binding = $placement->fieldBinding;
                            $definition = $binding?->fieldDefinition;
                            if ($binding === null || $definition === null) {
                                continue;
                            }

                            $existing = ProductFieldValue::withoutWorkspaceScope()
                                ->where('product_id', $product->id)
                                ->where('field_binding_id', $binding->id)
                                ->lockForUpdate()
                                ->first();

                            if ($this->hasStoredValue($existing)) {
                                continue;
                            }

                            $value = $productFillPlan['values'][(string) $binding->id] ?? null;
                            if ($value === null) {
                                continue;
                            }

                            $locale = $definition->is_localizable ? 'uk' : null;
                            $this->fieldValueWriter->set(
                                (string) $product->workspace_id,
                                FieldObjectType::Product,
                                $product->id,
                                (string) $binding->id,
                                $value,
                                $locale,
                            );
                            $fieldsFilled++;
                            $productTouched = true;
                        }
                    }

                    foreach ($activeVariants as $variantIndex => $variant) {
                        $plan = $variantFillPlans[$variant->id] ?? ['fillable' => 0, 'values' => []];

                        foreach ($requiredVariantPlacements as $placement) {
                            $binding = $placement->fieldBinding;
                            $definition = $binding?->fieldDefinition;
                            if ($binding === null || $definition === null) {
                                continue;
                            }

                            $existing = VariantFieldValue::withoutWorkspaceScope()
                                ->where('variant_id', $variant->id)
                                ->where('field_binding_id', $binding->id)
                                ->lockForUpdate()
                                ->first();

                            if ($this->hasStoredValue($existing)) {
                                continue;
                            }

                            $value = $plan['values'][(string) $binding->id] ?? null;
                            if ($value === null) {
                                continue;
                            }

                            $locale = $definition->is_localizable ? 'uk' : null;
                            $this->fieldValueWriter->set(
                                (string) $product->workspace_id,
                                FieldObjectType::ProductVariant,
                                $variant->id,
                                (string) $binding->id,
                                $value,
                                $locale,
                            );
                            $variantFieldsFilled++;
                            $productTouched = true;
                        }

                        $skuPlan = $skuPlans[$variant->id] ?? ['assign' => false, 'sku' => null, 'skipped' => false];
                        if ($skuPlan['assign'] && is_string($skuPlan['sku'])) {
                            $variant->sku = $skuPlan['sku'];
                            $variant->save();
                            $variantSkusAssigned++;
                            $productTouched = true;
                        } elseif ($skuPlan['skipped']) {
                            $variantSkusSkipped++;
                        }
                    }

                    if ($productTouched) {
                        $productsChanged++;
                    }
                });
            }
        }

        if ($productsFound === 0) {
            throw MagentoTestAttributeFillException::noProductsMatched();
        }

        return [
            'products_found' => $productsFound,
            'products_changed' => $productsChanged,
            'products_skipped' => $productsSkipped,
            'fields_filled' => $fieldsFilled,
            'fields_unfillable' => $fieldsUnfillable,
            'variants_found' => $variantsFound,
            'variant_fields_filled' => $variantFieldsFilled,
            'variant_fields_unfillable' => $variantFieldsUnfillable,
            'variant_skus_assigned' => $variantSkusAssigned,
            'variant_skus_skipped' => $variantSkusSkipped,
        ];
    }

    /**
     * @return Collection<int, ProductTypeFieldPlacement>
     */
    private function requiredPlacements(ProductType $productType, FieldObjectType $objectType): Collection
    {
        return ProductTypeFieldPlacement::withoutWorkspaceScope()
            ->where('product_type_id', $productType->id)
            ->where('required_for_completeness', true)
            ->with('fieldBinding.fieldDefinition')
            ->get()
            ->filter(static fn (ProductTypeFieldPlacement $placement): bool => $placement->fieldBinding?->object_type === $objectType);
    }

    /**
     * @param  Collection<int, ProductTypeFieldPlacement>  $placements
     * @return array{fillable: int, unfillable: int, values: array<string, mixed>}
     */
    private function buildProductFillPlan(Product $product, Collection $placements): array
    {
        $fillable = 0;
        $unfillable = 0;
        $values = [];

        foreach ($placements as $placement) {
            $binding = $placement->fieldBinding;
            $definition = $binding?->fieldDefinition;
            if ($binding === null || $definition === null) {
                continue;
            }

            $existing = ProductFieldValue::withoutWorkspaceScope()
                ->where('product_id', $product->id)
                ->where('field_binding_id', $binding->id)
                ->first();

            if ($this->hasStoredValue($existing)) {
                continue;
            }

            if (! $this->canProvideTestValue($definition, null)) {
                $unfillable++;

                continue;
            }

            $values[(string) $binding->id] = $this->testValueFor($definition->data_type, $definition->validation_rules ?? null, 0);
            $fillable++;
        }

        return [
            'fillable' => $fillable,
            'unfillable' => $unfillable,
            'values' => $values,
        ];
    }

    /**
     * @param  Collection<int, ProductTypeFieldPlacement>  $placements
     * @return array{fillable: int, unfillable: int, values: array<string, mixed>}
     */
    private function buildVariantFillPlan(
        ConnectorAccount $account,
        AdobeProductAttributeSet $attributeSet,
        ?SyncConfiguration $syncConfiguration,
        ProductVariant $variant,
        Collection $placements,
        int $variantIndex,
    ): array {
        $fillable = 0;
        $unfillable = 0;
        $values = [];

        foreach ($placements as $placement) {
            $binding = $placement->fieldBinding;
            $definition = $binding?->fieldDefinition;
            if ($binding === null || $definition === null) {
                continue;
            }

            $existing = VariantFieldValue::withoutWorkspaceScope()
                ->where('variant_id', $variant->id)
                ->where('field_binding_id', $binding->id)
                ->first();

            if ($this->hasStoredValue($existing)) {
                continue;
            }

            $selectCodes = $this->selectOptionCodesForVariantFill(
                $account,
                $attributeSet,
                $syncConfiguration,
                $binding,
                $definition,
            );

            if (
                in_array($definition->data_type, [AttributeDataType::Select, AttributeDataType::MultiSelect], true)
                && $selectCodes === []
            ) {
                $unfillable++;

                continue;
            }

            if (! $this->canProvideTestValue($definition, $selectCodes)) {
                $unfillable++;

                continue;
            }

            if (
                in_array($definition->data_type, [AttributeDataType::Select, AttributeDataType::MultiSelect], true)
                && $variantIndex >= count($selectCodes)
            ) {
                $unfillable++;

                continue;
            }

            $values[(string) $binding->id] = $this->testValueFor(
                $definition->data_type,
                $definition->validation_rules ?? null,
                $variantIndex,
                $selectCodes,
            );
            $fillable++;
        }

        return [
            'fillable' => $fillable,
            'unfillable' => $unfillable,
            'values' => $values,
        ];
    }

    /**
     * @param  Collection<int, ProductVariant>  $variants
     * @return array<int, array{assign: bool, sku: ?string, skipped: bool}>
     */
    private function buildVariantSkuPlans(Product $product, Collection $variants, string $workspaceId): array
    {
        $plans = [];
        $reservedSkus = ProductVariant::withoutWorkspaceScope()
            ->where('workspace_id', $workspaceId)
            ->pluck('sku')
            ->filter(static fn (?string $sku): bool => is_string($sku) && $sku !== '')
            ->flip()
            ->all();

        $sequence = 0;
        foreach ($variants as $variant) {
            $sequence++;
            $currentSku = trim((string) $variant->sku);

            if ($currentSku !== '') {
                $plans[$variant->id] = ['assign' => false, 'sku' => null, 'skipped' => false];

                continue;
            }

            $candidate = trim((string) $product->sku).'-V'.$sequence;
            if ($candidate === '-V'.$sequence || isset($reservedSkus[$candidate])) {
                $plans[$variant->id] = ['assign' => false, 'sku' => null, 'skipped' => true];

                continue;
            }

            $plans[$variant->id] = ['assign' => true, 'sku' => $candidate, 'skipped' => false];
            $reservedSkus[$candidate] = true;
        }

        return $plans;
    }

    /**
     * @param  list<string>|null  $selectCodes
     */
    private function canProvideTestValue(FieldDefinition $definition, ?array $selectCodes): bool
    {
        if (! in_array($definition->data_type, [AttributeDataType::Select, AttributeDataType::MultiSelect], true)) {
            return true;
        }

        $codes = $selectCodes ?? $this->optionCodesFromDefinition($definition->validation_rules ?? null);

        return $codes !== [];
    }

    /**
     * @param  array<string, mixed>|null  $validationRules
     * @param  list<string>  $selectCodes
     */
    private function testValueFor(
        AttributeDataType $dataType,
        ?array $validationRules,
        int $variantIndex,
        array $selectCodes = [],
    ): mixed {
        return match ($dataType) {
            AttributeDataType::LongText => 'Тестове значення',
            AttributeDataType::Number => 1,
            AttributeDataType::Decimal => '1.5',
            AttributeDataType::Boolean => true,
            AttributeDataType::Date => now()->toDateString(),
            AttributeDataType::Select => $selectCodes !== []
                ? $selectCodes[$variantIndex]
                : $this->firstOptionCode($validationRules),
            AttributeDataType::MultiSelect => [
                $selectCodes !== []
                    ? $selectCodes[$variantIndex]
                    : $this->firstOptionCode($validationRules),
            ],
            default => 'Тест',
        };
    }

    /**
     * @return list<string>
     */
    private function selectOptionCodesForVariantFill(
        ConnectorAccount $account,
        AdobeProductAttributeSet $attributeSet,
        ?SyncConfiguration $syncConfiguration,
        FieldBinding $binding,
        FieldDefinition $definition,
    ): array {
        if (
            ! in_array($definition->data_type, [AttributeDataType::Select, AttributeDataType::MultiSelect], true)
            || $syncConfiguration === null
        ) {
            return $this->optionCodesFromDefinition($definition->validation_rules ?? null);
        }

        $fieldMapping = FieldMapping::withoutWorkspaceScope()
            ->where('workspace_id', $account->workspace_id)
            ->where('sync_configuration_id', $syncConfiguration->id)
            ->where('field_binding_id', $binding->id)
            ->where(function ($query) use ($attributeSet): void {
                $query->where('adobe_product_attribute_set_id', $attributeSet->id)
                    ->orWhereNull('adobe_product_attribute_set_id');
            })
            ->orderByRaw('CASE WHEN adobe_product_attribute_set_id IS NULL THEN 1 ELSE 0 END')
            ->first();

        if ($fieldMapping === null) {
            return $this->optionCodesFromDefinition($definition->validation_rules ?? null);
        }

        $mappedInternalKeys = FieldOptionMapping::withoutWorkspaceScope()
            ->where('field_mapping_id', $fieldMapping->id)
            ->pluck('internal_option_key')
            ->all();

        if ($mappedInternalKeys === []) {
            return $this->optionCodesFromDefinition($definition->validation_rules ?? null);
        }

        $mappedLookup = array_fill_keys($mappedInternalKeys, true);
        $ordered = [];

        foreach ($this->optionCodesFromDefinition($definition->validation_rules ?? null) as $code) {
            if (isset($mappedLookup[$code])) {
                $ordered[] = $code;
            }
        }

        return $ordered;
    }

    private function productsExportConfiguration(ConnectorAccount $account): ?SyncConfiguration
    {
        return SyncConfiguration::withoutWorkspaceScope()
            ->where('workspace_id', $account->workspace_id)
            ->where('connector_account_id', $account->id)
            ->where('data_domain', SyncDataDomain::Products)
            ->where('operational_state', SyncConfigurationOperationalState::Enabled)
            ->first();
    }

    private function hasStoredValue(ProductFieldValue|VariantFieldValue|null $existing): bool
    {
        if ($existing === null) {
            return false;
        }

        if ($existing->value_text !== null && $existing->value_text !== '') {
            return true;
        }

        if ($existing->value_num !== null) {
            return true;
        }

        return $existing->value_jsonb !== null && $existing->value_jsonb !== [];
    }

    /**
     * @param  array<string, mixed>|null  $validationRules
     * @return list<string>
     */
    private function optionCodesFromDefinition(?array $validationRules): array
    {
        $options = $validationRules['options'] ?? null;
        if (! is_array($options) || $options === []) {
            return [];
        }

        $codes = [];
        foreach ($options as $option) {
            if (is_array($option) && isset($option['code']) && is_string($option['code']) && $option['code'] !== '') {
                $codes[] = $option['code'];
            }
        }

        return $codes;
    }

    /**
     * @param  array<string, mixed>|null  $validationRules
     */
    private function firstOptionCode(?array $validationRules): ?string
    {
        $codes = $this->optionCodesFromDefinition($validationRules);

        return $codes[0] ?? null;
    }
}
