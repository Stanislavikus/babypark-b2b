<?php

namespace App\Services\Sync;

use App\Enums\SyncDataDomain;
use App\Models\AdobeProductAttributeGroup;
use App\Models\AdobeProductAttributeLineage;
use App\Models\AdobeProductAttributeOptionLineage;
use App\Models\AdobeProductAttributeSet;
use App\Models\AdobeProductAttributeSetMembership;
use App\Models\ConnectorAccount;
use App\Models\ConnectorSchemaSnapshotField;
use App\Models\FieldBinding;
use App\Models\FieldMapping;
use App\Models\SyncConfiguration;
use App\Services\Connectors\AuthoritativeConnectorSchemaSnapshotResolver;
use Illuminate\Support\Collection;

final class AdobeMagentoStructureAttributeSetReadService
{
    public function __construct(
        private readonly AuthoritativeConnectorSchemaSnapshotResolver $snapshotResolver,
    ) {}

    /**
     * @return array{
     *     sets: list<array{id: string, name: string, provider_attribute_set_id: int}>,
     *     detail: ?array<string, mixed>
     * }
     */
    public function read(ConnectorAccount $account, ?string $selectedSetId = null): array
    {
        $sets = AdobeProductAttributeSet::withoutWorkspaceScope()
            ->where('workspace_id', $account->workspace_id)
            ->where('connector_account_id', $account->id)
            ->whereNull('missing_since')
            ->orderBy('name')
            ->get(['id', 'name', 'provider_attribute_set_id'])
            ->map(static fn (AdobeProductAttributeSet $set): array => [
                'id' => (string) $set->id,
                'name' => (string) $set->name,
                'provider_attribute_set_id' => (int) $set->provider_attribute_set_id,
            ])
            ->values()
            ->all();

        if ($selectedSetId === null && $sets !== []) {
            $selectedSetId = $sets[0]['id'];
        }

        $detail = $selectedSetId !== null
            ? $this->detailForSet($account, $selectedSetId)
            : null;

        return [
            'sets' => $sets,
            'detail' => $detail,
        ];
    }

    /**
     * @return array{
     *     set_id: string,
     *     set_name: string,
     *     required_count: int,
     *     mapped_count: int,
     *     groups: list<array<string, mixed>>
     * }
     */
    private function detailForSet(ConnectorAccount $account, string $setId): array
    {
        $set = AdobeProductAttributeSet::withoutWorkspaceScope()
            ->where('workspace_id', $account->workspace_id)
            ->where('connector_account_id', $account->id)
            ->whereKey($setId)
            ->firstOrFail();

        $groups = AdobeProductAttributeGroup::withoutWorkspaceScope()
            ->where('workspace_id', $account->workspace_id)
            ->where('connector_account_id', $account->id)
            ->where('adobe_product_attribute_set_id', $set->id)
            ->whereNull('missing_since')
            ->orderBy('name')
            ->get();

        $memberships = AdobeProductAttributeSetMembership::withoutWorkspaceScope()
            ->where('workspace_id', $account->workspace_id)
            ->where('connector_account_id', $account->id)
            ->where('adobe_product_attribute_set_id', $set->id)
            ->whereNull('missing_since')
            ->get();

        $lineageIds = $memberships->pluck('adobe_product_attribute_lineage_id')->all();

        $lineages = AdobeProductAttributeLineage::withoutWorkspaceScope()
            ->where('workspace_id', $account->workspace_id)
            ->where('connector_account_id', $account->id)
            ->whereIn('id', $lineageIds)
            ->whereNull('missing_since')
            ->get()
            ->keyBy('id');

        $fieldMeta = $this->snapshotFieldMetadata($account, $lineages->pluck('last_external_field_key')->filter()->unique()->values()->all());
        $masterMappings = $this->fieldMappingsByExternalKey($account);
        $optionCounts = $this->optionCounts($account, $lineageIds);

        $attributes = [];

        foreach ($memberships as $membership) {
            $lineage = $lineages->get($membership->adobe_product_attribute_lineage_id);

            if (! $lineage instanceof AdobeProductAttributeLineage) {
                continue;
            }

            $fieldKey = (string) $lineage->last_external_field_key;
            $meta = $fieldMeta[$fieldKey] ?? null;
            $mapping = $masterMappings[$fieldKey] ?? null;

            $attributes[] = [
                'external_field_key' => $fieldKey,
                'label' => $meta['external_label'] ?? $fieldKey,
                'normalized_data_type' => $meta['normalized_data_type'] ?? null,
                'is_required' => (bool) ($meta['is_required'] ?? false),
                'is_user_defined' => (bool) ($meta['is_user_defined'] ?? false),
                'option_count' => $optionCounts[(string) $lineage->id] ?? 0,
                'master_field_label' => $mapping['master_label'] ?? null,
                'has_field_mapping' => $mapping !== null,
            ];
        }

        $groupPayload = $groups
            ->map(static fn (AdobeProductAttributeGroup $group): array => [
                'id' => (string) $group->id,
                'name' => (string) $group->name,
                'attributes' => [],
            ])
            ->values()
            ->all();

        $groupPayload[] = [
            'id' => 'memberships',
            'name' => __('magento_structure.attribute_sets.fields'),
            'attributes' => $attributes,
        ];

        $flatAttributes = collect($groupPayload)
            ->flatMap(static fn (array $group): array => $group['attributes'])
            ->values();

        return [
            'set_id' => (string) $set->id,
            'set_name' => (string) $set->name,
            'required_count' => $flatAttributes->where('is_required', true)->count(),
            'mapped_count' => $flatAttributes->where('has_field_mapping', true)->count(),
            'groups' => $groupPayload,
        ];
    }

