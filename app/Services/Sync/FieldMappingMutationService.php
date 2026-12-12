<?php

namespace App\Services\Sync;

use App\Models\ConnectorAccount;
use App\Models\FieldMapping;
use App\Models\SyncConfiguration;
use App\Support\Sync\EffectiveFieldMappingResolver;
use App\Support\Sync\Exceptions\FieldMappingConflictException;
use App\Support\Sync\Exceptions\FieldMappingValidationException;
use App\Support\Sync\FieldMappingGlobalScopeExternalKeyPolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;

final class FieldMappingMutationService
{
    public function __construct(
        private readonly SyncConfigurationMutationCoordinator $mutationCoordinator,
        private readonly FieldMappingBindingValidator $bindingValidator,
        private readonly FieldMappingConstraintViolationClassifier $constraintViolationClassifier,
    ) {}

    public function confirm(
        ConnectorAccount $account,
        string $syncConfigurationId,
        string $fieldBindingId,
        string $externalFieldKey,
        ?string $adobeProductAttributeSetId = null,
    ): SyncConfiguration {
        return $this->mutateLocked(
            $account,
            $syncConfigurationId,
            function (SyncConfiguration $configuration) use ($account, $fieldBindingId, $externalFieldKey, $adobeProductAttributeSetId): void {
                $this->confirmWithinTransaction(
                    $account,
                    $configuration,
                    $fieldBindingId,
                    $externalFieldKey,
                    $adobeProductAttributeSetId,
                );
            },
        );
    }

    public function replace(
        ConnectorAccount $account,
        string $syncConfigurationId,
        string $fieldBindingId,
        string $externalFieldKey,
        ?string $newFieldBindingId = null,
        ?string $newExternalFieldKey = null,
        ?string $adobeProductAttributeSetId = null,
    ): SyncConfiguration {
        if ($newFieldBindingId === null && $newExternalFieldKey === null) {
            throw FieldMappingValidationException::mappingNotFound($syncConfigurationId, $fieldBindingId);
        }

        return $this->mutateLocked(
            $account,
            $syncConfigurationId,
            function (SyncConfiguration $configuration) use (
                $account,
                $fieldBindingId,
                $externalFieldKey,
                $newFieldBindingId,
                $newExternalFieldKey,
                $adobeProductAttributeSetId,
            ): void {
                $this->bindingValidator->assertProductsConfiguration($configuration);

                $mapping = $this->findMapping($configuration, $fieldBindingId, $externalFieldKey, $adobeProductAttributeSetId);

                if ($mapping === null) {
                    throw FieldMappingValidationException::mappingNotFound($configuration->id, $fieldBindingId);
                }

                $targetBindingId = $newFieldBindingId ?? $fieldBindingId;
                $targetExternalFieldKey = $newExternalFieldKey ?? $externalFieldKey;

                if ($targetBindingId === $fieldBindingId && $targetExternalFieldKey === $externalFieldKey) {
                    return;
                }

                $this->bindingValidator->assertEligibleBinding($configuration, $targetBindingId);
                $this->bindingValidator->assertExternalFieldKeyInAuthoritativeSnapshot($account, $targetExternalFieldKey);
                $this->assertScopeRules(
                    $account,
                    $configuration,
                    $targetBindingId,
                    $targetExternalFieldKey,
                    $adobeProductAttributeSetId,
                );

                $this->assertNoConflictingMappings(
                    $configuration,
                    $targetBindingId,
                    $targetExternalFieldKey,
                    $adobeProductAttributeSetId,
                    exceptMappingId: $mapping->id,
                );

                $mapping->delete();

                $this->createMapping($configuration, $targetBindingId, $targetExternalFieldKey, $adobeProductAttributeSetId);
            },
        );
    }

    public function remove(
        ConnectorAccount $account,
        string $syncConfigurationId,
        string $fieldBindingId,
        string $externalFieldKey,
        ?string $adobeProductAttributeSetId = null,
    ): SyncConfiguration {
        return $this->mutateLocked(
            $account,
            $syncConfigurationId,
            function (SyncConfiguration $configuration) use ($fieldBindingId, $externalFieldKey, $adobeProductAttributeSetId): void {
                $this->bindingValidator->assertProductsConfiguration($configuration);

                $mapping = $this->findMapping($configuration, $fieldBindingId, $externalFieldKey, $adobeProductAttributeSetId);

                if ($mapping === null) {
                    throw FieldMappingValidationException::mappingNotFound($configuration->id, $fieldBindingId);
                }

                $mapping->delete();
            },
        );
    }

