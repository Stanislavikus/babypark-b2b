<?php

namespace App\Services\Sync;

use App\Models\AdobeProductAttributeSet;
use App\Models\ConnectorAccount;
use App\Models\FieldBinding;
use App\Models\FieldMapping;
use App\Models\SyncConfiguration;
use App\Services\Fields\FieldCardChangedException;
use App\Support\Fields\MeasureUnits;
use App\Support\Fields\OpenForm;
use App\Support\Sync\EffectiveFieldMappingResolver;
use App\Support\Sync\Exceptions\FieldMappingConflictException;
use App\Support\Sync\Exceptions\FieldMappingValidationException;
use App\Support\Sync\FieldMappingGlobalScopeExternalKeyPolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use InvalidArgumentException;

final class FieldMappingMutationService
{
    public function __construct(
        private readonly SyncConfigurationMutationCoordinator $mutationCoordinator,
        private readonly FieldMappingBindingValidator $bindingValidator,
        private readonly FieldMappingConstraintViolationClassifier $constraintViolationClassifier,
        private readonly ChannelUnitService $units,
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

                $pendingProvider = $adobeProductAttributeSetId === null
                    ? null
                    : $this->bindingValidator->providerAttributeSetIdForScope($configuration, $adobeProductAttributeSetId);
                $this->assertInvariantI3(
                    $configuration,
                    $this->providerSetIdsForPendingWrite($account, $configuration, $adobeProductAttributeSetId),
                    null,
                    $targetBindingId,
                    $targetExternalFieldKey,
                    $pendingProvider,
                );

                $this->createMapping($configuration, $targetBindingId, $targetExternalFieldKey, $adobeProductAttributeSetId);
            },
        );
    }

    /**
     * The unit a person chose for the attribute, for all its sets: an attribute is one in the whole shop. Null means no choice: the attribute
     * gets the unit it states itself.
     *
     * @param  string|false|null  $seen  the choice the person saw before making a new one; false when nobody was looking
     *
     * @throws FieldCardChangedException when somebody else has chosen another unit meanwhile
     */
    public function setExternalUnit(ConnectorAccount $account, string $syncConfigurationId, string $fieldBindingId, string $externalFieldKey, ?string $unit, string|false|null $seen = false): SyncConfiguration
    {
        if ($unit !== null && ! MeasureUnits::has($unit)) {
            throw new InvalidArgumentException("Unknown unit of measure [{$unit}].");
        }

        return $this->mutateLocked($account, $syncConfigurationId, function (SyncConfiguration $configuration) use ($fieldBindingId, $externalFieldKey, $unit, $seen): void {
            $mappings = FieldMapping::withoutWorkspaceScope()->where('sync_configuration_id', $configuration->id)
                ->where('field_binding_id', $fieldBindingId)->where('external_field_key', $externalFieldKey)->lockForUpdate()->get();
            if ($mappings->isEmpty()) {
                throw FieldMappingValidationException::mappingNotFound($configuration->id, $fieldBindingId);
            }
            if ($seen !== false) {
                $changedByOthers = OpenForm::conflicts(['external_unit' => $unit], ['external_unit' => $seen], ['external_unit' => $mappings->first()->external_unit]);
                if ($changedByOthers !== []) {
                    throw new FieldCardChangedException($changedByOthers);
                }
            }
            $own = $unit === null ? null : FieldBinding::withoutWorkspaceScope()->with(['fieldDefinition' => static fn ($query) => $query->withoutGlobalScopes()])->find($fieldBindingId)?->fieldDefinition?->measureUnit();
            if ($own !== null && ! MeasureUnits::isConvertible($own, $unit)) {
                throw new InvalidArgumentException("A number in [{$own}] cannot be sent in [{$unit}].");
            }
            $unit = $this->units->isSetByShop($externalFieldKey) ? null : $unit;
            $mappings->each(static fn (FieldMapping $mapping) => $mapping->update(['external_unit' => $unit]));
        });
    }

    /**
     * Maps a field to an attribute, or moves its mapping to another one, together with the unit the person chose. All of it or nothing.
     *
     * @param  array{unit: ?string, seen: ?string}|null  $choice  null when the person left the unit as it was
     */
    public function link(ConnectorAccount $account, string $syncConfigurationId, string $fieldBindingId, ?string $currentExternalFieldKey, string $externalFieldKey, ?string $adobeProductAttributeSetId, ?array $choice): SyncConfiguration
    {
        return $this->mutateLocked($account, $syncConfigurationId, function () use ($account, $syncConfigurationId, $fieldBindingId, $currentExternalFieldKey, $externalFieldKey, $adobeProductAttributeSetId, $choice): void {
            $currentExternalFieldKey === null
                ? $this->confirm($account, $syncConfigurationId, $fieldBindingId, $externalFieldKey, $adobeProductAttributeSetId)
                : $this->replace($account, $syncConfigurationId, $fieldBindingId, $currentExternalFieldKey, newExternalFieldKey: $externalFieldKey, adobeProductAttributeSetId: $adobeProductAttributeSetId);
            if ($choice !== null) {
                $this->setExternalUnit($account, $syncConfigurationId, $fieldBindingId, $externalFieldKey, $choice['unit'], $choice['seen']);
            }
        });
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
                $this->removeWithinTransaction(
                    $configuration,
                    $fieldBindingId,
                    $externalFieldKey,
                    $adobeProductAttributeSetId,
                );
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
     * Applies mapping mutations in deterministic order: remove, change_scope, confirm.
     *
     * @param  list<array<string, mixed>>  $actions
     */
    public function applyBatch(
        ConnectorAccount $account,
        string $syncConfigurationId,
        array $actions,
    ): SyncConfiguration {
        $actions = $this->sortBatchActions($actions);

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
                            $this->requireBatchString($action, 'field_binding_id'),
                            $this->requireBatchString($action, 'external_field_key'),
                            isset($action['adobe_product_attribute_set_id'])
                                ? (string) $action['adobe_product_attribute_set_id']
                                : null,
                        ),
                        'change_scope' => $this->changeScopeWithinTransaction(
                            $account,
                            $configuration,
                            $this->requireBatchString($action, 'field_binding_id'),
                            $this->requireBatchString($action, 'external_field_key'),
                            isset($action['from_adobe_product_attribute_set_id'])
                                ? (string) $action['from_adobe_product_attribute_set_id']
                                : null,
                            isset($action['to_adobe_product_attribute_set_id'])
                                ? (string) $action['to_adobe_product_attribute_set_id']
                                : null,
                        ),
                        'remove' => $this->removeWithinTransaction(
                            $configuration,
                            $this->requireBatchString($action, 'field_binding_id'),
                            $this->requireBatchString($action, 'external_field_key'),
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
     * @param  list<array<string, mixed>>  $actions
     * @return list<array<string, mixed>>
     */
    private function sortBatchActions(array $actions): array
    {
        $priority = [
            'remove' => 0,
            'change_scope' => 1,
            'confirm' => 2,
        ];

        usort(
            $actions,
            static function (array $left, array $right) use ($priority): int {
                $leftType = is_string($left['type'] ?? null) ? $left['type'] : '';
                $rightType = is_string($right['type'] ?? null) ? $right['type'] : '';

                return ($priority[$leftType] ?? 99) <=> ($priority[$rightType] ?? 99);
            },
        );

        return $actions;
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

    /**
     * @param  list<int>  $providerAttributeSetIds
     */
    private function assertInvariantI3(
        SyncConfiguration $configuration,
        array $providerAttributeSetIds,
        ?string $exceptMappingId,
        string $fieldBindingId,
        string $externalFieldKey,
        ?int $pendingProviderScope,
    ): void {
        $snapshot = $this->mappingSnapshotRows($configuration, $exceptMappingId);
        $snapshot[] = [
            'field_binding_id' => $fieldBindingId,
            'external_field_key' => $externalFieldKey,
            'attribute_set_scope' => $pendingProviderScope,
            'option_mappings' => [],
        ];

        foreach ($providerAttributeSetIds as $providerSetId) {
            $effective = EffectiveFieldMappingResolver::forAttributeSet($snapshot, $providerSetId);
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
    }

    /** @return list<int> */
    private function liveProviderAttributeSetIds(ConnectorAccount $account): array
    {
        return AdobeProductAttributeSet::withoutWorkspaceScope()
            ->where('workspace_id', $account->workspace_id)
            ->where('connector_account_id', $account->id)
            ->whereNull('missing_since')
            ->orderBy('provider_attribute_set_id')
            ->pluck('provider_attribute_set_id')
            ->map(static fn ($id): int => (int) $id)
            ->all();
    }

    /**
     * @return list<array{
     *     field_binding_id: string,
     *     external_field_key: string,
     *     attribute_set_scope: ?int,
     *     option_mappings: list<array<string, string>>
     * }>
     */
    private function mappingSnapshotRows(SyncConfiguration $configuration, ?string $exceptMappingId = null): array
    {
        return FieldMapping::withoutWorkspaceScope()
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
    }

    /**
     * @return list<int>
     */
    private function providerSetIdsForPendingWrite(
        ConnectorAccount $account,
        SyncConfiguration $configuration,
        ?string $adobeProductAttributeSetId,
        ?string $fromAdobeProductAttributeSetId = null,
    ): array {
        if ($adobeProductAttributeSetId === null) {
            return $this->liveProviderAttributeSetIds($account);
        }

        $toProvider = $this->bindingValidator->providerAttributeSetIdForScope($configuration, $adobeProductAttributeSetId);
        $fromProvider = $fromAdobeProductAttributeSetId === null
            ? null
            : $this->bindingValidator->providerAttributeSetIdForScope($configuration, $fromAdobeProductAttributeSetId);

        $ids = array_filter([$toProvider, $fromProvider]);

        return array_values(array_unique($ids));
    }

    /**
     * @param  array<string, mixed>  $action
     */
    private function requireBatchString(array $action, string $key): string
    {
        $value = $action[$key] ?? null;

        if (! is_string($value) || $value === '') {
            throw FieldMappingValidationException::invalidBatchAction();
        }

        return $value;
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
                'external_unit' => $this->units->chosen($configuration->id, $fieldBindingId, $externalFieldKey),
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

        $pendingProvider = $adobeProductAttributeSetId === null
            ? null
            : $this->bindingValidator->providerAttributeSetIdForScope($configuration, $adobeProductAttributeSetId);
        $this->assertInvariantI3(
            $configuration,
            $this->providerSetIdsForPendingWrite($account, $configuration, $adobeProductAttributeSetId),
            null,
            $fieldBindingId,
            $externalFieldKey,
            $pendingProvider,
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

        $pendingProvider = $toAdobeProductAttributeSetId === null
            ? null
            : $this->bindingValidator->providerAttributeSetIdForScope($configuration, $toAdobeProductAttributeSetId);
        $this->assertInvariantI3(
            $configuration,
            $this->providerSetIdsForPendingWrite(
                $account,
                $configuration,
                $toAdobeProductAttributeSetId,
                $fromAdobeProductAttributeSetId,
            ),
            $mapping->id,
            $fieldBindingId,
            $externalFieldKey,
            $pendingProvider,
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

        if ($adobeProductAttributeSetId !== null) {
            $providerSetId = $this->bindingValidator->providerAttributeSetIdForScope(
                $configuration,
                $adobeProductAttributeSetId,
            );

            if ($providerSetId !== null) {
                $this->assertInvariantI3AfterRemove($configuration, $mapping->id, $providerSetId);
            }
        }

        $mapping->delete();
    }

    private function assertInvariantI3AfterRemove(
        SyncConfiguration $configuration,
        string $removedMappingId,
        int $providerSetId,
    ): void {
        $snapshot = $this->mappingSnapshotRows($configuration, $removedMappingId);
        $effective = EffectiveFieldMappingResolver::forAttributeSet($snapshot, $providerSetId);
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
}
