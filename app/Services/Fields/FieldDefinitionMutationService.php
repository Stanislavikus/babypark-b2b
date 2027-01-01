<?php

namespace App\Services\Fields;

use App\Enums\AttributeDataType;
use App\Enums\AttributeScope;
use App\Enums\AttributeStatus;
use App\Enums\AttributeStorageType;
use App\Enums\FieldObjectType;
use App\Enums\FieldOrigin;
use App\Models\AttributeGroup;
use App\Models\FieldBinding;
use App\Models\FieldDefinition;
use App\Models\FieldMapping;
use App\Models\ProductFieldValue;
use App\Models\ProductType;
use App\Models\ProductTypeFieldPlacement;
use App\Models\ProductTypeGroupPlacement;
use App\Models\ProductVariantAxis;
use App\Models\User;
use App\Models\VariantFieldValue;
use App\Models\Workspace;
use App\Services\ProductStructure\ProductStructureMutationService;
use App\Services\Workspace\WorkspaceAuthorization;
use App\Support\Catalog\Exceptions\ProductVariantStructureException;
use App\Support\Fields\FieldDefinitionGovernance;
use App\Support\Fields\MeasureUnits;
use App\Support\Sync\Exceptions\FieldDefinitionReferencedByFieldMappingException;
use App\Support\Workspace\WorkspacePermissions;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class FieldDefinitionMutationService
{
    public function __construct(
        private readonly FieldDefinitionGovernance $governance,
        private readonly FieldDefinitionDuplicateGuard $duplicateGuard,
        private readonly WorkspaceAuthorization $workspaceAuthorization,
        private readonly ProductStructureMutationService $structureMutation,
    ) {}

    public function create(User $actor, Workspace $workspace, CreateFieldData $data): FieldDefinition
    {
        if (! in_array($data->dataType, $this->creatableDataTypes(), true)) {
            throw ValidationException::withMessages([
                'data_type' => 'Цей тип даних не підтримується для нових полів.',
            ]);
        }

        try {
            return DB::transaction(function () use ($actor, $workspace, $data): FieldDefinition {
                $lockedWorkspace = Workspace::query()->whereKey($workspace->id)->lockForUpdate()->firstOrFail();

                $this->governance->assertCreatableScope($actor, $lockedWorkspace, $data->scope);

                $workspaceId = $data->workspaceIdForScope((string) $lockedWorkspace->id);
                if ($data->scope === AttributeScope::WorkspaceCustom && $workspaceId !== (string) $lockedWorkspace->id) {
                    throw new AuthorizationException('This action is unauthorized.');
                }

                $this->duplicateGuard->assertCreateAllowed(
                    $lockedWorkspace,
                    $data->scope,
                    $data->code,
                    $data->localizedLabels,
                    $data->confirmDistinctField,
                );

                $this->assertUnitFits(new FieldDefinition(['code' => $data->code, 'localized_labels' => $data->localizedLabels, 'data_type' => $data->dataType]), $data->unit);

                $definition = FieldDefinition::withoutWorkspaceScope()->create([
                    'workspace_id' => $workspaceId,
                    'code' => $data->code,
                    'data_type' => $data->dataType,
                    'scope' => $data->scope,
                    'created_via' => $data->scope === AttributeScope::WorkspaceCustom ? FieldOrigin::Manual : null,
                    'localized_labels' => $data->localizedLabels,
                    'description' => null,
                    'validation_rules' => null,
                    'unit' => $data->unit,
                    'tolerance_percent' => $data->tolerancePercent,
                    'is_safety' => $data->isSafety,
                    'other_measures' => $data->otherMeasures ?: null,
                    'is_localizable' => false,
                    'is_multi_value' => false,
                    'status' => AttributeStatus::Active,
                ]);

                $bindings = [];
                foreach ($data->assignmentLevel->objectTypes() as $objectType) {
                    $bindings[] = $this->createBinding($definition, $workspaceId, $objectType, $data->fieldGroup);
                }

                if ($data->productTypeId !== null) {
                    $productType = ProductType::withoutWorkspaceScope()
                        ->where('workspace_id', $lockedWorkspace->id)
                        ->whereKey($data->productTypeId)
                        ->firstOrFail();
                    $this->placeBindingsOnProductType($actor, $lockedWorkspace, $productType, $bindings, $data->fieldGroup);
                }

                return $definition->fresh(['fieldBindings']);
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages([
                'code' => 'Поле з таким кодом уже створюють. Спробуйте інший код.',
            ]);
        }
    }

    /**
     * Numbers that are stored are not converted. When there are some, another unit needs the word of a person that they are
     * already in it: 12 kg must not become 12 g, and a bare 12 must not become 12 cm unseen.
     *
     * @param  list<string>|null  $otherMeasures
     */
    public function setMeasure(User $actor, Workspace $workspace, FieldDefinition $definition, ?string $unit, float $tolerancePercent, bool $isSafety, bool $isUnitConfirmed = false, ?array $otherMeasures = null, ?string $label = null): FieldDefinition
    {
        return DB::transaction(function () use ($actor, $workspace, $definition, $unit, $tolerancePercent, $isSafety, $isUnitConfirmed, $otherMeasures, $label): FieldDefinition {
            $definition = FieldDefinition::withoutWorkspaceScope()->whereKey($definition->id)->lockForUpdate()->firstOrFail();
            if (! $this->governance->canEdit($actor, $workspace, $definition)) {
                throw new AuthorizationException('This action is unauthorized.');
            }
            $before = $definition->measureUnit();
            $this->rename($definition, $label);
            $this->assertUnitFits($definition, $unit);
            $definition->fill(['unit' => $unit, 'tolerance_percent' => $tolerancePercent, 'is_safety' => $isSafety, 'other_measures' => $otherMeasures ?: null]);
            if ($definition->measureUnit() !== $before && ! $isUnitConfirmed && $this->filledCount($definition) > 0) {
                throw ValidationException::withMessages(['unit_confirmed' => __('field_measure.confirm_required')]);
            }
            $definition->save();

            return $definition;
        });
    }

    /** The code stays: values, mappings and names of products point at it. */
    private function rename(FieldDefinition $definition, ?string $label): void
    {
        $label = $label === null ? $definition->localizedLabel() : trim($label);
        if ($label === $definition->localizedLabel()) {
            return;
        }
        if ($label === '') {
            throw ValidationException::withMessages(['label' => __('field_card.name_required')]);
        }
        $this->duplicateGuard->assertNameFree($definition, $label);
        $definition->localized_labels = [...$definition->localized_labels ?? [], app()->getLocale() => $label];
    }

    /** A height has no kilograms, whoever sends them. */
    private function assertUnitFits(FieldDefinition $definition, ?string $unit): void
    {
        if ($definition->isNumeric() && ! $definition->allowsUnit($unit)) {
            throw ValidationException::withMessages(['unit' => __('field_measure.incompatible', ['unit' => MeasureUnits::has($unit) ? MeasureUnits::symbol($unit, app()->getLocale()) : $unit])]);
        }
    }

    /** How many products and variants have a number in this field. */
    public function filledCount(FieldDefinition $definition): int
    {
        $bindings = FieldBinding::withoutWorkspaceScope()->where('field_definition_id', $definition->id)->pluck('id');

        return ProductFieldValue::withoutWorkspaceScope()->whereIn('field_binding_id', $bindings)->whereNotNull('value_num')->count()
            + VariantFieldValue::withoutWorkspaceScope()->whereIn('field_binding_id', $bindings)->whereNotNull('value_num')->count();
    }

    /** Products of a company with any value in this field, their variants included. */
    public function productCount(FieldDefinition $definition, string $workspaceId): int
    {
        $bindings = FieldBinding::withoutWorkspaceScope()->where('field_definition_id', $definition->id)->pluck('id');
        $has = static fn ($query) => $query->where('workspace_id', $workspaceId)->whereIn('field_binding_id', $bindings)
            ->where(static fn ($query) => $query->whereNotNull('value_num')->orWhereNotNull('value_text')->orWhereNotNull('value_jsonb'));

        return $has(ProductFieldValue::withoutWorkspaceScope())->distinct()->pluck('product_id')
            ->concat($has(VariantFieldValue::withoutWorkspaceScope())->with('variant:id,product_id')->get()->map(static fn (VariantFieldValue $value) => $value->variant?->product_id))
            ->filter()->unique()->count();
    }

    public function archive(User $actor, Workspace $workspace, FieldDefinition $definition): void
    {
        DB::transaction(function () use ($actor, $workspace, $definition): void {
            $lockedWorkspace = Workspace::query()->whereKey($workspace->id)->lockForUpdate()->firstOrFail();
            $definition = FieldDefinition::withoutWorkspaceScope()->whereKey($definition->id)->lockForUpdate()->firstOrFail();

            if (! $this->governance->canArchive($actor, $lockedWorkspace, $definition)) {
                throw new AuthorizationException('This action is unauthorized.');
            }

            $bindingIds = FieldBinding::withoutWorkspaceScope()
                ->where('field_definition_id', $definition->id)
                ->pluck('id');

            if ($bindingIds->isNotEmpty()) {
                if (ProductVariantAxis::withoutWorkspaceScope()->whereIn('field_binding_id', $bindingIds)->exists()) {
                    throw ProductVariantStructureException::declaredAxisBlocksStructureChange();
                }

                if (FieldMapping::withoutWorkspaceScope()->whereIn('field_binding_id', $bindingIds)->exists()) {
                    throw FieldDefinitionReferencedByFieldMappingException::forDefinition($definition->id);
                }
            }

            $definition->update(['status' => AttributeStatus::Archived]);
        });
    }

    /**
     * @return list<AttributeDataType>
     */
    public function creatableDataTypes(): array
    {
        return [
            AttributeDataType::Text,
            AttributeDataType::LongText,
            AttributeDataType::Number,
            AttributeDataType::Decimal,
            AttributeDataType::Boolean,
            AttributeDataType::Date,
            AttributeDataType::Url,
        ];
    }

    private function createBinding(
        FieldDefinition $definition,
        ?string $workspaceId,
        FieldObjectType $objectType,
        string $fieldGroup,
    ): FieldBinding {
        $sortOrder = $this->nextSortOrder($workspaceId, $objectType, $definition->scope);

        return FieldBinding::withoutWorkspaceScope()->create([
            'workspace_id' => $workspaceId,
            'field_definition_id' => $definition->id,
            'object_type' => $objectType,
            'storage_type' => AttributeStorageType::Dynamic,
            'storage_path' => null,
            'field_group' => $fieldGroup,
            'is_required' => false,
            'is_filterable' => false,
            'is_sortable' => false,
            'visibility_settings' => [
                'admin' => true,
                'b2b' => false,
                'channels' => [],
            ],
            'sort_order' => $sortOrder,
            'status' => AttributeStatus::Active,
        ]);
    }

    private function nextSortOrder(?string $workspaceId, FieldObjectType $objectType, AttributeScope $scope): int
    {
        $query = FieldBinding::withoutWorkspaceScope()->where('object_type', $objectType);
        if ($workspaceId === null) {
            $query->whereNull('workspace_id');
        } else {
            $query->where('workspace_id', $workspaceId);
        }

        $max = (int) ($query->max('sort_order') ?? 0);

        if ($scope === AttributeScope::WorkspaceCustom && $max < 1000) {
            return 1000;
        }

        return $max + 1;
    }

    /**
     * @param  list<FieldBinding>  $bindings
     */
    private function placeBindingsOnProductType(
        User $actor,
        Workspace $workspace,
        ProductType $productType,
        array $bindings,
        string $fieldGroupCode,
    ): void {
        $platformOwnerStructureWrites = false;

        $group = AttributeGroup::withoutWorkspaceScope()
            ->where('workspace_id', $workspace->id)
            ->where('code', $fieldGroupCode)
            ->first();

        $structurePermitted = $this->workspaceAuthorization->allows(
            $actor,
            $workspace,
            WorkspacePermissions::MANAGE_PRODUCT_STRUCTURE,
        );

        if ($group === null) {
            if ($structurePermitted) {
                $group = $this->structureMutation->createAttributeGroup(
                    $actor,
                    $workspace,
                    $fieldGroupCode,
                    ['uk' => config('attribute_dictionary.groups.'.$fieldGroupCode, $fieldGroupCode)],
                );
            } elseif (FieldDefinitionGovernance::isPlatformOwner($actor)) {
                $group = AttributeGroup::withoutWorkspaceScope()->create([
                    'workspace_id' => $workspace->id,
                    'code' => $fieldGroupCode,
                    'localized_labels' => ['uk' => config('attribute_dictionary.groups.'.$fieldGroupCode, $fieldGroupCode)],
                    'status' => 'active',
                ]);
                $platformOwnerStructureWrites = true;
            } else {
                throw new AuthorizationException('This action is unauthorized.');
            }
        }

        $groupPlacement = ProductTypeGroupPlacement::withoutWorkspaceScope()
            ->where('workspace_id', $workspace->id)
            ->where('product_type_id', $productType->id)
            ->where('attribute_group_id', $group->id)
            ->first();

        if ($groupPlacement === null) {
            if ($structurePermitted) {
                $groupPlacement = $this->structureMutation->putGroupPlacement(
                    $actor,
                    $workspace,
                    $productType,
                    $group,
                    500,
                    false,
                    true,
                );
            } elseif (FieldDefinitionGovernance::isPlatformOwner($actor)) {
                $groupPlacement = ProductTypeGroupPlacement::withoutWorkspaceScope()->create([
                    'workspace_id' => $workspace->id,
                    'product_type_id' => $productType->id,
                    'attribute_group_id' => $group->id,
                    'sort_order' => 500,
                    'is_optional' => false,
                    'default_active' => true,
                ]);
                $platformOwnerStructureWrites = true;
            } else {
                throw new AuthorizationException('This action is unauthorized.');
            }
        }

        foreach ($bindings as $binding) {
            if ($structurePermitted) {
                $this->structureMutation->putFieldPlacement(
                    $actor,
                    $workspace,
                    $productType,
                    $groupPlacement,
                    $binding,
                    $binding->sort_order,
                    false,
                );

                continue;
            }

            if ($this->placeFieldBindingForPlatformOwner(
                $workspace,
                $productType,
                $groupPlacement,
                $binding,
            )) {
                $platformOwnerStructureWrites = true;
            }
        }

        if (
            ! $structurePermitted
            && FieldDefinitionGovernance::isPlatformOwner($actor)
            && $platformOwnerStructureWrites
        ) {
            ProductType::withoutWorkspaceScope()->whereKey($productType->id)->increment('structure_revision');
        }
    }

    private function placeFieldBindingForPlatformOwner(
        Workspace $workspace,
        ProductType $productType,
        ProductTypeGroupPlacement $groupPlacement,
        FieldBinding $binding,
    ): bool {
        $placement = ProductTypeFieldPlacement::withoutWorkspaceScope()
            ->where('product_type_id', $productType->id)
            ->where('field_binding_id', $binding->id)
            ->first() ?? new ProductTypeFieldPlacement;

        $placement->fill([
            'workspace_id' => $workspace->id,
            'product_type_id' => $productType->id,
            'product_type_group_placement_id' => $groupPlacement->id,
            'field_binding_id' => $binding->id,
            'sort_order' => $binding->sort_order,
            'required_for_completeness' => false,
        ]);

        if (! $placement->exists || $placement->isDirty()) {
            $placement->save();

            return true;
        }

        return false;
    }
}
