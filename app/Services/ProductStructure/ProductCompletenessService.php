<?php

namespace App\Services\ProductStructure;

use App\Enums\AttributeStatus;
use App\Enums\AttributeStorageType;
use App\Enums\FieldObjectType;
use App\Models\FieldBinding;
use App\Models\FieldDefinition;
use App\Models\Product;
use App\Models\ProductActiveOptionalGroup;
use App\Models\ProductFieldValue;
use App\Models\ProductType;
use App\Models\ProductTypeGroupPlacement;
use App\Models\ProductVariant;
use App\Models\VariantFieldValue;
use App\Services\Fields\GovernedDynamicFieldValueWriter;
use App\Services\Localization\ContentLocaleResolver;
use App\Support\ProductStructure\ProductCompletenessGroupProjection;
use App\Support\ProductStructure\ProductCompletenessProjection;
use Illuminate\Support\Collection;

final class ProductCompletenessService
{
    public function __construct(
        private readonly GovernedDynamicFieldValueWriter $dynamicValueWriter,
        private readonly ProductStructureStoredValueReader $storedValueReader,
        private readonly ContentLocaleResolver $contentLocales,
        private readonly NoCharacteristics $none,
    ) {}

    /**
     * @param  ?string  $locale  CONTENT locale whose localized values count as filled; null = the
     *                           workspace's primary content locale (never the interface language)
     */
    public function project(Product $product, ?string $locale = null): ProductCompletenessProjection
    {
        $locale ??= $this->contentLocales->primary((string) $product->workspace_id);
        $product = Product::withoutWorkspaceScope()
            ->whereKey($product->id)
            ->where('workspace_id', $product->workspace_id)
            ->firstOrFail();
        $type = ProductType::withoutWorkspaceScope()
            ->where('workspace_id', $product->workspace_id)
            ->whereKey($product->product_type_id)
            ->firstOrFail();

        $groups = $this->loadGroupPlacements((string) $product->workspace_id, [(string) $type->id])
            ->get((string) $type->id, collect());

        $overrideStates = ProductActiveOptionalGroup::withoutWorkspaceScope()
            ->where('workspace_id', $product->workspace_id)
            ->where('product_id', $product->id)
            ->whereIn('product_type_group_placement_id', $groups->pluck('id'))
            ->pluck('is_active', 'product_type_group_placement_id');
        $activeVariants = ProductVariant::withoutWorkspaceScope()
            ->where('workspace_id', $product->workspace_id)
            ->where('product_id', $product->id)
            ->where('is_active', true)
            ->orderBy('id')
            ->get();

        [$dynamicProductBindingIds, $dynamicVariantBindingIds] = $this->requiredDynamicBindingIds(
            $groups,
            $product,
            $overrideStates->all(),
        );

        $productSlots = ProductFieldValue::withoutWorkspaceScope()
            ->where('workspace_id', $product->workspace_id)
            ->where('product_id', $product->id)
            ->whereIn('field_binding_id', $dynamicProductBindingIds)
            ->get()
            ->keyBy('field_binding_id');

        $variantSlots = VariantFieldValue::withoutWorkspaceScope()
            ->where('workspace_id', $product->workspace_id)
            ->whereIn('variant_id', $activeVariants->pluck('id'))
            ->whereIn('field_binding_id', $dynamicVariantBindingIds)
            ->get()
            ->keyBy(fn (VariantFieldValue $slot): string => $slot->variant_id.':'.$slot->field_binding_id);

        return $this->buildProjection(
            $this->none->codes((string) $product->workspace_id),
            $this->none->notApplicable((string) $product->workspace_id, [(int) $product->id])[(int) $product->id] ?? [],
            $product,
            $type,
            $groups,
            $overrideStates,
            $activeVariants,
            $productSlots,
            $variantSlots,
            $locale,
        );
    }

