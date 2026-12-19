<?php

namespace App\Services\Sync;

use App\Enums\AttributeStatus;
use App\Enums\FieldObjectType;
use App\Enums\SyncDataDomain;
use App\Models\AdobeProductAttributeSet;
use App\Models\AdobeProductAttributeSetMembership;
use App\Models\ConnectorAccount;
use App\Models\ConnectorSchemaSnapshotField;
use App\Models\FieldBinding;
use App\Models\FieldDefinition;
use App\Models\FieldMapping;
use App\Models\SyncConfiguration;
use App\Services\Connectors\AuthoritativeConnectorSchemaSnapshotResolver;
use App\Support\Sync\EffectiveFieldMappingResolver;
use App\Support\Sync\Exceptions\FieldMappingProjectionInvariantException;
use App\Support\Sync\Exceptions\SyncConfigurationNotFoundException;
use App\Support\Sync\FieldMappingReadModel\DiscoveredExternalFieldChoice;
use App\Support\Sync\FieldMappingReadModel\FieldMappingAttributeSetAttention;
use App\Support\Sync\FieldMappingReadModel\FieldMappingAvailableSet;
use App\Support\Sync\FieldMappingReadModel\FieldMappingEligibleBinding;
use App\Support\Sync\FieldMappingReadModel\FieldMappingInternalRow;
use App\Support\Sync\FieldMappingReadModel\FieldMappingReadModel;
use App\Support\Workspace\WorkspaceOrGlobalScope;
use Illuminate\Support\Collection;

final class FieldMappingReadModelProjector
{
    public function __construct(
        private readonly AuthoritativeConnectorSchemaSnapshotResolver $snapshotResolver,
        private readonly CanonicalFieldMappingSuggestionProvider $suggestionProvider,
        private readonly VerifiedCanonicalMappingEligibilityResolver $mappingEligibilityResolver,
    ) {}

