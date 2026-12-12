<?php

namespace App\Services\Sync;

use App\Enums\AttributeStatus;
use App\Enums\FieldObjectType;
use App\Enums\SyncDataDomain;
use App\Models\AdobeProductAttributeSet;
use App\Models\ConnectorAccount;
use App\Models\FieldBinding;
use App\Models\FieldDefinition;
use App\Models\SyncConfiguration;
use App\Services\Connectors\AuthoritativeConnectorSchemaSnapshotResolver;
use App\Support\Sync\Exceptions\AuthoritativeDiscoveryValidationException;
use App\Support\Sync\Exceptions\FieldMappingValidationException;
use Illuminate\Support\Facades\DB;

final class FieldMappingBindingValidator
{
    public function __construct(
        private readonly AuthoritativeConnectorSchemaSnapshotResolver $authoritativeSnapshotResolver,
    ) {}

    public function assertProductsConfiguration(SyncConfiguration $configuration): void
    {
        if ($configuration->data_domain !== SyncDataDomain::Products) {
            throw FieldMappingValidationException::nonProductsConfiguration($configuration->id);
        }
    }

    public function assertEligibleBinding(
        SyncConfiguration $configuration,
        string $fieldBindingId,
    ): FieldBinding {
        $binding = FieldBinding::withoutWorkspaceScope()->find($fieldBindingId);

        if ($binding === null) {
            throw FieldMappingValidationException::foreignWorkspaceBinding($fieldBindingId);
        }

        if ($binding->workspace_id !== null && $binding->workspace_id !== $configuration->workspace_id) {
            throw FieldMappingValidationException::foreignWorkspaceBinding($fieldBindingId);
        }

        if ($binding->status !== AttributeStatus::Active) {
            throw FieldMappingValidationException::archivedBinding($fieldBindingId);
        }

        $definition = FieldDefinition::withoutWorkspaceScope()->find($binding->field_definition_id);

        if ($definition === null) {
            throw FieldMappingValidationException::archivedDefinition($binding->field_definition_id);
        }

        if ($definition->workspace_id !== null && $definition->workspace_id !== $configuration->workspace_id) {
            throw FieldMappingValidationException::foreignWorkspaceDefinition($definition->id);
        }

        if ($definition->status !== AttributeStatus::Active) {
            throw FieldMappingValidationException::archivedDefinition($definition->id);
        }

        if (! in_array($binding->object_type, [FieldObjectType::Product, FieldObjectType::ProductVariant], true)) {
            throw FieldMappingValidationException::customerObjectType($fieldBindingId);
        }

        return $binding;
    }

    public function assertExternalFieldKeyInAuthoritativeSnapshot(
        ConnectorAccount $account,
        string $externalFieldKey,
    ): void {
        $snapshot = $this->authoritativeSnapshotResolver->resolveRequiredSnapshot($account);

        if (! $this->authoritativeSnapshotResolver->externalFieldKeyExists($snapshot, $externalFieldKey)) {
            throw AuthoritativeDiscoveryValidationException::externalFieldKeyAbsent($externalFieldKey);
        }
    }

    public function assertEligibleAttributeSetScope(
        ConnectorAccount $account,
        SyncConfiguration $configuration,
        string $adobeProductAttributeSetId,
    ): AdobeProductAttributeSet {
        $attributeSet = AdobeProductAttributeSet::withoutWorkspaceScope()
            ->where('workspace_id', $configuration->workspace_id)
            ->whereKey($adobeProductAttributeSetId)
            ->lockForUpdate()
            ->first();

        if ($attributeSet === null) {
            throw FieldMappingValidationException::attributeSetNotEligible($adobeProductAttributeSetId);
        }

        if ($attributeSet->connector_account_id !== $account->id) {
            throw FieldMappingValidationException::attributeSetNotEligible($adobeProductAttributeSetId);
        }

        if ($attributeSet->missing_since !== null) {
            throw FieldMappingValidationException::attributeSetLocked($adobeProductAttributeSetId);
        }

        return $attributeSet;
    }

    public function assertExternalKeyMemberOfAttributeSet(
        ConnectorAccount $account,
        string $adobeProductAttributeSetId,
        string $externalFieldKey,
    ): void {
        $attributeSet = AdobeProductAttributeSet::withoutWorkspaceScope()
            ->where('workspace_id', $account->workspace_id)
            ->where('connector_account_id', $account->id)
            ->whereKey($adobeProductAttributeSetId)
            ->first();

        if ($attributeSet === null) {
            throw FieldMappingValidationException::attributeSetNotEligible($adobeProductAttributeSetId);
        }

        $isMember = DB::table('adobe_product_attribute_set_memberships as membership')
            ->join('adobe_product_attribute_lineages as lineage', 'lineage.id', '=', 'membership.adobe_product_attribute_lineage_id')
            ->where('membership.workspace_id', $account->workspace_id)
            ->where('membership.connector_account_id', $account->id)
            ->where('membership.adobe_product_attribute_set_id', $attributeSet->id)
            ->whereNull('membership.missing_since')
            ->whereNull('lineage.missing_since')
            ->where('lineage.last_external_field_key', $externalFieldKey)
            ->lockForUpdate()
            ->exists();

        if (! $isMember) {
            throw FieldMappingValidationException::externalKeyNotMemberOfAttributeSet($externalFieldKey, $adobeProductAttributeSetId);
        }
    }

    public function providerAttributeSetIdForScope(
        SyncConfiguration $configuration,
        string $adobeProductAttributeSetId,
    ): ?int {
        $attributeSet = AdobeProductAttributeSet::withoutWorkspaceScope()
            ->where('workspace_id', $configuration->workspace_id)
            ->whereKey($adobeProductAttributeSetId)
            ->first();

        return $attributeSet?->provider_attribute_set_id;
    }
}