    /**
     * @param  iterable<int, Product>  $products
     * @return array<int, ProductCompletenessProjection>
     */
    public function projectMany(iterable $products, ?string $locale = null): array
    {
        $collection = collect($products)->values();

        if ($collection->isEmpty()) {
            return [];
        }

        $workspaceIds = $collection->pluck('workspace_id')->unique()->values();
        if ($workspaceIds->count() !== 1) {
            throw new \InvalidArgumentException('Completeness projections can only be batched within one workspace.');
        }

        $workspaceId = (string) $workspaceIds->first();
        $locale ??= $this->contentLocales->primary($workspaceId);
        $productIds = $collection->pluck('id')->map(fn ($id): int => (int) $id)->all();
        $typeIds = $collection->pluck('product_type_id')->filter()->map(fn ($id): string => (string) $id)->unique()->values()->all();

        $types = ProductType::withoutWorkspaceScope()
            ->where('workspace_id', $workspaceId)
            ->whereIn('id', $typeIds)
            ->get()
            ->keyBy('id');

        $groupsByTypeId = $this->loadGroupPlacements($workspaceId, $typeIds);
        $groupPlacementIds = $groupsByTypeId->flatMap(fn (Collection $groups) => $groups->pluck('id'))->values();

        $overridesByProductId = ProductActiveOptionalGroup::withoutWorkspaceScope()
            ->where('workspace_id', $workspaceId)
            ->whereIn('product_id', $productIds)
            ->when($groupPlacementIds->isNotEmpty(), fn ($query) => $query->whereIn('product_type_group_placement_id', $groupPlacementIds))
            ->get()
            ->groupBy('product_id');

        $variantsByProductId = ProductVariant::withoutWorkspaceScope()
            ->where('workspace_id', $workspaceId)
            ->whereIn('product_id', $productIds)
            ->where('is_active', true)
            ->orderBy('id')
            ->get()
            ->groupBy('product_id');

        $variantIds = $variantsByProductId->flatMap(fn (Collection $variants) => $variants->pluck('id'))->values();

        $productSlotsByProductId = ProductFieldValue::withoutWorkspaceScope()
            ->where('workspace_id', $workspaceId)
            ->whereIn('product_id', $productIds)
            ->get()
            ->groupBy('product_id')
            ->map(fn (Collection $rows) => $rows->keyBy('field_binding_id'));

        $variantSlots = $variantIds->isEmpty()
            ? collect()
            : VariantFieldValue::withoutWorkspaceScope()
                ->where('workspace_id', $workspaceId)
                ->whereIn('variant_id', $variantIds)
                ->get()
                ->keyBy(fn (VariantFieldValue $slot): string => $slot->variant_id.':'.$slot->field_binding_id);

        $none = $this->none->codes($workspaceId);
        $notApplicable = $this->none->notApplicable($workspaceId, $productIds);
        $projections = [];
        foreach ($collection as $product) {
            $type = $types->get((string) $product->product_type_id);
            if (! $type instanceof ProductType) {
                throw new \RuntimeException('Product type missing for completeness projection.');
            }

            $groups = $groupsByTypeId->get((string) $type->id, collect());
            $overrideStates = ($overridesByProductId->get($product->id) ?? collect())
                ->pluck('is_active', 'product_type_group_placement_id');
            $activeVariants = $variantsByProductId->get($product->id, collect());
            $productSlots = $productSlotsByProductId->get($product->id, collect());

            $projections[(int) $product->id] = $this->buildProjection(
                $none,
                $notApplicable[(int) $product->id] ?? [],
                $product,
                $type,
                $groups,
                $overrideStates,
                $activeVariants,
                $productSlots,
                $variantSlots,
                $locale,
            );
        }

        return $projections;
    }

