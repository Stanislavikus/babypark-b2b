<?php

namespace App\Services\Catalog;

use App\Enums\AttributeDataType;
use App\Enums\FieldObjectType;
use App\Models\AdobeProductAttributeSet;
use App\Models\ConnectorAccount;
use App\Models\FieldDefinition;
use App\Models\Product;
use App\Models\ProductFieldValue;
use App\Models\ProductType;
use App\Models\ProductTypeFieldPlacement;
use App\Models\ProductVariant;
use App\Services\Catalog\Exceptions\MagentoTestAttributeFillException;
use App\Services\Fields\GovernedDynamicFieldValueWriter;
use App\Services\Sync\AdobeProductClassificationReadService;
use Illuminate\Support\Facades\DB;

final class MagentoTestAttributeFillService
{
    public function __construct(
        private readonly AdobeProductClassificationReadService $classificationReadService,
        private readonly GovernedDynamicFieldValueWriter $fieldValueWriter,
    ) {}

    /**
     * @return array{products_found:int,products_changed:int,products_skipped:int,fields_filled:int,fields_unfillable:int}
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

            $candidates = Product::withoutWorkspaceScope()
                ->where('workspace_id', $account->workspace_id)
                ->whereHas('variants', fn ($query) => $query
                    ->where('is_active', true)
                    ->where('sku', 'like', $skuPrefix.'%'))
                ->with(['variants' => fn ($query) => $query->where('is_active', true)])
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

                $variant = $product->variants->first(static fn (ProductVariant $variant): bool => str_starts_with((string) $variant->sku, $skuPrefix));
                if (! $variant instanceof ProductVariant) {
                    continue;
                }

                $productsFound++;

                if ($productType === null) {
                    $productsSkipped++;

                    continue;
                }

                $requiredPlacements = ProductTypeFieldPlacement::withoutWorkspaceScope()
                    ->where('product_type_id', $productType->id)
                    ->where('required_for_completeness', true)
                    ->with('fieldBinding.fieldDefinition')
                    ->get()
                    ->filter(static fn (ProductTypeFieldPlacement $placement): bool => $placement->fieldBinding?->object_type === FieldObjectType::Product);

                $fillable = 0;
                $unfillableForProduct = 0;

                foreach ($requiredPlacements as $placement) {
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

                    if (! $this->canProvideTestValue($definition)) {
                        $unfillableForProduct++;

                        continue;
                    }

                    $fillable++;
                }

                $fieldsUnfillable += $unfillableForProduct;

                if ($fillable === 0) {
                    $productsSkipped++;

                    continue;
                }

                if (! $apply) {
                    $productsChanged++;
                    $fieldsFilled += $fillable;

                    continue;
                }

                DB::transaction(function () use ($product, $productType, $requiredPlacements, &$fieldsFilled, &$productsChanged): void {
                    if ((string) $product->product_type_id !== (string) $productType->id) {
                        $product->product_type_id = $productType->id;
                        $product->save();
                    }

                    foreach ($requiredPlacements as $placement) {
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

                        if (! $this->canProvideTestValue($definition)) {
                            continue;
                        }

                        $value = $this->testValueFor($definition->data_type, $definition->validation_rules ?? null);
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
                    }

                    $productsChanged++;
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
        ];
    }

    private function canProvideTestValue(FieldDefinition $definition): bool
    {
        if (! in_array($definition->data_type, [AttributeDataType::Select, AttributeDataType::MultiSelect], true)) {
            return true;
        }

        return $this->firstOptionCode($definition->validation_rules ?? null) !== null;
    }

    /**
     * @param  array<string, mixed>|null  $validationRules
     */
    private function testValueFor(AttributeDataType $dataType, ?array $validationRules): mixed
    {
        return match ($dataType) {
            AttributeDataType::LongText => 'Тестове значення',
            AttributeDataType::Number => 1,
            AttributeDataType::Decimal => '1.5',
            AttributeDataType::Boolean => true,
            AttributeDataType::Date => now()->toDateString(),
            AttributeDataType::Select => $this->firstOptionCode($validationRules),
            AttributeDataType::MultiSelect => [$this->firstOptionCode($validationRules)],
            default => 'Тест',
        };
    }

    private function hasStoredValue(?ProductFieldValue $existing): bool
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
     */
    private function firstOptionCode(?array $validationRules): ?string
    {
        $options = $validationRules['options'] ?? null;
        if (! is_array($options) || $options === []) {
            return null;
        }

        $first = $options[0] ?? null;
        if (is_array($first) && isset($first['code']) && is_string($first['code']) && $first['code'] !== '') {
            return $first['code'];
        }

        return null;
    }
}
