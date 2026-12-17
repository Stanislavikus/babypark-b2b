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

                $variantFillPlans = $this->buildVariantFillPlansForProduct(
                    $account,
                    $attributeSet,
                    $syncConfiguration,
                    $activeVariants,
                    $requiredVariantPlacements,
                );
                $variantFieldsUnfillable += collect($variantFillPlans)->sum('unfillable');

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
     * @param  Collection<int, ProductVariant>  $activeVariants
     * @param  Collection<int, ProductTypeFieldPlacement>  $placements
     * @return array<int, array{fillable: int, unfillable: int, values: array<string, mixed>}>
     */
    private function buildVariantFillPlansForProduct(
        ConnectorAccount $account,
        AdobeProductAttributeSet $attributeSet,
        ?SyncConfiguration $syncConfiguration,
        Collection $activeVariants,
        Collection $placements,
    ): array {
        /** @var array<int, array{fillable: int, unfillable: int, values: array<string, mixed>}> $plans */
        $plans = [];

        foreach ($activeVariants as $variant) {
            $plans[$variant->id] = ['fillable' => 0, 'unfillable' => 0, 'values' => []];
        }

        $selectFieldSpecs = [];
        $nonSelectPlacements = [];

        foreach ($placements as $placement) {
            $binding = $placement->fieldBinding;
            $definition = $binding?->fieldDefinition;
            if ($binding === null || $definition === null) {
                continue;
            }

            if (in_array($definition->data_type, [AttributeDataType::Select, AttributeDataType::MultiSelect], true)) {
                $selectCodes = $this->selectOptionCodesForVariantFill(
                    $account,
                    $attributeSet,
                    $syncConfiguration,
                    $binding,
                    $definition,
                );

                $selectFieldSpecs[] = [
                    'binding_id' => (string) $binding->id,
                    'definition' => $definition,
                    'codes' => $selectCodes,
                ];

                continue;
            }

            $nonSelectPlacements[] = $placement;
        }

        usort(
            $selectFieldSpecs,
            static fn (array $left, array $right): int => strcmp($left['binding_id'], $right['binding_id']),
        );

        foreach ($selectFieldSpecs as $spec) {
            if ($spec['codes'] !== []) {
                continue;
            }

            foreach ($activeVariants as $variant) {
                if ($this->hasStoredValue($this->variantFieldValue($variant, $spec['binding_id']))) {
                    continue;
                }

                $plans[$variant->id]['unfillable']++;
            }
        }

        $selectFieldSpecs = array_values(array_filter(
            $selectFieldSpecs,
            static fn (array $spec): bool => $spec['codes'] !== [],
        ));

        /** @var list<array<string, string>> $reservedSelectTuples */
        $reservedSelectTuples = [];

        if ($selectFieldSpecs !== []) {
            foreach ($activeVariants as $variant) {
                $existingTuple = $this->existingVariantSelectTuple($variant, $selectFieldSpecs);

                if ($existingTuple !== null && count($existingTuple) === count($selectFieldSpecs)) {
                    $reservedSelectTuples[] = $existingTuple;
                }
            }
        }

        foreach ($activeVariants as $variant) {
            $plan = &$plans[$variant->id];

            foreach ($nonSelectPlacements as $placement) {
                $binding = $placement->fieldBinding;
                $definition = $binding?->fieldDefinition;
                if ($binding === null || $definition === null) {
                    continue;
                }

                if ($this->hasStoredValue($this->variantFieldValue($variant, (string) $binding->id))) {
                    continue;
                }

                if (! $this->canProvideTestValue($definition, null)) {
                    $plan['unfillable']++;

                    continue;
                }

                $plan['values'][(string) $binding->id] = $this->testValueFor(
                    $definition->data_type,
                    $definition->validation_rules ?? null,
                    0,
                );
                $plan['fillable']++;
            }

            if ($selectFieldSpecs === []) {
                continue;
            }

            $existingTuple = $this->existingVariantSelectTuple($variant, $selectFieldSpecs);
            $missingBindingIds = [];

            foreach ($selectFieldSpecs as $spec) {
                if ($this->hasStoredValue($this->variantFieldValue($variant, $spec['binding_id']))) {
                    continue;
                }

                $missingBindingIds[] = $spec['binding_id'];
            }

            if ($missingBindingIds === []) {
                continue;
            }

            $chosenTuple = $this->firstAvailableVariantSelectTuple(
                $selectFieldSpecs,
                $existingTuple ?? [],
                $reservedSelectTuples,
            );

            if ($chosenTuple === null) {
                $plan['unfillable'] += count($missingBindingIds);

                continue;
            }

            foreach ($missingBindingIds as $bindingId) {
                $definition = $this->selectFieldDefinitionByBindingId($selectFieldSpecs, $bindingId);
                if ($definition === null) {
                    continue;
                }

                $plan['values'][$bindingId] = $this->selectTupleValueForDefinition(
                    $definition,
                    $chosenTuple[$bindingId],
                );
                $plan['fillable']++;
            }

            $reservedSelectTuples[] = $chosenTuple;
        }

        return $plans;
    }

    /**
     * @param  list<array{binding_id: string, definition: FieldDefinition, codes: list<string>}>  $selectFieldSpecs
     * @return array<string, string>|null
     */
    private function existingVariantSelectTuple(ProductVariant $variant, array $selectFieldSpecs): ?array
    {
        $tuple = [];

        foreach ($selectFieldSpecs as $spec) {
            $stored = $this->readVariantSelectStoredCode($variant, $spec['binding_id'], $spec['definition']);

            if ($stored === null) {
                return $tuple === [] ? null : $tuple;
            }

            $tuple[$spec['binding_id']] = $stored;
        }

        return $tuple;
    }

    /**
     * @param  list<array{binding_id: string, definition: FieldDefinition, codes: list<string>}>  $selectFieldSpecs
     * @param  array<string, string>  $partialTuple
     * @param  list<array<string, string>>  $reservedSelectTuples
     * @return array<string, string>|null
     */
    private function firstAvailableVariantSelectTuple(
        array $selectFieldSpecs,
        array $partialTuple,
        array $reservedSelectTuples,
    ): ?array {
        foreach ($this->cartesianSelectTuples($selectFieldSpecs) as $candidate) {
            if (! $this->selectTupleMatchesPartial($candidate, $partialTuple)) {
                continue;
            }

            if ($this->selectTupleIsReserved($candidate, $reservedSelectTuples)) {
                continue;
            }

            return $candidate;
        }

        return null;
    }

    /**
     * @param  list<array{binding_id: string, definition: FieldDefinition, codes: list<string>}>  $selectFieldSpecs
     * @return \Generator<int, array<string, string>>
     */
    private function cartesianSelectTuples(array $selectFieldSpecs): \Generator
    {
        if ($selectFieldSpecs === []) {
            return;
        }

        yield from $this->cartesianSelectTuplesFromIndex($selectFieldSpecs, 0, []);
    }

    /**
     * @param  list<array{binding_id: string, definition: FieldDefinition, codes: list<string>}>  $selectFieldSpecs
     * @param  array<string, string>  $prefix
     * @return \Generator<int, array<string, string>>
     */
    private function cartesianSelectTuplesFromIndex(array $selectFieldSpecs, int $index, array $prefix): \Generator
    {
        if (! isset($selectFieldSpecs[$index])) {
            yield $prefix;

            return;
        }

        $spec = $selectFieldSpecs[$index];

        foreach ($spec['codes'] as $code) {
            $next = $prefix;
            $next[$spec['binding_id']] = $code;

            yield from $this->cartesianSelectTuplesFromIndex($selectFieldSpecs, $index + 1, $next);
        }
    }

    /**
     * @param  array<string, string>  $candidate
     * @param  array<string, string>  $partialTuple
     */
    private function selectTupleMatchesPartial(array $candidate, array $partialTuple): bool
    {
        foreach ($partialTuple as $bindingId => $value) {
            if (($candidate[$bindingId] ?? null) !== $value) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array<string, string>  $candidate
     * @param  list<array<string, string>>  $reservedSelectTuples
     */
    private function selectTupleIsReserved(array $candidate, array $reservedSelectTuples): bool
    {
        foreach ($reservedSelectTuples as $reserved) {
            if ($reserved === $candidate) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<array{binding_id: string, definition: FieldDefinition, codes: list<string>}>  $selectFieldSpecs
     */
    private function selectFieldDefinitionByBindingId(array $selectFieldSpecs, string $bindingId): ?FieldDefinition
    {
        foreach ($selectFieldSpecs as $spec) {
            if ($spec['binding_id'] === $bindingId) {
                return $spec['definition'];
            }
        }

        return null;
    }

    private function selectTupleValueForDefinition(FieldDefinition $definition, string $code): mixed
    {
        if ($definition->data_type === AttributeDataType::MultiSelect) {
            return [$code];
        }

        return $code;
    }

    private function variantFieldValue(ProductVariant $variant, string $bindingId): ?VariantFieldValue
    {
        return VariantFieldValue::withoutWorkspaceScope()
            ->where('variant_id', $variant->id)
            ->where('field_binding_id', $bindingId)
            ->first();
    }

    private function readVariantSelectStoredCode(
        ProductVariant $variant,
        string $bindingId,
        FieldDefinition $definition,
    ): ?string {
        $existing = $this->variantFieldValue($variant, $bindingId);

        if (! $this->hasStoredValue($existing)) {
            return null;
        }

        if ($definition->data_type === AttributeDataType::MultiSelect) {
            $raw = $existing->value_jsonb;

            if (! is_array($raw) || $raw === []) {
                return null;
            }

            $first = $raw[0] ?? null;

            return is_string($first) && $first !== '' ? $first : null;
        }

        if (is_string($existing->value_text) && $existing->value_text !== '') {
            return $existing->value_text;
        }

        return null;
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
