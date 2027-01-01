<?php

namespace App\Services\Connectors;

use App\Enums\AttributeDataType;
use App\Enums\AttributeScope;
use App\Enums\AttributeStatus;
use App\Enums\AttributeStorageType;
use App\Enums\FieldObjectType;
use App\Enums\FieldOrigin;
use App\Enums\SyncDataDomain;
use App\Models\AdobeProductAttributeGroup;
use App\Models\AdobeProductAttributeLineage;
use App\Models\AdobeProductAttributeOptionLineage;
use App\Models\AdobeProductAttributeSet;
use App\Models\AdobeProductAttributeSetMembership;
use App\Models\AttributeGroup;
use App\Models\ConnectorAccount;
use App\Models\ConnectorSchemaFieldClassification;
use App\Models\ConnectorSchemaSnapshotField;
use App\Models\FieldBinding;
use App\Models\FieldDefinition;
use App\Models\FieldMapping;
use App\Models\FieldOptionMapping;
use App\Models\ProductType;
use App\Models\ProductTypeFieldPlacement;
use App\Models\ProductTypeGroupPlacement;
use App\Models\ProductVariantAxis;
use App\Models\SyncConfiguration;
use App\Services\ProductStructure\ProductTypeByCategory;
use App\Services\Sync\FieldMappingMutationService;
use App\Services\Sync\FieldOptionMappingMutationService;
use App\Support\Connectors\AdobePaaS\AdobeMagentoAttributeSetMaterializationPolicy;
use App\Support\Connectors\AdobePaaS\AdobeProductAttributeSetMaterializationResult;
use App\Support\Connectors\AdobePaaS\AdobeProductShippingWeightResolver;
use App\Support\Sync\Exceptions\FieldMappingConflictException;
use Illuminate\Support\Facades\DB;

final class AdobeProductAttributeSetFieldMaterializer
{
    public function __construct(
        private readonly AuthoritativeConnectorSchemaSnapshotResolver $snapshotResolver,
        private readonly ConnectorDiscoverySourceResolver $sourceResolver,
        private readonly AdobeMagentoAttributeSetMaterializationPolicy $policy,
        private readonly FieldMappingMutationService $fieldMappingMutationService,
        private readonly FieldOptionMappingMutationService $optionMappingMutationService,
        private readonly ProductTypeByCategory $types,
    ) {}

    /**
     * What a connected set already has: the fields of its type and the options of all fields made from attributes.
     *
     * @return array{bindings: array<string, true>, options: array<string, array<string, true>>} options by field definition
     */
    public function known(string $adobeProductAttributeSetId): array
    {
        $set = AdobeProductAttributeSet::withoutWorkspaceScope()->findOrFail($adobeProductAttributeSetId);
        $bindings = ProductTypeFieldPlacement::withoutWorkspaceScope()->where('product_type_id', $set->product_type_id)->pluck('field_binding_id');
        $options = FieldDefinition::withoutWorkspaceScope()->where('workspace_id', $set->workspace_id)
            ->whereIn('data_type', [AttributeDataType::Select, AttributeDataType::MultiSelect])->get(['id', 'validation_rules'])
            ->mapWithKeys(static fn (FieldDefinition $definition): array => [(string) $definition->id => array_fill_keys(array_column($definition->validation_rules['options'] ?? [], 'code'), true)])
            ->all();

        return ['bindings' => array_fill_keys($bindings->map(strval(...))->all(), true), 'options' => $options];
    }

