<?php

namespace App\Services\Sync;

use App\Models\ConnectorAccount;
use App\Models\FieldMapping;
use App\Models\SyncConfiguration;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Connectors\AuthoritativeExternalOptionChoiceResolver;
use App\Services\Workspace\WorkspaceAuthorization;
use App\Support\Connectors\AdobePaaS\AdobeFieldOptionMappingOptionContext;
use App\Support\Connectors\AdobePaaS\AdobeFieldOptionMappingOptionValidator;
use App\Support\Sync\Exceptions\SyncConfigurationNotFoundException;
use App\Support\Sync\FieldOptionMappingReadModel\FieldOptionMappingReadModel;
use App\Support\Workspace\WorkspacePermissions;
use Illuminate\Auth\Access\AuthorizationException;

final class FieldOptionMappingAuthorizationService
{
    public function __construct(
        private readonly WorkspaceAuthorization $workspaceAuthorization,
        private readonly FieldOptionMappingMutationService $mutationService,
        private readonly FieldOptionMappingReadModelProjector $projector,
        private readonly AuthoritativeExternalOptionChoiceResolver $externalOptionChoiceResolver,
        private readonly FieldOptionMappingOptionValidatorResolver $optionValidatorResolver,
        private readonly AdobeFieldOptionMappingOptionContext $adobeOptionContext,
    ) {}

    public function projectReadModel(
        User $actor,
        string $workspaceId,
        string $connectorAccountId,
        string $syncConfigurationId,
        string $fieldMappingId,
    ): FieldOptionMappingReadModel {
        [$workspace, $account] = $this->resolveConnectorAccount($actor, $workspaceId, $connectorAccountId);

        if (! $this->canRead($actor, $workspace)) {
            throw new AuthorizationException('This action is unauthorized.');
        }

        $this->resolveSyncConfiguration($account, $syncConfigurationId);

        return $this->projector->project($account, $syncConfigurationId, $fieldMappingId);
    }

    public function confirm(
        User $actor,
        string $workspaceId,
        string $connectorAccountId,
        string $syncConfigurationId,
        string $fieldMappingId,
        string $internalOptionKey,
        string $externalOptionValue,
    ): SyncConfiguration {
        [$workspace, $account] = $this->resolveConnectorAccount($actor, $workspaceId, $connectorAccountId);

        if (! $this->canMutate($actor, $workspace)) {
            throw new AuthorizationException('This action is unauthorized.');
        }

        $this->resolveSyncConfiguration($account, $syncConfigurationId);

        return $this->mutationService->confirm(
            $account,
            $syncConfigurationId,
            $fieldMappingId,
            $internalOptionKey,
            $externalOptionValue,
        );
    }

    public function replace(
        User $actor,
        string $workspaceId,
        string $connectorAccountId,
        string $syncConfigurationId,
        string $fieldMappingId,
        string $internalOptionKey,
        string $externalOptionValue,
        ?string $newExternalOptionValue = null,
    ): SyncConfiguration {
        [$workspace, $account] = $this->resolveConnectorAccount($actor, $workspaceId, $connectorAccountId);

        if (! $this->canMutate($actor, $workspace)) {
            throw new AuthorizationException('This action is unauthorized.');
        }

        $this->resolveSyncConfiguration($account, $syncConfigurationId);

        return $this->mutationService->replace(
            $account,
            $syncConfigurationId,
            $fieldMappingId,
            $internalOptionKey,
            $externalOptionValue,
            newExternalOptionValue: $newExternalOptionValue,
        );
    }

    public function remove(
        User $actor,
        string $workspaceId,
        string $connectorAccountId,
        string $syncConfigurationId,
        string $fieldMappingId,
        string $internalOptionKey,
        string $externalOptionValue,
    ): SyncConfiguration {
        [$workspace, $account] = $this->resolveConnectorAccount($actor, $workspaceId, $connectorAccountId);

        if (! $this->canMutate($actor, $workspace)) {
            throw new AuthorizationException('This action is unauthorized.');
        }

        $this->resolveSyncConfiguration($account, $syncConfigurationId);

        return $this->mutationService->remove(
            $account,
            $syncConfigurationId,
            $fieldMappingId,
            $internalOptionKey,
            $externalOptionValue,
        );
    }

    /**
     * @return array<string, string>
     */
    public function searchExternalOptionChoices(
        User $actor,
        string $workspaceId,
        string $connectorAccountId,
        string $syncConfigurationId,
        string $fieldMappingId,
        string $search = '',
    ): array {
        [$workspace, $account] = $this->resolveConnectorAccount($actor, $workspaceId, $connectorAccountId);

        if (! $this->canRead($actor, $workspace)) {
            throw new AuthorizationException('This action is unauthorized.');
        }

        $this->resolveSyncConfiguration($account, $syncConfigurationId);
        $mapping = $this->resolveOwnedFieldMapping($account, $syncConfigurationId, $fieldMappingId);

        if ($this->usesAdobeMetadataOptionCatalog($account)) {
            $metadata = $this->adobeOptionContext->metadataForMapping($account, $mapping);

            return $this->adobeOptionContext->searchChoices(
                $metadata,
                (string) $mapping->external_field_key,
                $search,
            );
        }

        return $this->externalOptionChoiceResolver->searchChoices(
            $account,
            (string) $mapping->external_field_key,
            $search,
        );
    }