    public function project(
        ConnectorAccount $account,
        string $syncConfigurationId,
    ): FieldMappingReadModel {
        $configuration = SyncConfiguration::withoutWorkspaceScope()
            ->where('workspace_id', $account->workspace_id)
            ->where('connector_account_id', $account->id)
            ->where('id', $syncConfigurationId)
            ->first();

        if ($configuration === null) {
            throw SyncConfigurationNotFoundException::forId($syncConfigurationId);
        }

        $account->loadMissing('connectorDefinition');

        $snapshot = $this->snapshotResolver->resolveSnapshot($account);
        $discoveryAvailable = $snapshot !== null;

        /** @var array<string, ConnectorSchemaSnapshotField> $snapshotFieldsByKey */
        $snapshotFieldsByKey = [];

        if ($snapshot !== null) {
            foreach (
                ConnectorSchemaSnapshotField::withoutWorkspaceScope()
                    ->where('workspace_id', $account->workspace_id)
                    ->where('snapshot_id', $snapshot->id)
                    ->orderBy('sort_order')
                    ->orderBy('external_field_key')
                    ->get() as $field
            ) {
                $snapshotFieldsByKey[$field->external_field_key] = $field;
            }
        }

        $snapshotExternalFieldKeys = array_fill_keys(array_keys($snapshotFieldsByKey), true);
        $discoveredExternalChoices = $this->buildDiscoveredExternalChoices($snapshotFieldsByKey);

        if ($configuration->data_domain !== SyncDataDomain::Products) {
            return new FieldMappingReadModel(
                syncConfigurationId: $configuration->id,
                discoveryAvailable: $discoveryAvailable,
                internalRows: [],
                discoveredExternalChoices: $discoveredExternalChoices,
            );
        }

        $existingMappings = FieldMapping::withoutWorkspaceScope()
            ->where('sync_configuration_id', $configuration->id)
            ->with('adobeProductAttributeSet')
            ->withCount('optionMappings')
            ->get();

        $availableSets = $this->loadAvailableSets($account);
        $setMemberKeys = $this->loadSetMemberKeys($account, $availableSets);
        $eligibleBindingIds = $this->eligibleManualBindingIds($configuration->workspace_id);
        $mappedBindingIds = $existingMappings
            ->pluck('field_binding_id')
            ->unique()
            ->values()
            ->all();
        $rowBindingIds = array_values(array_unique(array_merge($eligibleBindingIds, $mappedBindingIds)));
        $bindings = $this->loadBindingsWithDefinitions($rowBindingIds);

        $bindingsById = collect($bindings)->keyBy('id');
        $this->assertPersistedMappingsUseKnownBindings($configuration->workspace_id, $bindingsById, $existingMappings);

        $bindingsWithAnyMapping = [];
        $mappedBindingIdsGlobal = [];

        foreach ($existingMappings as $mapping) {
            $bindingsWithAnyMapping[$mapping->field_binding_id] = true;

            if ($mapping->adobe_product_attribute_set_id === null) {
                $mappedBindingIdsGlobal[$mapping->field_binding_id] = true;
            }
        }

        $reservedBindingIds = $mappedBindingIdsGlobal;
        $reservedExternalKeys = [];

        foreach ($existingMappings as $mapping) {
            $reservedExternalKeys[$mapping->external_field_key] = true;
        }

        $suggestionEligibleExternalFieldKeys = $snapshot === null
            ? []
            : $this->mappingEligibilityResolver->eligibleExternalKeys($account, $snapshot, $snapshotFieldsByKey);

        $suggestions = $discoveryAvailable
            ? $this->suggestionProvider->suggest(
                $configuration->workspace_id,
                $account->connectorDefinition->code,
                $suggestionEligibleExternalFieldKeys,
                $reservedBindingIds,
                $reservedExternalKeys,
            )
            : [];

        $internalRows = [];
        $setsById = collect($availableSets)->keyBy(
            static fn (FieldMappingAvailableSet $set): string => $set->adobeProductAttributeSetId,
        );

        foreach ($existingMappings as $mapping) {
            $binding = $bindingsById->get($mapping->field_binding_id);

            if ($binding === null) {
                continue;
            }

            $internalRows[] = $this->rowFromMapping(
                $binding,
                $mapping,
                suggestedExternalKey: null,
                discoveryAvailable: $discoveryAvailable,
                snapshotExternalFieldKeys: $snapshotExternalFieldKeys,
                workspaceId: $configuration->workspace_id,
                setMemberKeys: $setMemberKeys,
                setsById: $setsById,
            );
        }

        foreach ($bindings as $binding) {
            if (isset($bindingsWithAnyMapping[$binding->id])) {
                continue;
            }

            $suggestedExternalKey = $suggestions[$binding->id] ?? null;

            $internalRows[] = $this->rowFromBinding(
                $binding,
                existingExternalKey: null,
                suggestedExternalKey: $suggestedExternalKey,
                discoveryAvailable: $discoveryAvailable,
                snapshotExternalFieldKeys: $snapshotExternalFieldKeys,
                workspaceId: $configuration->workspace_id,
                setMemberKeys: $setMemberKeys,
            );
        }

        $sortOrdersByBindingId = [];

        foreach ($bindings as $binding) {
            $sortOrdersByBindingId[$binding->id] = $binding->sort_order;
        }

        $setLabelsById = [];

        foreach ($availableSets as $set) {
            $setLabelsById[$set->adobeProductAttributeSetId] = $set->label;
        }

        usort(
            $internalRows,
            fn (FieldMappingInternalRow $left, FieldMappingInternalRow $right): int => $this->compareInternalRows(
                $sortOrdersByBindingId,
                $setLabelsById,
                $left,
                $right,
            ),
        );

        $eligibleBindingIdSet = array_fill_keys($eligibleBindingIds, true);
        $eligibleBindings = [];

        foreach ($bindings as $binding) {
            if (! isset($eligibleBindingIdSet[$binding->id])) {
                continue;
            }

            $eligibleBindings[] = new FieldMappingEligibleBinding(
                fieldBindingId: $binding->id,
                internalFieldCode: $binding->fieldDefinition?->code ?? '',
                objectType: $binding->object_type,
                label: $binding->fieldDefinition?->localizedLabel() ?? '',
            );
        }

        $attributeSetAttention = $this->buildAttributeSetAttention(
            $existingMappings,
            $availableSets,
        );

        return new FieldMappingReadModel(
            syncConfigurationId: $configuration->id,
            discoveryAvailable: $discoveryAvailable,
            internalRows: $internalRows,
            discoveredExternalChoices: $discoveredExternalChoices,
            availableSets: $availableSets,
            eligibleBindings: $eligibleBindings,
            setMemberKeys: $setMemberKeys,
            attributeSetAttention: $attributeSetAttention,
        );
    }