    public function changeScope(
        ConnectorAccount $account,
        string $syncConfigurationId,
        string $fieldBindingId,
        string $externalFieldKey,
        ?string $fromAdobeProductAttributeSetId,
        ?string $toAdobeProductAttributeSetId,
    ): SyncConfiguration {
        return $this->mutateLocked(
            $account,
            $syncConfigurationId,
            function (SyncConfiguration $configuration) use (
                $account,
                $fieldBindingId,
                $externalFieldKey,
                $fromAdobeProductAttributeSetId,
                $toAdobeProductAttributeSetId,
            ): void {
                $this->changeScopeWithinTransaction(
                    $account,
                    $configuration,
                    $fieldBindingId,
                    $externalFieldKey,
                    $fromAdobeProductAttributeSetId,
                    $toAdobeProductAttributeSetId,
                );
            },
        );
    }

    /**
     * @param  list<array<string, mixed>>  $actions
     */
    public function applyBatch(
        ConnectorAccount $account,
        string $syncConfigurationId,
        array $actions,
    ): SyncConfiguration {
        return $this->mutateLocked(
            $account,
            $syncConfigurationId,
            function (SyncConfiguration $configuration) use ($account, $actions): void {
                foreach ($actions as $action) {
                    $type = $action['type'] ?? null;

                    if (! is_string($type)) {
                        throw FieldMappingValidationException::invalidBatchAction();
                    }

                    match ($type) {
                        'confirm' => $this->confirmWithinTransaction(
                            $account,
                            $configuration,
                            (string) $action['field_binding_id'],
                            (string) $action['external_field_key'],
                            isset($action['adobe_product_attribute_set_id'])
                                ? (string) $action['adobe_product_attribute_set_id']
                                : null,
                        ),
                        'change_scope' => $this->changeScopeWithinTransaction(
                            $account,
                            $configuration,
                            (string) $action['field_binding_id'],
                            (string) $action['external_field_key'],
                            isset($action['from_adobe_product_attribute_set_id'])
                                ? (string) $action['from_adobe_product_attribute_set_id']
                                : null,
                            isset($action['to_adobe_product_attribute_set_id'])
                                ? (string) $action['to_adobe_product_attribute_set_id']
                                : null,
                        ),
                        'remove' => $this->removeWithinTransaction(
                            $configuration,
                            (string) $action['field_binding_id'],
                            (string) $action['external_field_key'],
                            isset($action['adobe_product_attribute_set_id'])
                                ? (string) $action['adobe_product_attribute_set_id']
                                : null,
                        ),
                        default => throw FieldMappingValidationException::invalidBatchAction(),
                    };
                }
            },
        );
    }

    /**
     * @param  callable(SyncConfiguration): void  $mutator
     */
    public function mutateLocked(
        ConnectorAccount $account,
        string $syncConfigurationId,
        callable $mutator,
    ): SyncConfiguration {
        return $this->mutationCoordinator->mutateLocked($account, $syncConfigurationId, $mutator);
    }

    private function exactMappingExists(
        SyncConfiguration $configuration,
        string $fieldBindingId,
        string $externalFieldKey,
        ?string $adobeProductAttributeSetId,
    ): bool {
        return $this->scopedQuery($configuration, $adobeProductAttributeSetId)
            ->where('field_binding_id', $fieldBindingId)
            ->where('external_field_key', $externalFieldKey)
            ->exists();
    }

    private function findMapping(
        SyncConfiguration $configuration,
        string $fieldBindingId,
        string $externalFieldKey,
        ?string $adobeProductAttributeSetId,
    ): ?FieldMapping {
        return $this->scopedQuery($configuration, $adobeProductAttributeSetId)
            ->where('field_binding_id', $fieldBindingId)
            ->where('external_field_key', $externalFieldKey)
            ->first();
    }