    public function externalOptionLabel(
        User $actor,
        string $workspaceId,
        string $connectorAccountId,
        string $syncConfigurationId,
        string $fieldMappingId,
        string $externalOptionValue,
    ): ?string {
        [$workspace, $account] = $this->resolveConnectorAccount($actor, $workspaceId, $connectorAccountId);

        if (! $this->canRead($actor, $workspace)) {
            throw new AuthorizationException('This action is unauthorized.');
        }

        $this->resolveSyncConfiguration($account, $syncConfigurationId);
        $mapping = $this->resolveOwnedFieldMapping($account, $syncConfigurationId, $fieldMappingId);

        if ($this->usesAdobeMetadataOptionCatalog($account)) {
            $metadata = $this->adobeOptionContext->metadataForMapping($account, $mapping);

            return $this->adobeOptionContext->labelForValue(
                $metadata,
                (string) $mapping->external_field_key,
                $externalOptionValue,
            );
        }

        return $this->externalOptionChoiceResolver->labelForValue(
            $account,
            (string) $mapping->external_field_key,
            $externalOptionValue,
        );
    }

    public function removeStale(
        User $actor,
        string $workspaceId,
        string $connectorAccountId,
        string $syncConfigurationId,
        string $fieldMappingId,
        string $fieldOptionMappingId,
    ): SyncConfiguration {
        [$workspace, $account] = $this->resolveConnectorAccount($actor, $workspaceId, $connectorAccountId);

        if (! $this->canMutate($actor, $workspace)) {
            throw new AuthorizationException('This action is unauthorized.');
        }

        $this->resolveSyncConfiguration($account, $syncConfigurationId);

        return $this->mutationService->removeById(
            $account,
            $syncConfigurationId,
            $fieldMappingId,
            $fieldOptionMappingId,
        );
    }

    /**
     * @return array{0: Workspace, 1: ConnectorAccount}
     */
    private function resolveConnectorAccount(User $actor, string $workspaceId, string $connectorAccountId): array
    {
        $workspace = Workspace::query()->find($workspaceId);

        if ($workspace === null) {
            throw new AuthorizationException('This action is unauthorized.');
        }

        $account = ConnectorAccount::withoutWorkspaceScope()
            ->where('workspace_id', $workspaceId)
            ->where('id', $connectorAccountId)
            ->first();

        if ($account === null) {
            throw new AuthorizationException('This action is unauthorized.');
        }

        return [$workspace, $account];
    }

    private function resolveSyncConfiguration(ConnectorAccount $account, string $syncConfigurationId): SyncConfiguration
    {
        $configuration = SyncConfiguration::withoutWorkspaceScope()
            ->where('workspace_id', $account->workspace_id)
            ->where('connector_account_id', $account->id)
            ->where('id', $syncConfigurationId)
            ->first();

        if ($configuration === null) {
            throw SyncConfigurationNotFoundException::forId($syncConfigurationId);
        }

        return $configuration;
    }

    private function resolveOwnedFieldMapping(
        ConnectorAccount $account,
        string $syncConfigurationId,
        string $fieldMappingId,
    ): FieldMapping {
        $mapping = FieldMapping::withoutWorkspaceScope()
            ->where('workspace_id', $account->workspace_id)
            ->where('sync_configuration_id', $syncConfigurationId)
            ->where('id', $fieldMappingId)
            ->first();

        if ($mapping === null) {
            throw new AuthorizationException('This action is unauthorized.');
        }

        return $mapping;
    }

    private function canRead(User $actor, Workspace $workspace): bool
    {
        return $this->workspaceAuthorization->allows($actor, $workspace, WorkspacePermissions::VIEW_SYNC_MAPPINGS)
            || $this->workspaceAuthorization->allows($actor, $workspace, WorkspacePermissions::MANAGE_SYNC_MAPPINGS);
    }

    private function canMutate(User $actor, Workspace $workspace): bool
    {
        return $this->workspaceAuthorization->allows($actor, $workspace, WorkspacePermissions::MANAGE_SYNC_MAPPINGS);
    }

    private function usesAdobeMetadataOptionCatalog(ConnectorAccount $account): bool
    {
        return $this->optionValidatorResolver->resolve($account) instanceof AdobeFieldOptionMappingOptionValidator;
    }
}