    /**
     * @param  list<FieldMappingAvailableSet>  $availableSets
     * @return list<FieldMappingAttributeSetAttention>
     */
    private function buildAttributeSetAttention(
        Collection $existingMappings,
        array $availableSets,
    ): array {
        $payload = $existingMappings
            ->map(static fn (FieldMapping $mapping): array => [
                'field_binding_id' => $mapping->field_binding_id,
                'external_field_key' => $mapping->external_field_key,
                'attribute_set_scope' => $mapping->adobeProductAttributeSet?->provider_attribute_set_id,
            ])
            ->values()
            ->all();

        $attention = [];

        foreach ($availableSets as $set) {
            $effective = EffectiveFieldMappingResolver::forAttributeSet($payload, $set->providerAttributeSetId);
            $externalKeys = [];

            foreach ($effective as $row) {
                $externalKey = $row['external_field_key'] ?? null;

                if (! is_string($externalKey) || $externalKey === '') {
                    continue;
                }

                if (isset($externalKeys[$externalKey])) {
                    $attention[] = new FieldMappingAttributeSetAttention(
                        adobeProductAttributeSetId: $set->adobeProductAttributeSetId,
                        providerAttributeSetId: $set->providerAttributeSetId,
                        label: $set->label,
                        effectiveExternalKeyConflict: true,
                    );

                    continue 2;
                }

                $externalKeys[$externalKey] = true;
            }
        }

        return $attention;
    }

    /**
     * @return list<FieldMappingAvailableSet>
     */
    private function loadAvailableSets(ConnectorAccount $account): array
    {
        $sets = AdobeProductAttributeSet::withoutWorkspaceScope()
            ->where('workspace_id', $account->workspace_id)
            ->where('connector_account_id', $account->id)
            ->whereNull('missing_since')
            ->orderBy('name')
            ->orderBy('provider_attribute_set_id')
            ->get();

        $available = [];

        foreach ($sets as $set) {
            $available[] = new FieldMappingAvailableSet(
                adobeProductAttributeSetId: $set->id,
                providerAttributeSetId: (int) $set->provider_attribute_set_id,
                label: $set->name !== '' ? $set->name : (string) $set->provider_attribute_set_id,
            );
        }

        return $available;
    }

    /**
     * @param  list<FieldMappingAvailableSet>  $availableSets
     * @return array<string, list<string>>
     */
    private function loadSetMemberKeys(ConnectorAccount $account, array $availableSets): array
    {
        if ($availableSets === []) {
            return [];
        }

        $setIds = array_map(
            static fn (FieldMappingAvailableSet $set): string => $set->adobeProductAttributeSetId,
            $availableSets,
        );

        $memberships = AdobeProductAttributeSetMembership::withoutWorkspaceScope()
            ->where('workspace_id', $account->workspace_id)
            ->where('connector_account_id', $account->id)
            ->whereIn('adobe_product_attribute_set_id', $setIds)
            ->whereNull('missing_since')
            ->with('lineage:id,last_external_field_key')
            ->get();

        $keysBySetId = [];

        foreach ($memberships as $membership) {
            $externalKey = $membership->lineage?->last_external_field_key;

            if (! is_string($externalKey) || $externalKey === '') {
                continue;
            }

            $keysBySetId[$membership->adobe_product_attribute_set_id] ??= [];
            $keysBySetId[$membership->adobe_product_attribute_set_id][] = $externalKey;
        }

        foreach ($keysBySetId as $setId => $keys) {
            $keysBySetId[$setId] = array_values(array_unique($keys));
            sort($keysBySetId[$setId]);
        }

        return $keysBySetId;
    }

    /**
     * @return list<string>
     */
    private function eligibleManualBindingIds(string $workspaceId): array
    {
        return FieldBinding::withoutWorkspaceScope()
            ->where(function ($query) use ($workspaceId): void {
                $query->whereNull('workspace_id')
                    ->orWhere('workspace_id', $workspaceId);
            })
            ->where('status', AttributeStatus::Active)
            ->whereIn('object_type', [FieldObjectType::Product, FieldObjectType::ProductVariant])
            ->whereHas('fieldDefinition', function ($query) use ($workspaceId): void {
                $query->withoutGlobalScope(WorkspaceOrGlobalScope::class)
                    ->where(function ($inner) use ($workspaceId): void {
                        $inner->whereNull('workspace_id')
                            ->orWhere('workspace_id', $workspaceId);
                    })
                    ->where('status', AttributeStatus::Active);
            })
            ->pluck('id')
            ->all();
    }

