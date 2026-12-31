<?php

namespace App\Services\Sync;

use App\Models\ConnectorAccount;
use App\Models\FieldMapping;
use App\Models\FieldOptionMapping;
use App\Models\SyncConfiguration;
use App\Support\Sync\ConnectorExecutionConfiguration;
use App\Support\Sync\Exceptions\SyncConfigurationNotFoundException;
use App\Support\Sync\FieldMappingRevisionEntry;
use App\Support\Sync\FieldOptionMappingRevisionEntry;
use App\Support\Sync\SyncConfigurationRevisionHasher;
use Illuminate\Support\Facades\DB;

final class SyncConfigurationMutationCoordinator
{
    public function __construct(
        private readonly SyncConfigurationRevisionHasher $revisionHasher,
        private readonly SyncProductSelectionStore $selectionStore,
        private readonly ChannelUnitService $units,
    ) {}

    /**
     * @param  callable(SyncConfiguration): void  $mutator
     */
    public function mutateLocked(
        ConnectorAccount $account,
        string $syncConfigurationId,
        callable $mutator,
    ): SyncConfiguration {
        return DB::transaction(function () use ($account, $syncConfigurationId, $mutator): SyncConfiguration {
            $configuration = $this->lockConfiguration($account, $syncConfigurationId);

            $mutator($configuration);

            $this->refreshConfigurationRevision($configuration);

            return $configuration->refresh();
        });
    }

    public function lockConfiguration(ConnectorAccount $account, string $syncConfigurationId): SyncConfiguration
    {
        $configuration = SyncConfiguration::withoutWorkspaceScope()
            ->where('workspace_id', $account->workspace_id)
            ->where('connector_account_id', $account->id)
            ->where('id', $syncConfigurationId)
            ->lockForUpdate()
            ->first();

        if ($configuration === null) {
            throw SyncConfigurationNotFoundException::forId($syncConfigurationId);
        }

        return $configuration;
    }

    /** The structure of the shop has been read again: an attribute may state another unit now, so what was checked with the old one is checked again. */
    public function refreshAfterStructureChange(ConnectorAccount $account): void
    {
        SyncConfiguration::withoutWorkspaceScope()->where('workspace_id', $account->workspace_id)->where('connector_account_id', $account->id)
            ->orderBy('id')->lockForUpdate()->get()
            ->each(fn (SyncConfiguration $configuration) => $this->refreshConfigurationRevision($configuration));
    }

    public function refreshConfigurationRevision(SyncConfiguration $configuration): void
    {
        $configuration->configuration_revision = $this->revisionHasher->hash(
            $configuration->enabledOperationSet(),
            $configuration->operational_state,
            $this->effectiveMappingPayload($configuration),
            $configuration->connectorExecutionConfiguration(),
            $this->selectionStore->descriptorForConfiguration($configuration),
        );
        $configuration->save();
    }

    /**
     * @return list<FieldMappingRevisionEntry>
     */
    public function effectiveMappingPayload(SyncConfiguration $configuration): array
    {
        $mappings = FieldMapping::withoutWorkspaceScope()
            ->where('sync_configuration_id', $configuration->id)
            ->with([
                'adobeProductAttributeSet',
                'fieldBinding' => static fn ($query) => $query->withoutGlobalScopes(),
                'fieldBinding.fieldDefinition' => static fn ($query) => $query->withoutGlobalScopes(),
                'optionMappings' => static function ($query): void {
                    $query->orderBy('internal_option_key');
                },
            ])
            ->get()
            ->sort(function (FieldMapping $left, FieldMapping $right): int {
                $bindingCompare = strcmp($left->field_binding_id, $right->field_binding_id);

                if ($bindingCompare !== 0) {
                    return $bindingCompare;
                }

                $leftScope = $left->adobe_product_attribute_set_id === null
                    ? null
                    : $left->adobeProductAttributeSet?->provider_attribute_set_id;
                $rightScope = $right->adobe_product_attribute_set_id === null
                    ? null
                    : $right->adobeProductAttributeSet?->provider_attribute_set_id;

                if ($leftScope === null && $rightScope !== null) {
                    return -1;
                }

                if ($leftScope !== null && $rightScope === null) {
                    return 1;
                }

                if ($leftScope !== null && $rightScope !== null) {
                    $scopeCompare = $leftScope <=> $rightScope;

                    if ($scopeCompare !== 0) {
                        return $scopeCompare;
                    }
                }

                return strcmp($left->external_field_key, $right->external_field_key);
            })
            ->values();

        $units = $this->units->expectedOf((string) $configuration->connector_account_id, $mappings);

        return $mappings
            ->map(static function (FieldMapping $mapping) use ($units): FieldMappingRevisionEntry {
                $optionMappings = $mapping->optionMappings
                    ->map(static fn (FieldOptionMapping $option): FieldOptionMappingRevisionEntry => new FieldOptionMappingRevisionEntry(
                        internalOptionKey: $option->internal_option_key,
                        externalOptionValue: $option->external_option_value,
                    ))
                    ->all();

                $attributeSetScope = $mapping->adobe_product_attribute_set_id === null
                    ? null
                    : $mapping->adobeProductAttributeSet?->provider_attribute_set_id;

                return new FieldMappingRevisionEntry(
                    fieldBindingId: $mapping->field_binding_id,
                    externalFieldKey: $mapping->external_field_key,
                    optionMappings: $optionMappings,
                    attributeSetScope: $attributeSetScope,
                    unitConversion: $mapping->conversionTo($units[$mapping->id]),
                );
            })
            ->all();
    }

    public function updateConnectorExecutionConfiguration(
        ConnectorAccount $account,
        string $syncConfigurationId,
        ConnectorExecutionConfiguration $connectorExecutionConfiguration,
    ): SyncConfiguration {
        return $this->mutateLocked(
            $account,
            $syncConfigurationId,
            static function (SyncConfiguration $configuration) use ($connectorExecutionConfiguration): void {
                $configuration->connector_execution_configuration = $connectorExecutionConfiguration->payload();
            },
        );
    }
}