    /**
     * @param  array<string, true>  $none  codes of fields nobody has to fill
     * @param  array<string, true>  $notApplicable  ids of field definitions that make no sense for this product
     * @param  Collection<int, ProductTypeGroupPlacement>  $groups
     * @param  Collection<int, mixed>  $overrideStates
     * @param  Collection<string|int, ProductFieldValue>  $productSlots
     * @param  Collection<string, VariantFieldValue>  $variantSlots
     */
    private function buildProjection(
        array $none,
        array $notApplicable,
        Product $product,
        ProductType $type,
        Collection $groups,
        Collection $overrideStates,
        Collection $activeVariants,
        Collection $productSlots,
        Collection $variantSlots,
        string $locale,
    ): ProductCompletenessProjection {
        $groupProjections = [];
        $missingProductBindingIds = [];
        $missingVariantCells = [];
        $activeOptionalGroupPlacementIds = [];
        $inactiveOptionalGroupPlacementIds = [];
        $totalRequired = 0;
        $totalFilled = 0;

        foreach ($groups as $group) {
            if ($group->attributeGroup?->status !== 'active') {
                continue;
            }

            $isActive = $this->groupIsActive($group, $overrideStates->all());
            if ($group->is_optional) {
                if ($isActive) {
                    $activeOptionalGroupPlacementIds[] = (string) $group->id;
                } else {
                    $inactiveOptionalGroupPlacementIds[] = (string) $group->id;
                }
            }

            $groupRequired = 0;
            $groupFilled = 0;
            $groupMissingProduct = [];
            $groupMissingVariants = [];

            if ($isActive) {
                foreach ($group->fieldPlacements as $placement) {
                    if (! $placement->required_for_completeness) {
                        continue;
                    }

                    $binding = $placement->fieldBinding;
                    $definition = $binding?->fieldDefinition;
                    if (! $binding instanceof FieldBinding
                        || ! $definition instanceof FieldDefinition
                        || ! $this->bindingDefinitionIsEligible((string) $product->workspace_id, $binding, $definition)
                        || isset($none[$definition->code]) || isset($notApplicable[(string) $definition->id])) {
                        continue;
                    }

                    if ($binding->object_type === FieldObjectType::Product) {
                        $groupRequired++;
                        if ($this->productBindingIsComplete($product, $binding, $definition, $productSlots->get($binding->id), $locale)) {
                            $groupFilled++;
                        } else {
                            $groupMissingProduct[] = (string) $binding->id;
                        }
                    }
                    if ($binding->object_type === FieldObjectType::ProductVariant && $activeVariants->isNotEmpty()) {
                        $groupRequired++;
                        $variantRequirementComplete = true;

                        foreach ($activeVariants as $variant) {
                            $slot = $variantSlots->get($variant->id.':'.$binding->id);
                            if ($this->variantBindingIsComplete($variant, $binding, $definition, $slot, $locale)) {
                                continue;
                            }

                            $variantRequirementComplete = false;
                            $groupMissingVariants[] = [
                                'variant_id' => (int) $variant->id,
                                'field_binding_id' => (string) $binding->id,
                            ];
                        }

                        if ($variantRequirementComplete) {
                            $groupFilled++;
                        }
                    }
                }
            }

            $totalRequired += $groupRequired;
            $totalFilled += $groupFilled;
            array_push($missingProductBindingIds, ...$groupMissingProduct);
            array_push($missingVariantCells, ...$groupMissingVariants);

            $groupProjections[] = new ProductCompletenessGroupProjection(
                groupPlacementId: (string) $group->id,
                attributeGroupId: (string) $group->attribute_group_id,
                isOptional: (bool) $group->is_optional,
                isActive: $isActive,
                requiredCount: $groupRequired,
                filledCount: $groupFilled,
                percentage: $this->percentage($groupFilled, $groupRequired),
                missingProductBindingIds: $groupMissingProduct,
                missingVariantCells: $groupMissingVariants,
            );
        }

        return new ProductCompletenessProjection(
            workspaceId: (string) $product->workspace_id,
            productId: (int) $product->id,
            productTypeId: (string) $type->id,
            structureRevision: (int) $type->structure_revision,
            locale: $locale,
            requiredCount: $totalRequired,
            filledCount: $totalFilled,
            percentage: $this->percentage($totalFilled, $totalRequired),
            groups: $groupProjections,
            missingProductBindingIds: array_values(array_unique($missingProductBindingIds)),
            missingVariantCells: $missingVariantCells,
            activeOptionalGroupPlacementIds: $activeOptionalGroupPlacementIds,
            inactiveOptionalGroupPlacementIds: $inactiveOptionalGroupPlacementIds,
        );
    }

    /**
     * @param  list<string>  $typeIds
     * @return Collection<string, Collection<int, ProductTypeGroupPlacement>>
     */
    private function loadGroupPlacements(string $workspaceId, array $typeIds): Collection
    {
        if ($typeIds === []) {
            return collect();
        }

        return ProductTypeGroupPlacement::withoutWorkspaceScope()
            ->where('workspace_id', $workspaceId)
            ->whereIn('product_type_id', $typeIds)
            ->with([
                'attributeGroup' => fn ($query) => $query->withoutGlobalScopes(),
                'fieldPlacements' => fn ($query) => $query->withoutGlobalScopes()->orderBy('sort_order')->orderBy('id'),
                'fieldPlacements.fieldBinding' => fn ($query) => $query->withoutGlobalScopes(),
                'fieldPlacements.fieldBinding.fieldDefinition' => fn ($query) => $query->withoutGlobalScopes(),
            ])
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get()
            ->groupBy(fn (ProductTypeGroupPlacement $group): string => (string) $group->product_type_id);
    }