    /**
     * @param  list<string>  $bindingIds
     * @return list<FieldBinding>
     */
    private function loadBindingsWithDefinitions(array $bindingIds): array
    {
        if ($bindingIds === []) {
            return [];
        }

        return FieldBinding::withoutWorkspaceScope()
            ->whereIn('id', $bindingIds)
            ->with(['fieldDefinition' => function ($query): void {
                $query->withoutGlobalScope(WorkspaceOrGlobalScope::class);
            }])
            ->get()
            ->all();
    }

    /**
     * @param  Collection<string, FieldBinding>  $bindingsById
     * @param  Collection<int, FieldMapping>  $existingMappings
     */
    private function assertPersistedMappingsUseKnownBindings(
        string $workspaceId,
        Collection $bindingsById,
        Collection $existingMappings,
    ): void {
        foreach ($existingMappings as $mapping) {
            $binding = $bindingsById->get($mapping->field_binding_id);

            if ($binding === null) {
                throw FieldMappingProjectionInvariantException::invalidPersistedMapping();
            }

            $definition = $binding->fieldDefinition;

            if (
                $definition === null
                || ! $this->bindingBelongsToWorkspace($binding, $workspaceId)
                || ! $this->definitionBelongsToWorkspace($definition, $workspaceId)
            ) {
                throw FieldMappingProjectionInvariantException::invalidPersistedMapping();
            }
        }
    }

    private function bindingBelongsToWorkspace(FieldBinding $binding, string $workspaceId): bool
    {
        return $binding->workspace_id === null || $binding->workspace_id === $workspaceId;
    }

    private function definitionBelongsToWorkspace(FieldDefinition $definition, string $workspaceId): bool
    {
        return $definition->workspace_id === null || $definition->workspace_id === $workspaceId;
    }

    /**
     * @param  array<string, true>  $snapshotExternalFieldKeys
     */
    /**
     * @param  array<string, list<string>>  $setMemberKeys
     * @param  Collection<string, FieldMappingAvailableSet>  $setsById
     */
    private function rowFromMapping(
        FieldBinding $binding,
        FieldMapping $mapping,
        ?string $suggestedExternalKey,
        bool $discoveryAvailable,
        array $snapshotExternalFieldKeys,
        string $workspaceId,
        array $setMemberKeys,
        Collection $setsById,
    ): FieldMappingInternalRow {
        $setId = $mapping->adobe_product_attribute_set_id;
        $attributeSet = $mapping->adobeProductAttributeSet;
        $attributeSetLabel = $attributeSet?->name;

        if ($setId !== null && $attributeSetLabel === null) {
            $attributeSetLabel = $setsById->get($setId)?->label;
        }

        return $this->rowFromBinding(
            $binding,
            existingExternalKey: $mapping->external_field_key,
            suggestedExternalKey: $suggestedExternalKey,
            discoveryAvailable: $discoveryAvailable,
            snapshotExternalFieldKeys: $snapshotExternalFieldKeys,
            workspaceId: $workspaceId,
            setMemberKeys: $setMemberKeys,
            attributeSet: $attributeSet,
            fieldMappingId: $mapping->id,
            adobeProductAttributeSetId: $setId,
            providerAttributeSetScope: $attributeSet?->provider_attribute_set_id
                ?? $setsById->get((string) $setId)?->providerAttributeSetId,
            attributeSetLabel: $attributeSetLabel,
            optionMappingCount: (int) ($mapping->option_mappings_count ?? 0),
        );
    }