    /**
     * @param  list<string>  $externalKeys
     * @return array<string, array{external_label: ?string, normalized_data_type: ?string, is_required: bool, is_user_defined: bool}>
     */
    private function snapshotFieldMetadata(ConnectorAccount $account, array $externalKeys): array
    {
        if ($externalKeys === []) {
            return [];
        }

        $snapshot = $this->snapshotResolver->resolveSnapshot($account);

        if ($snapshot === null) {
            return [];
        }

        $fields = ConnectorSchemaSnapshotField::withoutWorkspaceScope()
            ->where('snapshot_id', $snapshot->id)
            ->whereIn('external_field_key', $externalKeys)
            ->get();

        $indexed = [];

        foreach ($fields as $field) {
            $key = (string) $field->external_field_key;

            if (isset($indexed[$key])) {
                continue;
            }

            $payload = $field->normalized_payload;
            $isUserDefined = is_object($payload)
                && isset($payload->provider_metadata)
                && is_object($payload->provider_metadata)
                && ($payload->provider_metadata->is_user_defined ?? false);

            $indexed[$key] = [
                'external_label' => $field->external_label,
                'normalized_data_type' => $field->normalized_data_type?->value ?? (is_string($field->normalized_data_type) ? $field->normalized_data_type : null),
                'is_required' => (bool) $field->is_required,
                'is_user_defined' => (bool) $isUserDefined,
            ];
        }

        return $indexed;
    }

    /**
     * @param  Collection<int, AdobeProductAttributeSet>  $sets
     * @return array<string, int> keyed by attribute set id
     */
    public function requiredCountsForSets(ConnectorAccount $account, Collection $sets): array
    {
        if ($sets->isEmpty()) {
            return [];
        }

        $setIds = $sets->pluck('id')->all();

        $memberships = AdobeProductAttributeSetMembership::withoutWorkspaceScope()
            ->where('workspace_id', $account->workspace_id)
            ->where('connector_account_id', $account->id)
            ->whereIn('adobe_product_attribute_set_id', $setIds)
            ->whereNull('missing_since')
            ->get();

        $lineageIds = $memberships->pluck('adobe_product_attribute_lineage_id')->unique()->values()->all();

        $lineages = AdobeProductAttributeLineage::withoutWorkspaceScope()
            ->where('workspace_id', $account->workspace_id)
            ->where('connector_account_id', $account->id)
            ->whereIn('id', $lineageIds)
            ->whereNull('missing_since')
            ->get()
            ->keyBy('id');

        $fieldMeta = $this->snapshotFieldMetadata(
            $account,
            $lineages->pluck('last_external_field_key')->filter()->unique()->values()->all(),
        );

        $membershipsBySet = $memberships->groupBy('adobe_product_attribute_set_id');
        $counts = [];

        foreach ($sets as $set) {
            $required = 0;

            foreach ($membershipsBySet->get($set->id, collect()) as $membership) {
                $lineage = $lineages->get($membership->adobe_product_attribute_lineage_id);

                if (! $lineage instanceof AdobeProductAttributeLineage) {
                    continue;
                }

                $fieldKey = (string) $lineage->last_external_field_key;
                $meta = $fieldMeta[$fieldKey] ?? null;

                if (($meta['is_required'] ?? false) === true) {
                    $required++;
                }
            }

            $counts[(string) $set->id] = $required;
        }

        return $counts;
    }

    /**
     * @return array<string, array{master_label: string}>
     */
    private function fieldMappingsByExternalKey(ConnectorAccount $account): array
    {
        $configurationId = SyncConfiguration::withoutWorkspaceScope()
            ->where('workspace_id', $account->workspace_id)
            ->where('connector_account_id', $account->id)
            ->where('data_domain', SyncDataDomain::Products->value)
            ->orderByDesc('updated_at')
            ->value('id');

        if (! is_string($configurationId) || $configurationId === '') {
            return [];
        }

        $mappings = FieldMapping::withoutWorkspaceScope()
            ->where('workspace_id', $account->workspace_id)
            ->where('sync_configuration_id', $configurationId)
            ->get();

        $bindings = FieldBinding::withoutWorkspaceScope()
            ->where('workspace_id', $account->workspace_id)
            ->whereIn('id', $mappings->pluck('field_binding_id'))
            ->get()
            ->keyBy('id');

        $indexed = [];

        foreach ($mappings as $mapping) {
            $binding = $bindings->get($mapping->field_binding_id);
            $indexed[(string) $mapping->external_field_key] = [
                'master_label' => (string) ($binding?->label ?? $binding?->code ?? $mapping->external_field_key),
            ];
        }

        return $indexed;
    }

    /**
     * @param  list<string>  $lineageIds
     * @return array<string, int>
     */
    private function optionCounts(ConnectorAccount $account, array $lineageIds): array
    {
        if ($lineageIds === []) {
            return [];
        }

        return AdobeProductAttributeOptionLineage::withoutWorkspaceScope()
            ->where('workspace_id', $account->workspace_id)
            ->where('connector_account_id', $account->id)
            ->whereIn('adobe_product_attribute_lineage_id', $lineageIds)
            ->whereNull('missing_since')
            ->selectRaw('adobe_product_attribute_lineage_id, COUNT(*) as option_count')
            ->groupBy('adobe_product_attribute_lineage_id')
            ->pluck('option_count', 'adobe_product_attribute_lineage_id')
            ->map(static fn ($count): int => (int) $count)
            ->all();
    }
}