    /**
     * @param  array{bindings: array<string, true>, options: array<string, array<string, true>>}|null  $known  given when the platform
     *                                                                                                         works by itself: only what is new is added, nothing a person may have corrected is replaced
     */
    public function materialize(
        ConnectorAccount $account,
        SyncConfiguration $configuration,
        string $adobeProductAttributeSetId,
        bool $dryRun = false,
        ?array $known = null,
    ): AdobeProductAttributeSetMaterializationResult {
        $snapshot = $this->snapshotResolver->resolveSnapshot($account);
        if ($snapshot === null) {
            throw new \RuntimeException('Authoritative connector schema snapshot is unavailable.');
        }
        if ($configuration->workspace_id !== $account->workspace_id
            || $configuration->connector_account_id !== $account->id
            || $configuration->data_domain !== SyncDataDomain::Products) {
            throw new \InvalidArgumentException('Adobe attribute set materialization requires a Products sync configuration for the same account.');
        }

        $attributeSet = AdobeProductAttributeSet::withoutWorkspaceScope()
            ->where('workspace_id', $account->workspace_id)
            ->where('connector_account_id', $account->id)
            ->whereKey($adobeProductAttributeSetId)
            ->whereNull('missing_since')
            ->firstOrFail();

        if ($dryRun) {
            $context = $this->buildMaterializationContext($account, $configuration, $attributeSet, $snapshot->id, persist: false);

            return $this->toResult($context);
        }

        return DB::transaction(function () use ($account, $configuration, $attributeSet, $snapshot, $known): AdobeProductAttributeSetMaterializationResult {
            $context = $this->buildMaterializationContext($account, $configuration, $attributeSet, $snapshot->id, persist: true, known: $known);
            $result = $this->toResult($context);

            foreach ($context['mapping_targets'] as $target) {
                $isKnown = isset($known['bindings'][$target['field_binding_id']]);
                try {
                    $existing = FieldMapping::withoutWorkspaceScope()
                        ->where('sync_configuration_id', $configuration->id)
                        ->where('field_binding_id', $target['field_binding_id'])
                        ->where('adobe_product_attribute_set_id', $attributeSet->id)
                        ->first();

                    // A link a person has removed or pointed at another attribute is theirs.
                    if ($isKnown && (string) $existing?->external_field_key !== $target['external_field_key']) {
                        continue;
                    }

                    if ($existing === null) {
                        $this->fieldMappingMutationService->confirm(
                            $account,
                            $configuration->id,
                            $target['field_binding_id'],
                            $target['external_field_key'],
                            $attributeSet->id,
                        );
                    } elseif ((string) $existing->external_field_key !== $target['external_field_key']) {
                        $this->fieldMappingMutationService->replace(
                            $account,
                            $configuration->id,
                            $target['field_binding_id'],
                            (string) $existing->external_field_key,
                            newExternalFieldKey: $target['external_field_key'],
                            adobeProductAttributeSetId: $attributeSet->id,
                        );
                    }

                    if ($isKnown) {
                        $target['option_pairs'] = $this->withNewPairs($existing, $target['option_pairs'], $known['options']);
                    }

                    if ($target['option_pairs'] !== [] && ! $this->hasPairs($configuration, $attributeSet, $target)) {
                        $mapping = FieldMapping::withoutWorkspaceScope()
                            ->where('sync_configuration_id', $configuration->id)
                            ->where('field_binding_id', $target['field_binding_id'])
                            ->where('adobe_product_attribute_set_id', $attributeSet->id)
                            ->where('external_field_key', $target['external_field_key'])
                            ->firstOrFail();

                        $this->optionMappingMutationService->replaceAuthoritativeSet(
                            $account,
                            $configuration->id,
                            $mapping->id,
                            $target['option_pairs'],
                        );
                    }
                } catch (FieldMappingConflictException) {
                    continue;
                }
            }

            $this->types->assignForSets((string) $account->workspace_id, [(string) $attributeSet->id]);

            return $result;
        }, 3);
    }

    /**
     * The stored pairs with those of options that have appeared in the store since.
     *
     * @param  list<array{internal_option_key: string, external_option_value: string}>  $pairs
     * @param  array<string, array<string, true>>  $knownOptions  by field definition
     * @return list<array{internal_option_key: string, external_option_value: string}>
     */
    private function withNewPairs(FieldMapping $mapping, array $pairs, array $knownOptions): array
    {
        $stored = FieldOptionMapping::withoutWorkspaceScope()->where('field_mapping_id', $mapping->id)->get(['internal_option_key', 'external_option_value'])
            ->map(static fn (FieldOptionMapping $pair): array => ['internal_option_key' => (string) $pair->internal_option_key, 'external_option_value' => (string) $pair->external_option_value])->all();
        $definition = (string) FieldBinding::withoutWorkspaceScope()->whereKey($mapping->field_binding_id)->value('field_definition_id');
        $skip = ($knownOptions[$definition] ?? []) + array_fill_keys(array_column($stored, 'internal_option_key'), true);

        return [...$stored, ...array_values(array_filter($pairs, static fn (array $pair): bool => ! isset($skip[$pair['internal_option_key']])))];
    }