    /**
     * @param  array<string, true>  $snapshotExternalFieldKeys
     * @param  array<string, list<string>>  $setMemberKeys
     */
    private function rowFromBinding(
        FieldBinding $binding,
        ?string $existingExternalKey,
        ?string $suggestedExternalKey,
        bool $discoveryAvailable,
        array $snapshotExternalFieldKeys,
        string $workspaceId,
        array $setMemberKeys = [],
        ?AdobeProductAttributeSet $attributeSet = null,
        ?string $fieldMappingId = null,
        ?string $adobeProductAttributeSetId = null,
        ?int $providerAttributeSetScope = null,
        ?string $attributeSetLabel = null,
        int $optionMappingCount = 0,
    ): FieldMappingInternalRow {
        $definition = $binding->fieldDefinition;

        if ($definition === null) {
            throw FieldMappingProjectionInvariantException::invalidPersistedMapping();
        }

        $attentionReason = null;
        $needsAttention = false;

        if ($binding->status !== AttributeStatus::Active || $definition->status !== AttributeStatus::Active) {
            $needsAttention = true;
            $attentionReason = 'binding_or_definition_inactive';
        }

        if ($adobeProductAttributeSetId !== null && ($attributeSet === null || $attributeSet->missing_since !== null)) {
            $needsAttention = true;
            $attentionReason = 'attribute_set_missing';
        }

        if (
            $discoveryAvailable
            && $existingExternalKey !== null
            && ! isset($snapshotExternalFieldKeys[$existingExternalKey])
        ) {
            $needsAttention = true;
            $attentionReason = 'external_key_not_in_schema';
        }

        if (
            $adobeProductAttributeSetId !== null
            && $existingExternalKey !== null
            && $attentionReason !== 'attribute_set_missing'
        ) {
            $memberKeys = $setMemberKeys[$adobeProductAttributeSetId] ?? [];

            if ($memberKeys !== [] && ! in_array($existingExternalKey, $memberKeys, true)) {
                $needsAttention = true;
                $attentionReason = 'external_key_not_in_set';
            }
        }

        return new FieldMappingInternalRow(
            fieldBindingId: $binding->id,
            internalFieldCode: $definition->code,
            objectType: $binding->object_type,
            label: $definition->localizedLabel(),
            existingExternalFieldKey: $existingExternalKey,
            suggestedExternalFieldKey: $existingExternalKey === null ? $suggestedExternalKey : null,
            needsAttention: $needsAttention,
            fieldMappingId: $fieldMappingId,
            adobeProductAttributeSetId: $adobeProductAttributeSetId,
            providerAttributeSetScope: $providerAttributeSetScope,
            attributeSetLabel: $attributeSetLabel,
            optionMappingCount: $optionMappingCount,
            attentionReason: $attentionReason,
        );
    }

    /**
     * @param  array<string, int>  $sortOrdersByBindingId
     * @param  array<string, string>  $setLabelsById
     */
    private function compareInternalRows(
        array $sortOrdersByBindingId,
        array $setLabelsById,
        FieldMappingInternalRow $left,
        FieldMappingInternalRow $right,
    ): int {
        $leftGlobal = $left->adobeProductAttributeSetId === null;
        $rightGlobal = $right->adobeProductAttributeSetId === null;

        if ($leftGlobal !== $rightGlobal) {
            return $leftGlobal ? -1 : 1;
        }

        if (! $leftGlobal && ! $rightGlobal) {
            $leftSetLabel = $left->attributeSetLabel
                ?? $setLabelsById[$left->adobeProductAttributeSetId] ?? '';
            $rightSetLabel = $right->attributeSetLabel
                ?? $setLabelsById[$right->adobeProductAttributeSetId] ?? '';

            if ($leftSetLabel !== $rightSetLabel) {
                return $leftSetLabel <=> $rightSetLabel;
            }
        }

        $leftSortOrder = $sortOrdersByBindingId[$left->fieldBindingId] ?? 0;
        $rightSortOrder = $sortOrdersByBindingId[$right->fieldBindingId] ?? 0;

        if ($leftSortOrder !== $rightSortOrder) {
            return $leftSortOrder <=> $rightSortOrder;
        }

        $objectTypeOrder = [
            FieldObjectType::Product->value => 0,
            FieldObjectType::ProductVariant->value => 1,
        ];

        $leftObjectOrder = $objectTypeOrder[$left->objectType->value] ?? 99;
        $rightObjectOrder = $objectTypeOrder[$right->objectType->value] ?? 99;

        if ($leftObjectOrder !== $rightObjectOrder) {
            return $leftObjectOrder <=> $rightObjectOrder;
        }

        if ($left->internalFieldCode !== $right->internalFieldCode) {
            return $left->internalFieldCode <=> $right->internalFieldCode;
        }

        return $left->fieldBindingId <=> $right->fieldBindingId;
    }

    /**
     * @param  array<string, ConnectorSchemaSnapshotField>  $snapshotFieldsByKey
     * @return list<DiscoveredExternalFieldChoice>
     */
    private function buildDiscoveredExternalChoices(array $snapshotFieldsByKey): array
    {
        $choices = [];

        foreach ($snapshotFieldsByKey as $field) {
            $choices[] = new DiscoveredExternalFieldChoice(
                externalFieldKey: $field->external_field_key,
                externalLabel: $field->external_label ?? '',
                normalizedDataType: $field->normalized_data_type,
                isRequired: $field->is_required,
                isMultiValue: $field->is_multi_value,
                isLocalizable: $field->is_localizable,
            );
        }

        return $choices;
    }
}