    private function assertNoConflictingMappings(
        SyncConfiguration $configuration,
        string $fieldBindingId,
        string $externalFieldKey,
        ?string $adobeProductAttributeSetId,
        ?string $exceptMappingId = null,
    ): void {
        $bindingConflict = $this->scopedQuery($configuration, $adobeProductAttributeSetId)
            ->where('field_binding_id', $fieldBindingId)
            ->when($exceptMappingId !== null, fn ($query) => $query->where('id', '!=', $exceptMappingId))
            ->exists();

        if ($bindingConflict) {
            throw FieldMappingConflictException::internalTargetAlreadyMapped($fieldBindingId);
        }

        $externalConflict = $this->scopedQuery($configuration, $adobeProductAttributeSetId)
            ->where('external_field_key', $externalFieldKey)
            ->when($exceptMappingId !== null, fn ($query) => $query->where('id', '!=', $exceptMappingId))
            ->exists();

        if ($externalConflict) {
            throw FieldMappingConflictException::externalFieldAlreadyMapped($externalFieldKey);
        }

        if ($adobeProductAttributeSetId !== null) {
            $this->assertEffectiveExternalKeyInvariant(
                $configuration,
                $fieldBindingId,
                $externalFieldKey,
                $adobeProductAttributeSetId,
                $exceptMappingId,
            );
        }
    }

    private function assertScopeRules(
        ConnectorAccount $account,
        SyncConfiguration $configuration,
        string $fieldBindingId,
        string $externalFieldKey,
        ?string $adobeProductAttributeSetId,
        ?string $exceptMappingId = null,
    ): void {
        if ($adobeProductAttributeSetId === null) {
            return;
        }

        if (FieldMappingGlobalScopeExternalKeyPolicy::isGlobalScopeOnly($externalFieldKey)) {
            throw FieldMappingValidationException::globalScopeOnlyExternalKey($externalFieldKey);
        }

        $this->bindingValidator->assertEligibleAttributeSetScope($account, $configuration, $adobeProductAttributeSetId);
        $this->bindingValidator->assertExternalKeyMemberOfAttributeSet(
            $account,
            $adobeProductAttributeSetId,
            $externalFieldKey,
        );

        $globalDuplicate = FieldMapping::withoutWorkspaceScope()
            ->where('sync_configuration_id', $configuration->id)
            ->whereNull('adobe_product_attribute_set_id')
            ->where('field_binding_id', $fieldBindingId)
            ->where('external_field_key', $externalFieldKey)
            ->when($exceptMappingId !== null, fn ($query) => $query->where('id', '!=', $exceptMappingId))
            ->exists();

        if ($globalDuplicate) {
            throw FieldMappingConflictException::duplicateGlobalMapping($fieldBindingId, $externalFieldKey);
        }
    }

    private function assertEffectiveExternalKeyInvariant(
        SyncConfiguration $configuration,
        string $fieldBindingId,
        string $externalFieldKey,
        string $adobeProductAttributeSetId,
        ?string $exceptMappingId,
    ): void {
        $providerAttributeSetId = $this->bindingValidator->providerAttributeSetIdForScope(
            $configuration,
            $adobeProductAttributeSetId,
        );

        if ($providerAttributeSetId === null) {
            return;
        }

        $hypothetical = FieldMapping::withoutWorkspaceScope()
            ->where('sync_configuration_id', $configuration->id)
            ->with('adobeProductAttributeSet')
            ->when($exceptMappingId !== null, fn ($query) => $query->where('id', '!=', $exceptMappingId))
            ->get()
            ->map(static fn (FieldMapping $mapping): array => [
                'field_binding_id' => $mapping->field_binding_id,
                'external_field_key' => $mapping->external_field_key,
                'attribute_set_scope' => $mapping->adobe_product_attribute_set_id === null
                    ? null
                    : $mapping->adobeProductAttributeSet?->provider_attribute_set_id,
                'option_mappings' => [],
            ])
            ->all();

        $hypothetical[] = [
            'field_binding_id' => $fieldBindingId,
            'external_field_key' => $externalFieldKey,
            'attribute_set_scope' => $providerAttributeSetId,
            'option_mappings' => [],
        ];

        $effective = EffectiveFieldMappingResolver::forAttributeSet($hypothetical, $providerAttributeSetId);
        $externalOwners = [];

        foreach ($effective as $mapping) {
            $key = $mapping['external_field_key'] ?? null;
            $binding = $mapping['field_binding_id'] ?? null;

            if (! is_string($key) || $key === '' || ! is_string($binding) || $binding === '') {
                continue;
            }

            if (isset($externalOwners[$key]) && $externalOwners[$key] !== $binding) {
                throw FieldMappingConflictException::effectiveExternalKeyConflict($key);
            }

            $externalOwners[$key] = $binding;
        }
    }