    /** @param array{field_binding_id: string, external_field_key: string, option_pairs: list<array{internal_option_key: string, external_option_value: string}>} $target */
    private function hasPairs(SyncConfiguration $configuration, AdobeProductAttributeSet $attributeSet, array $target): bool
    {
        $stored = FieldOptionMapping::withoutWorkspaceScope()
            ->whereIn('field_mapping_id', FieldMapping::withoutWorkspaceScope()->select('id')
                ->where('sync_configuration_id', $configuration->id)
                ->where('field_binding_id', $target['field_binding_id'])
                ->where('adobe_product_attribute_set_id', $attributeSet->id)
                ->where('external_field_key', $target['external_field_key']))
            ->pluck('external_option_value', 'internal_option_key')->map(strval(...))->all();

        // The order does not matter, the pairs do.
        return $stored == array_column($target['option_pairs'], 'external_option_value', 'internal_option_key');
    }

    /**
     * @return array<string, mixed>
     */
    private function buildMaterializationContext(
        ConnectorAccount $account,
        SyncConfiguration $configuration,
        AdobeProductAttributeSet $attributeSet,
        string $snapshotId,
        bool $persist,
        ?array $known = null,
    ): array {
        $source = $this->sourceResolver->resolve($account);
        $scope = [
            'workspace_id' => $account->workspace_id,
            'connector_account_id' => $account->id,
            'connector_schema_source_id' => $source->id,
        ];

        $memberships = AdobeProductAttributeSetMembership::withoutWorkspaceScope()
            ->where($scope)
            ->where('adobe_product_attribute_set_id', $attributeSet->id)
            ->whereNull('missing_since')
            ->get();

        $lineageIds = $memberships->pluck('adobe_product_attribute_lineage_id')->all();
        $lineages = AdobeProductAttributeLineage::withoutWorkspaceScope()
            ->where($scope)
            ->whereIn('id', $lineageIds)
            ->whereNull('missing_since')
            ->get()
            ->keyBy('id');

        $classifications = ConnectorSchemaFieldClassification::withoutWorkspaceScope()
            ->where($scope)
            ->with('latestSnapshotField')
            ->get()
            ->keyBy('external_field_key');

        $mappingTargets = [];
        $skipReasonCounts = [];
        $unsupportedFrontendCounts = [];
        $definitionsCreated = $definitionsExisting = 0;
        $bindingsCreated = $bindingsExisting = 0;
        $mappingsCreated = $mappingsExisting = 0;
        $optionMappingsCreated = 0;
        $placementsCreated = 0;
        $productTypesCreated = 0;

        $bindingsForPlacement = [];

        foreach ($memberships as $membership) {
            $lineage = $lineages->get($membership->adobe_product_attribute_lineage_id);
            if (! $lineage instanceof AdobeProductAttributeLineage) {
                $this->bump($skipReasonCounts, 'lineage_missing');

                continue;
            }

            $externalFieldKey = (string) $lineage->last_external_field_key;
            $classification = $classifications->get($externalFieldKey);
            $field = $classification?->latestSnapshotField;

            if ($field === null || (string) $field->snapshot_id !== $snapshotId) {
                $this->bump($skipReasonCounts, 'missing_snapshot_metadata');

                continue;
            }

            if ($this->policy->isSystemOrExcludedAttribute($externalFieldKey)) {
                $this->bump($skipReasonCounts, 'system_or_reserved');

                continue;
            }

            $canonicalCode = $this->policy->resolvePlatformFieldCode($account->workspace_id, $externalFieldKey, $configuration);
            if ($canonicalCode !== null) {
                $binding = $this->findCanonicalBinding($account->workspace_id, $canonicalCode);
                if ($binding instanceof FieldBinding) {
                    $bindingsForPlacement[$binding->id] = [
                        'binding' => $binding,
                        'required' => (bool) $field->is_required,
                        'sort_order' => $field->sort_order ?? 1000,
                    ];

                    $existingMapping = FieldMapping::withoutWorkspaceScope()
                        ->where('sync_configuration_id', $configuration->id)
                        ->where('field_binding_id', $binding->id)
                        ->where('adobe_product_attribute_set_id', $attributeSet->id)
                        ->first();

                    if ($existingMapping !== null) {
                        $mappingsExisting++;

                        continue;
                    }

                    $mappingSkipReason = $this->setScopedMappingSkipReason(
                        $configuration,
                        $attributeSet->id,
                        $binding->id,
                        $externalFieldKey,
                    );

                    if ($mappingSkipReason === 'global_mapping_exists') {
                        $this->bump($skipReasonCounts, 'global_mapping_exists');
                        $mappingsExisting++;

                        continue;
                    }

                    if ($mappingSkipReason === 'mapping_conflict') {
                        $this->bump($skipReasonCounts, 'mapping_conflict');

                        continue;
                    }

                    $mappingsCreated++;

                    $mappingTargets[] = [
                        'field_binding_id' => $binding->id,
                        'external_field_key' => $externalFieldKey,
                        'option_pairs' => [],
                        'required' => (bool) $field->is_required,
                    ];

                    continue;
                }

                $this->bump($skipReasonCounts, 'canonical_binding_missing');

                continue;
            }

            // Filled from the weight of the product itself, so a second field for it would only stop products.
            if ($externalFieldKey === AdobeProductShippingWeightResolver::EXTERNAL_KEY) {
                $this->bump($skipReasonCounts, 'system_or_reserved');

                continue;
            }

            $typeResolution = $this->policy->resolveDataType($field);
            if (! $typeResolution['data_type'] instanceof AttributeDataType) {
                $reason = $typeResolution['reason'] ?? 'unsupported_type';
                $this->bump($skipReasonCounts, $reason);
                if (str_starts_with($reason, 'unsupported_frontend_input:')) {
                    $input = substr($reason, strlen('unsupported_frontend_input:'));
                    $this->bump($unsupportedFrontendCounts, $input);
                }

                continue;
            }

            $internalCode = $this->policy->internalFieldCode($externalFieldKey);
            $definition = FieldDefinition::withoutWorkspaceScope()
                ->where('workspace_id', $account->workspace_id)
                ->where('code', $internalCode)
                ->first();

            if ($definition === null) {
                $definitionsCreated++;
                if ($persist) {
                    $definition = FieldDefinition::withoutWorkspaceScope()->create([
                        'workspace_id' => $account->workspace_id,
                        'code' => $internalCode,
                        'data_type' => $typeResolution['data_type'],
                        'scope' => AttributeScope::WorkspaceCustom,
                        'created_via' => FieldOrigin::Connector,
                        'created_by_connector_account_id' => $account->id,
                        'localized_labels' => ['uk' => $this->policy->ukrainianLabel($field, $externalFieldKey)],
                        'description' => null,
                        'validation_rules' => $this->validationRules($account, $source->id, $lineage, $field, $typeResolution['data_type']),
                        'is_localizable' => false,
                        'is_multi_value' => $typeResolution['data_type'] === AttributeDataType::MultiSelect,
                        'status' => AttributeStatus::Active,
                    ]);
                } else {
                    $bindingsCreated++;
                    $mappingsCreated++;
                    $optionPairs = $this->optionPairsForField($account, $source->id, $lineage, $field);
                    $optionMappingsCreated += count($optionPairs);
                    $bindingsForPlacement['pending:'.$internalCode] = [
                        'binding' => null,
                        'required' => (bool) $field->is_required,
                        'sort_order' => $field->sort_order ?? 1000,
                    ];

                    continue;
                }
            } else {
                $definitionsExisting++;
                if ($persist) {
                    $this->refreshValidationRulesIfNeeded($definition, $account, $source->id, $lineage, $field, $typeResolution['data_type'], onlyAdd: $known !== null);
                }
            }

            $objectType = FieldObjectType::Product;
            $binding = FieldBinding::withoutWorkspaceScope()
                ->where('field_definition_id', $definition->id)
                ->where('object_type', $objectType)
                ->first();

            if (! $binding instanceof FieldBinding) {
                $bindingsCreated++;
                if (! $persist) {
                    $mappingsCreated++;
                    $optionPairs = $this->optionPairsForField($account, $source->id, $lineage, $field);
                    $optionMappingsCreated += count($optionPairs);
                    $bindingsForPlacement['pending:'.$internalCode] = [
                        'binding' => null,
                        'required' => (bool) $field->is_required,
                        'sort_order' => $field->sort_order ?? 1000,
                    ];

                    continue;
                }

                $binding = FieldBinding::withoutWorkspaceScope()->create([
                    'workspace_id' => $account->workspace_id,
                    'field_definition_id' => $definition->id,
                    'object_type' => $objectType,
                    'storage_type' => AttributeStorageType::Dynamic,
                    'storage_path' => null,
                    'field_group' => 'characteristics',
                    'is_required' => false,
                    'is_filterable' => false,
                    'is_sortable' => false,
                    'visibility_settings' => ['admin' => true, 'b2b' => true, 'channels' => []],
                    'sort_order' => $field->sort_order ?? 1000,
                    'status' => AttributeStatus::Active,
                ]);
            } else {
                $bindingsExisting++;
            }

            $existingMapping = FieldMapping::withoutWorkspaceScope()
                ->where('sync_configuration_id', $configuration->id)
                ->where('field_binding_id', $binding->id)
                ->where('adobe_product_attribute_set_id', $attributeSet->id)
                ->first();

            if ($existingMapping !== null) {
                $mappingsExisting++;
                $optionPairs = $this->optionPairsForField($account, $source->id, $lineage, $field);
                $optionMappingsCreated += count($optionPairs);

                $mappingTargets[] = [
                    'field_binding_id' => $binding->id,
                    'external_field_key' => $externalFieldKey,
                    'option_pairs' => $optionPairs,
                    'required' => (bool) $field->is_required,
                ];
            } else {
                $mappingSkipReason = $this->setScopedMappingSkipReason(
                    $configuration,
                    $attributeSet->id,
                    $binding->id,
                    $externalFieldKey,
                );

                if ($mappingSkipReason === 'global_mapping_exists') {
                    $this->bump($skipReasonCounts, 'global_mapping_exists');
                    $mappingsExisting++;
                } elseif ($mappingSkipReason === 'mapping_conflict') {
                    $this->bump($skipReasonCounts, 'mapping_conflict');
                } else {
                    $mappingsCreated++;

                    $optionPairs = $this->optionPairsForField($account, $source->id, $lineage, $field);
                    $optionMappingsCreated += count($optionPairs);

                    $mappingTargets[] = [
                        'field_binding_id' => $binding->id,
                        'external_field_key' => $externalFieldKey,
                        'option_pairs' => $optionPairs,
                        'required' => (bool) $field->is_required,
                    ];
                }
            }

            $bindingsForPlacement[$binding->id] = [
                'binding' => $binding,
                'required' => (bool) $field->is_required,
                'sort_order' => $field->sort_order ?? 1000,
            ];
        }

        $productType = ProductType::withoutWorkspaceScope()
            ->where('workspace_id', $account->workspace_id)
            ->when(
                $attributeSet->product_type_id !== null,
                static fn ($query) => $query->whereKey($attributeSet->product_type_id),
                fn ($query) => $query->where('code', $this->productTypeCode($attributeSet)),
            )
            ->first();

        if ($productType === null) {
            $productTypesCreated = 1;
            if ($persist) {
                $productType = ProductType::withoutWorkspaceScope()->create([
                    'workspace_id' => $account->workspace_id,
                    'code' => $this->productTypeCode($attributeSet),
                    'localized_labels' => ['uk' => (string) $attributeSet->name],
                    'status' => 'active',
                    'is_default' => false,
                    'structure_revision' => 1,
                ]);
            }
        }

        if ($persist && $productType instanceof ProductType) {
            $groupPlacement = $this->ensureDefaultGroupPlacement($account, $productType, $attributeSet);
            $structureChanged = $this->removeLeftAttributes($productType, $attributeSet, array_keys($bindingsForPlacement));
            foreach ($bindingsForPlacement as $row) {
                $binding = $row['binding'] ?? null;
                if (! $binding instanceof FieldBinding) {
                    continue;
                }

                $placement = ProductTypeFieldPlacement::withoutWorkspaceScope()
                    ->where('product_type_id', $productType->id)
                    ->where('field_binding_id', $binding->id)
                    ->first();

                if ($placement === null) {
                    $placementsCreated++;
                    $structureChanged = true;
                    ProductTypeFieldPlacement::withoutWorkspaceScope()->create([
                        'workspace_id' => $account->workspace_id,
                        'product_type_id' => $productType->id,
                        'product_type_group_placement_id' => $groupPlacement->id,
                        'field_binding_id' => $binding->id,
                        'sort_order' => (int) $row['sort_order'],
                        'required_for_completeness' => (bool) $row['required'],
                    ]);
                } elseif ($known === null && ! $placement->required_for_completeness && $row['required']) {
                    $placement->required_for_completeness = true;
                    $placement->save();
                    $structureChanged = true;
                }
            }
            if ($structureChanged && $productTypesCreated === 0) {
                $productType->increment('structure_revision');
            }
            if ((string) $attributeSet->product_type_id !== (string) $productType->id) {
                $attributeSet->forceFill(['product_type_id' => $productType->id])->save();
            }

            $this->ensureMagentoGroupShells($account, $attributeSet);
        } elseif (! $persist && $productType === null) {
            $placementsCreated = count($bindingsForPlacement);
        }

        return [
            'mapping_targets' => $mappingTargets,
            'definitions_created' => $definitionsCreated,
            'definitions_existing' => $definitionsExisting,
            'bindings_created' => $bindingsCreated,
            'bindings_existing' => $bindingsExisting,
            'mappings_created' => $mappingsCreated,
            'mappings_existing' => $mappingsExisting,
            'option_mappings_created' => $optionMappingsCreated,
            'product_types_created' => $productTypesCreated,
            'placements_created' => $placementsCreated,
            'skip_reason_counts' => $skipReasonCounts,
            'unsupported_frontend_input_counts' => $unsupportedFrontendCounts,
            'product_type' => $productType,
        ];
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function toResult(array $context): AdobeProductAttributeSetMaterializationResult
    {
        return new AdobeProductAttributeSetMaterializationResult(
            definitionsCreated: $context['definitions_created'],
            definitionsExisting: $context['definitions_existing'],
            bindingsCreated: $context['bindings_created'],
            bindingsExisting: $context['bindings_existing'],
            mappingsCreated: $context['mappings_created'],
            mappingsExisting: $context['mappings_existing'],
            optionMappingsCreated: $context['option_mappings_created'],
            productTypesCreated: $context['product_types_created'],
            placementsCreated: $context['placements_created'],
            skipped: array_sum($context['skip_reason_counts']),
            skipReasonCounts: $context['skip_reason_counts'],
            unsupportedFrontendInputCounts: $context['unsupported_frontend_input_counts'],
        );
    }

    private function productTypeCode(AdobeProductAttributeSet $attributeSet): string
    {
        return ProductTypeByCategory::codeForSet((string) $attributeSet->name, (string) $attributeSet->provider_attribute_set_id);
    }

    /**
     * An attribute the store has taken out of the set leaves the type too. Its field and values stay. Only fields made from
     * attributes are touched, and only when the store was seen without them.
     *
     * @param  list<int|string>  $kept  bindings the set still has
     */
    private function removeLeftAttributes(ProductType $productType, AdobeProductAttributeSet $attributeSet, array $kept): bool
    {
        $keys = AdobeProductAttributeLineage::withoutWorkspaceScope()
            ->whereIn('id', AdobeProductAttributeSetMembership::withoutWorkspaceScope()->select('adobe_product_attribute_lineage_id')
                ->where('adobe_product_attribute_set_id', $attributeSet->id)->whereNotNull('missing_since'))
            ->pluck('last_external_field_key');
        if ($keys->isEmpty()) {
            return false;
        }

        $bindings = FieldBinding::withoutWorkspaceScope()->where('workspace_id', $productType->workspace_id)
            ->whereNotIn('id', array_map(strval(...), $kept))
            ->whereHas('fieldDefinition', fn ($query) => $query->withoutGlobalScopes()->where('workspace_id', $productType->workspace_id)
                ->whereIn('code', $keys->map(fn ($key): string => $this->policy->internalFieldCode((string) $key))))
            ->whereNotIn('id', ProductVariantAxis::withoutWorkspaceScope()->select('field_binding_id')->where('workspace_id', $productType->workspace_id))
            ->pluck('id');

        return ProductTypeFieldPlacement::withoutWorkspaceScope()->where('product_type_id', $productType->id)
            ->whereIn('field_binding_id', $bindings)->delete() > 0;
    }

    private function ensureDefaultGroupPlacement(
        ConnectorAccount $account,
        ProductType $productType,
        AdobeProductAttributeSet $attributeSet,
    ): ProductTypeGroupPlacement {
        $magentoGroups = AdobeProductAttributeGroup::withoutWorkspaceScope()
            ->where('workspace_id', $account->workspace_id)
            ->where('connector_account_id', $account->id)
            ->where('adobe_product_attribute_set_id', $attributeSet->id)
            ->whereNull('missing_since')
            ->orderBy('name')
            ->get();

        $groupCode = 'characteristics';
        $groupLabel = config('attribute_dictionary.groups.characteristics', 'Характеристики');

        if ($magentoGroups->isNotEmpty()) {
            $first = $magentoGroups->first();
            $groupCode = 'mg_'.$attributeSet->provider_attribute_set_id.'_grp_'.$first->provider_attribute_group_id;
            $groupLabel = (string) $first->name;
        }

        $attributeGroup = AttributeGroup::withoutWorkspaceScope()
            ->where('workspace_id', $account->workspace_id)
            ->where('code', $groupCode)
            ->first();

        if ($attributeGroup === null) {
            $attributeGroup = AttributeGroup::withoutWorkspaceScope()->firstOrCreate(
                [
                    'workspace_id' => $account->workspace_id,
                    'code' => $groupCode,
                ],
                [
                    'localized_labels' => ['uk' => $groupLabel],
                    'status' => 'active',
                ],
            );
        }

        $placement = ProductTypeGroupPlacement::withoutWorkspaceScope()
            ->where('workspace_id', $account->workspace_id)
            ->where('product_type_id', $productType->id)
            ->where('attribute_group_id', $attributeGroup->id)
            ->first();

        if ($placement !== null) {
            return $placement;
        }

        return ProductTypeGroupPlacement::withoutWorkspaceScope()->create([
            'workspace_id' => $account->workspace_id,
            'product_type_id' => $productType->id,
            'attribute_group_id' => $attributeGroup->id,
            'sort_order' => 500,
            'is_optional' => false,
            'default_active' => true,
        ]);
    }

    private function ensureMagentoGroupShells(ConnectorAccount $account, AdobeProductAttributeSet $attributeSet): void
    {
        $groups = AdobeProductAttributeGroup::withoutWorkspaceScope()
            ->where('workspace_id', $account->workspace_id)
            ->where('connector_account_id', $account->id)
            ->where('adobe_product_attribute_set_id', $attributeSet->id)
            ->whereNull('missing_since')
            ->get();

        foreach ($groups as $group) {
            $code = 'mg_'.$attributeSet->provider_attribute_set_id.'_grp_'.$group->provider_attribute_group_id;
            AttributeGroup::withoutWorkspaceScope()->firstOrCreate(
                [
                    'workspace_id' => $account->workspace_id,
                    'code' => $code,
                ],
                [
                    'localized_labels' => ['uk' => (string) $group->name],
                    'status' => 'active',
                ],
            );
        }
    }

    private function findCanonicalBinding(string $workspaceId, string $code): ?FieldBinding
    {
        foreach ([FieldObjectType::Product, FieldObjectType::ProductVariant] as $objectType) {
            $binding = FieldBinding::withoutWorkspaceScope()
                ->where(function ($query) use ($workspaceId): void {
                    $query->whereNull('workspace_id')
                        ->orWhere('workspace_id', $workspaceId);
                })
                ->where('object_type', $objectType)
                ->whereHas('fieldDefinition', fn ($query) => $query->where('code', $code))
                ->first();

            if ($binding instanceof FieldBinding) {
                return $binding;
            }
        }

        return null;
    }

    /**
     * @return list<array{internal_option_key:string,external_option_value:string}>
     */
    private function optionPairsForField(
        ConnectorAccount $account,
        string $sourceId,
        AdobeProductAttributeLineage $lineage,
        ConnectorSchemaSnapshotField $field,
    ): array {
        $typeResolution = $this->policy->resolveDataType($field);
        if (! in_array($typeResolution['data_type'], [AttributeDataType::Select, AttributeDataType::MultiSelect], true)) {
            return [];
        }

        $options = AdobeProductAttributeOptionLineage::withoutWorkspaceScope()
            ->where('workspace_id', $account->workspace_id)
            ->where('connector_account_id', $account->id)
            ->where('connector_schema_source_id', $sourceId)
            ->where('adobe_product_attribute_lineage_id', $lineage->id)
            ->whereNull('missing_since')
            ->orderBy('provider_option_id')
            ->get();

        return $options->map(static fn (AdobeProductAttributeOptionLineage $option): array => [
            'internal_option_key' => (string) $option->provider_option_id,
            'external_option_value' => (string) $option->provider_option_id,
        ])->values()->all();
    }

    /**
     * @return array<string, mixed>|null
     */
    private function validationRules(
        ConnectorAccount $account,
        string $sourceId,
        AdobeProductAttributeLineage $lineage,
        ConnectorSchemaSnapshotField $field,
        AttributeDataType $dataType,
    ): ?array {
        if (! in_array($dataType, [AttributeDataType::Select, AttributeDataType::MultiSelect], true)) {
            return null;
        }

        $options = AdobeProductAttributeOptionLineage::withoutWorkspaceScope()
            ->where('workspace_id', $account->workspace_id)
            ->where('connector_account_id', $account->id)
            ->where('connector_schema_source_id', $sourceId)
            ->where('adobe_product_attribute_lineage_id', $lineage->id)
            ->whereNull('missing_since')
            ->orderBy('provider_option_id')
            ->get();

        return [
            'options' => $options->map(fn (AdobeProductAttributeOptionLineage $option): array => [
                'code' => (string) $option->provider_option_id,
                'labels' => ['uk' => $option->default_label ?: (string) $option->provider_option_id],
            ])->values()->all(),
        ];
    }

    private function refreshValidationRulesIfNeeded(
        FieldDefinition $definition,
        ConnectorAccount $account,
        string $sourceId,
        AdobeProductAttributeLineage $lineage,
        ConnectorSchemaSnapshotField $field,
        AttributeDataType $dataType,
        bool $onlyAdd = false,
    ): void {
        $rules = $this->validationRules($account, $sourceId, $lineage, $field, $dataType);
        if ($rules === null) {
            return;
        }

        if ($onlyAdd) {
            // Names of options may have been corrected by a person, and a value may still be stored for an option that has gone.
            $stored = $definition->validation_rules ?? [];
            $codes = array_column($stored['options'] ?? [], 'code');
            $new = array_filter($rules['options'], static fn (array $option): bool => ! in_array($option['code'], $codes, true));
            $rules = ['options' => [...($stored['options'] ?? []), ...array_values($new)]] + $stored;
            if ($new === []) {
                return;
            }
        }

        if ($definition->validation_rules !== $rules) {
            $definition->validation_rules = $rules;
            $definition->save();
        }
    }

    /**
     * @return 'global_mapping_exists'|'mapping_conflict'|null
     */
    private function setScopedMappingSkipReason(
        SyncConfiguration $configuration,
        string $adobeProductAttributeSetId,
        string $fieldBindingId,
        string $externalFieldKey,
    ): ?string {
        $globalDuplicate = FieldMapping::withoutWorkspaceScope()
            ->where('sync_configuration_id', $configuration->id)
            ->whereNull('adobe_product_attribute_set_id')
            ->where('field_binding_id', $fieldBindingId)
            ->where('external_field_key', $externalFieldKey)
            ->exists();

        if ($globalDuplicate) {
            return 'global_mapping_exists';
        }

        $scoped = FieldMapping::withoutWorkspaceScope()
            ->where('sync_configuration_id', $configuration->id)
            ->where('adobe_product_attribute_set_id', $adobeProductAttributeSetId);

        $bindingConflict = (clone $scoped)
            ->where('field_binding_id', $fieldBindingId)
            ->where('external_field_key', '!=', $externalFieldKey)
            ->exists();

        if ($bindingConflict) {
            return 'mapping_conflict';
        }

        $externalConflict = (clone $scoped)
            ->where('external_field_key', $externalFieldKey)
            ->where('field_binding_id', '!=', $fieldBindingId)
            ->exists();

        if ($externalConflict) {
            return 'mapping_conflict';
        }

        return null;
    }

    /** @param  array<string, int>  $bucket */
    private function bump(array &$bucket, string $key): void
    {
        $bucket[$key] = ($bucket[$key] ?? 0) + 1;
    }
}