    /**
     * @param  Collection<int, ProductTypeGroupPlacement>  $groups
     * @param  array<string, mixed>  $overrideStateMap
     * @return array{0: Collection<int, mixed>, 1: Collection<int, mixed>}
     */
    private function requiredDynamicBindingIds(Collection $groups, Product $product, array $overrideStateMap): array
    {
        $requiredPlacements = $groups
            ->filter(fn (ProductTypeGroupPlacement $group): bool => $group->attributeGroup?->status === 'active'
                && $this->groupIsActive($group, $overrideStateMap))
            ->flatMap(fn (ProductTypeGroupPlacement $group) => $group->fieldPlacements)
            ->filter(fn ($placement): bool => (bool) $placement->required_for_completeness)
            ->filter(function ($placement) use ($product): bool {
                $binding = $placement->fieldBinding;
                $definition = $binding?->fieldDefinition;

                return $binding instanceof FieldBinding
                    && $definition instanceof FieldDefinition
                    && $this->bindingDefinitionIsEligible((string) $product->workspace_id, $binding, $definition);
            });

        $dynamicProductBindingIds = $requiredPlacements
            ->filter(fn ($placement): bool => $placement->fieldBinding->object_type === FieldObjectType::Product
                && $placement->fieldBinding->storage_type === AttributeStorageType::Dynamic)
            ->pluck('field_binding_id')->unique()->values();

        $dynamicVariantBindingIds = $requiredPlacements
            ->filter(fn ($placement): bool => $placement->fieldBinding->object_type === FieldObjectType::ProductVariant
                && $placement->fieldBinding->storage_type === AttributeStorageType::Dynamic)
            ->pluck('field_binding_id')->unique()->values();

        return [$dynamicProductBindingIds, $dynamicVariantBindingIds];
    }

    private function bindingDefinitionIsEligible(
        string $workspaceId,
        FieldBinding $binding,
        FieldDefinition $definition,
    ): bool {
        if ($binding->workspace_id !== null && (string) $binding->workspace_id !== $workspaceId) {
            return false;
        }

        if (($definition->workspace_id ?? null) !== ($binding->workspace_id ?? null)) {
            return false;
        }

        return $binding->status === AttributeStatus::Active
            && $definition->status === AttributeStatus::Active;
    }

    /** @param array<string, mixed> $overrides */
    private function groupIsActive(ProductTypeGroupPlacement $group, array $overrides): bool
    {
        if (! $group->is_optional) {
            return true;
        }

        if (array_key_exists((string) $group->id, $overrides)) {
            return (bool) $overrides[(string) $group->id];
        }

        return (bool) $group->default_active;
    }

    private function productBindingIsComplete(
        Product $product,
        FieldBinding $binding,
        FieldDefinition $definition,
        mixed $slot,
        string $locale,
    ): bool {
        return $this->bindingIsComplete($product, $binding, $definition, $slot, $locale);
    }

    private function variantBindingIsComplete(
        ProductVariant $variant,
        FieldBinding $binding,
        FieldDefinition $definition,
        mixed $slot,
        string $locale,
    ): bool {
        return $this->bindingIsComplete($variant, $binding, $definition, $slot, $locale);
    }

    private function bindingIsComplete(
        Product|ProductVariant $target,
        FieldBinding $binding,
        FieldDefinition $definition,
        mixed $slot,
        string $locale,
    ): bool {
        if ($binding->storage_type === AttributeStorageType::Dynamic) {
            return $this->dynamicValueWriter->storedSlotIsValid(
                $definition,
                $slot,
                $definition->is_localizable ? $locale : null,
            );
        }

        return $this->storedValueReader->isComplete($target, $binding, $definition);
    }

    private function percentage(int $filled, int $required): int
    {
        if ($required === 0) {
            return 100;
        }

        return (int) round(($filled / $required) * 100);
    }
}