    private function createMapping(
        SyncConfiguration $configuration,
        string $fieldBindingId,
        string $externalFieldKey,
        ?string $adobeProductAttributeSetId,
    ): void {
        try {
            FieldMapping::withoutWorkspaceScope()->create([
                'id' => (string) Str::uuid(),
                'workspace_id' => $configuration->workspace_id,
                'sync_configuration_id' => $configuration->id,
                'field_binding_id' => $fieldBindingId,
                'external_field_key' => $externalFieldKey,
                'adobe_product_attribute_set_id' => $adobeProductAttributeSetId,
            ]);
        } catch (QueryException $exception) {
            if ($this->constraintViolationClassifier->isInternalTargetConflict($exception)) {
                throw FieldMappingConflictException::internalTargetAlreadyMapped($fieldBindingId, previous: $exception);
            }

            if ($this->constraintViolationClassifier->isExternalFieldConflict($exception)) {
                throw FieldMappingConflictException::externalFieldAlreadyMapped($externalFieldKey, previous: $exception);
            }

            throw $exception;
        }
    }

    /**
     * @return Builder<FieldMapping>
     */
    private function scopedQuery(SyncConfiguration $configuration, ?string $adobeProductAttributeSetId)
    {
        $query = FieldMapping::withoutWorkspaceScope()
            ->where('sync_configuration_id', $configuration->id);

        if ($adobeProductAttributeSetId === null) {
            return $query->whereNull('adobe_product_attribute_set_id');
        }

        return $query->where('adobe_product_attribute_set_id', $adobeProductAttributeSetId);
    }

    private function confirmWithinTransaction(
        ConnectorAccount $account,
        SyncConfiguration $configuration,
        string $fieldBindingId,
        string $externalFieldKey,
        ?string $adobeProductAttributeSetId,
    ): void {
        if ($this->exactMappingExists($configuration, $fieldBindingId, $externalFieldKey, $adobeProductAttributeSetId)) {
            return;
        }

        $this->bindingValidator->assertProductsConfiguration($configuration);
        $this->bindingValidator->assertEligibleBinding($configuration, $fieldBindingId);
        $this->bindingValidator->assertExternalFieldKeyInAuthoritativeSnapshot($account, $externalFieldKey);
        $this->assertScopeRules(
            $account,
            $configuration,
            $fieldBindingId,
            $externalFieldKey,
            $adobeProductAttributeSetId,
        );

        $this->assertNoConflictingMappings(
            $configuration,
            $fieldBindingId,
            $externalFieldKey,
            $adobeProductAttributeSetId,
        );

        $this->createMapping($configuration, $fieldBindingId, $externalFieldKey, $adobeProductAttributeSetId);
    }

    private function changeScopeWithinTransaction(
        ConnectorAccount $account,
        SyncConfiguration $configuration,
        string $fieldBindingId,
        string $externalFieldKey,
        ?string $fromAdobeProductAttributeSetId,
        ?string $toAdobeProductAttributeSetId,
    ): void {
        $this->bindingValidator->assertProductsConfiguration($configuration);

        $mapping = $this->findMapping($configuration, $fieldBindingId, $externalFieldKey, $fromAdobeProductAttributeSetId);

        if ($mapping === null) {
            throw FieldMappingValidationException::mappingNotFound($configuration->id, $fieldBindingId);
        }

        if ($fromAdobeProductAttributeSetId === $toAdobeProductAttributeSetId) {
            return;
        }

        $this->assertScopeRules(
            $account,
            $configuration,
            $fieldBindingId,
            $externalFieldKey,
            $toAdobeProductAttributeSetId,
            exceptMappingId: $mapping->id,
        );

        $this->assertNoConflictingMappings(
            $configuration,
            $fieldBindingId,
            $externalFieldKey,
            $toAdobeProductAttributeSetId,
            exceptMappingId: $mapping->id,
        );

        $mapping->adobe_product_attribute_set_id = $toAdobeProductAttributeSetId;
        $mapping->save();
    }

    private function removeWithinTransaction(
        SyncConfiguration $configuration,
        string $fieldBindingId,
        string $externalFieldKey,
        ?string $adobeProductAttributeSetId,
    ): void {
        $this->bindingValidator->assertProductsConfiguration($configuration);

        $mapping = $this->findMapping($configuration, $fieldBindingId, $externalFieldKey, $adobeProductAttributeSetId);

        if ($mapping === null) {
            throw FieldMappingValidationException::mappingNotFound($configuration->id, $fieldBindingId);
        }

        $mapping->delete();
    }
}
