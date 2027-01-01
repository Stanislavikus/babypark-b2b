<?php

namespace App\Services\Sync;

use App\Enums\SyncConfigurationOperationalState;
use App\Enums\SyncSemanticOperation;
use App\Models\ConnectorAccount;
use App\Models\SyncConfiguration;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Workspace\WorkspaceAuthorization;
use App\Support\Connectors\AdobePaaS\AdobeProductExportExecutionConfiguration;
use App\Support\Connectors\AdobePaaS\AdobeStoreConfigReader;
use App\Support\Connectors\AdobePaaS\StoreView\AdobeStoreView;
use App\Support\Connectors\ConnectorAccountLayerBSetupEligibilityProjection;
use App\Support\Connectors\ConnectorAccountLayerBSetupProjection;
use App\Support\Sync\AdobeProductExportSetup\AdobeProductExportSetupReadModel;
use App\Support\Sync\AdobeProductExportSetup\AdobeProductExportSetupTargetEligibility;
use App\Support\Sync\AdobeProductExportSetup\SyncDataSetupTargetKind;
use App\Support\Sync\AdobeProductExportSetup\SyncDataSetupTargetSummary;
use App\Support\Workspace\WorkspacePermissions;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * Outer authorization boundary for merchant Adobe Products Export setup.
 * Inner setup services remain actor-agnostic.
 */
final class AdobeProductExportSetupAuthorizationService
{
    public function __construct(
        private readonly WorkspaceAuthorization $workspaceAuthorization,
        private readonly ConnectorAccountLayerBSetupProjectionQuery $projectionQuery,
        private readonly SyncConfigurationLookupService $lookupService,
        private readonly AdobeProductExportSetupService $setupService,
        private readonly AdobeProductExportSetupTargetEligibility $targetEligibility,
        private readonly AdobeStoreConfigReader $storeConfigReader,
    ) {}

    public function canAccess(User $actor, Workspace $workspace): bool
    {
        return $this->workspaceAuthorization->allows(
            $actor,
            $workspace,
            WorkspacePermissions::MANAGE_SYNC_CONFIGURATIONS,
        );
    }

    public function isEligibleAdobeProductsExportSetupTarget(
        User $actor,
        Workspace $workspace,
        string $connectorAccountId,
    ): bool {
        if (! $this->canAccess($actor, $workspace)) {
            return false;
        }

        $projection = $this->projectionQuery->resolveEligibility($workspace->id, $connectorAccountId);

        if ($projection === null) {
            return false;
        }

        return $this->targetEligibility->isEligible($projection);
    }

    /**
     * @return list<SyncDataSetupTargetSummary>
     */
    public function listEligibleSetupTargets(User $actor, Workspace $workspace): array
    {
        if (! $this->canAccess($actor, $workspace)) {
            throw new AuthorizationException('This action is unauthorized.');
        }

        $targets = [];

        foreach ($this->projectionQuery->listEligibilityForWorkspace($workspace->id) as $eligibilityProjection) {
            if (! $this->targetEligibility->isEligible($eligibilityProjection)) {
                continue;
            }

            $targets[] = new SyncDataSetupTargetSummary(
                accountId: $eligibilityProjection->id,
                platformName: $eligibilityProjection->platformName,
                accountName: $eligibilityProjection->accountName,
                setupUsable: $eligibilityProjection->isSetupUsable(),
                targetKind: SyncDataSetupTargetKind::AdobeProductsExport,
            );
        }

        return $targets;
    }

    public function projectReadModel(
        User $actor,
        string $workspaceId,
        string $connectorAccountId,
    ): AdobeProductExportSetupReadModel {
        [$workspace, $projection, $eligibilityProjection] = $this->resolveProjectionContext(
            $actor,
            $workspaceId,
            $connectorAccountId,
        );

        if (! $this->canAccess($actor, $workspace)) {
            throw new AuthorizationException('This action is unauthorized.');
        }

        if (! $this->targetEligibility->isEligible($eligibilityProjection)) {
            throw new AuthorizationException('This action is unauthorized.');
        }

        $configuration = $this->lookupService->findProductsDefaultContext(
            $this->accountReference($eligibilityProjection),
        );

        if (! $eligibilityProjection->isSetupUsable()) {
            return $this->buildReadModel(
                projection: $projection,
                configuration: $configuration,
                attributeSets: [],
            );
        }

        $account = $this->resolveConnectorAccountForConnectorExecution($workspaceId, $connectorAccountId);
        $attributeSets = $this->setupService->listAvailableAttributeSets($account);

        return $this->buildReadModel(
            projection: $projection,
            configuration: $configuration,
            attributeSets: $attributeSets,
        );
    }

    public function configureAttributeSet(
        User $actor,
        string $workspaceId,
        string $connectorAccountId,
        int $attributeSetId,
    ): SyncConfiguration {
        $account = $this->authorizedUsableAccount($actor, $workspaceId, $connectorAccountId);

        $this->setupService->validateAttributeSetSelection($account, $attributeSetId);

        // The check of Magento takes time; the permission may be gone meanwhile.
        $this->authorizedUsableAccount($actor, $workspaceId, $connectorAccountId);

        return $this->setupService->persistValidatedAttributeSet($account, $attributeSetId);
    }

    /** @return list<AdobeStoreView> */
    public function otherStoreViews(User $actor, string $workspaceId, string $connectorAccountId): array
    {
        $this->authorizedUsableAccount($actor, $workspaceId, $connectorAccountId);

        return $this->storeConfigReader->readOtherStoreViews($workspaceId, $connectorAccountId);
    }

    /** @return array<string, string> language by store view code */
    public function storeViewLocales(User $actor, string $workspaceId, string $connectorAccountId): array
    {
        $account = $this->authorizedUsableAccount($actor, $workspaceId, $connectorAccountId);

        return AdobeProductExportExecutionConfiguration::storeViewLocalesFrom(
            $this->lookupService->findProductsDefaultContext($account)?->connectorExecutionConfiguration()->payload() ?? [],
        );
    }

    /** @param array<string, string> $locales language by store view code; a store view that is not named gets no texts */
    public function saveStoreViewLocales(User $actor, string $workspaceId, string $connectorAccountId, array $locales): SyncConfiguration
    {
        return $this->setupService->persistStoreViewLocales(
            $this->authorizedUsableAccount($actor, $workspaceId, $connectorAccountId),
            $locales,
        );
    }

    private function authorizedUsableAccount(User $actor, string $workspaceId, string $connectorAccountId): ConnectorAccount
    {
        [$workspace, , $eligibilityProjection] = $this->resolveProjectionContext(
            $actor,
            $workspaceId,
            $connectorAccountId,
        );

        if (! $this->canAccess($actor, $workspace)) {
            throw new AuthorizationException('This action is unauthorized.');
        }

        if (! $this->targetEligibility->isEligible($eligibilityProjection)) {
            throw new AuthorizationException('This action is unauthorized.');
        }

        if (! $eligibilityProjection->isSetupUsable()) {
            throw new AuthorizationException('This action is unauthorized.');
        }

        return $this->resolveConnectorAccountForConnectorExecution($workspaceId, $connectorAccountId);
    }

    /**
     * @return array{
     *     0: Workspace,
     *     1: ConnectorAccountLayerBSetupProjection,
     *     2: ConnectorAccountLayerBSetupEligibilityProjection
     * }
     */
    private function resolveProjectionContext(
        User $actor,
        string $workspaceId,
        string $connectorAccountId,
    ): array {
        [$workspace] = $this->resolveWorkspaceAccount($actor, $workspaceId, $connectorAccountId);

        $projection = $this->projectionQuery->resolve($workspaceId, $connectorAccountId);
        $eligibilityProjection = $this->projectionQuery->resolveEligibility($workspaceId, $connectorAccountId);

        if ($projection === null || $eligibilityProjection === null) {
            throw new AuthorizationException('This action is unauthorized.');
        }

        return [$workspace, $projection, $eligibilityProjection];
    }

    /**
     * @return array{0: Workspace}
     */
    private function resolveWorkspaceAccount(
        User $actor,
        string $workspaceId,
        string $connectorAccountId,
    ): array {
        $workspace = Workspace::query()->find($workspaceId);

        if ($workspace === null) {
            throw new AuthorizationException('This action is unauthorized.');
        }

        $projection = $this->projectionQuery->resolveEligibility($workspaceId, $connectorAccountId);

        if ($projection === null) {
            throw new AuthorizationException('This action is unauthorized.');
        }

        return [$workspace];
    }

    private function accountReference(
        ConnectorAccountLayerBSetupEligibilityProjection $projection,
    ): ConnectorAccount {
        $account = new ConnectorAccount;
        $account->forceFill([
            'id' => $projection->id,
            'workspace_id' => $projection->workspaceId,
        ]);
        $account->exists = true;

        return $account;
    }

    private function resolveConnectorAccountForConnectorExecution(
        string $workspaceId,
        string $connectorAccountId,
    ): ConnectorAccount {
        $account = ConnectorAccount::withoutWorkspaceScope()
            ->where('workspace_id', $workspaceId)
            ->where('id', $connectorAccountId)
            ->first();

        if ($account === null) {
            throw new AuthorizationException('This action is unauthorized.');
        }

        return $account;
    }

    /**
     * @param  list<array{attribute_set_id: int, attribute_set_name: string}>  $attributeSets
     */
    private function buildReadModel(
        ConnectorAccountLayerBSetupProjection $projection,
        ?SyncConfiguration $configuration,
        array $attributeSets,
    ): AdobeProductExportSetupReadModel {
        $exportEnabled = $configuration !== null
            && $configuration->enabledOperationSet()->contains(SyncSemanticOperation::Export);
        $configurationPaused = $configuration !== null
            && $configuration->operational_state === SyncConfigurationOperationalState::Paused;

        $configuredId = $this->resolveConfiguredAttributeSetId($configuration);
        $configuredName = $this->resolveAttributeSetName($attributeSets, $configuredId);
        $configuredStale = $configuredId !== null
            && $projection->setupUsable
            && $configuredName === null;
        $hasValidConfiguredSet = $configuredId !== null && ! $configuredStale;

        $setupRequired = $configuration === null
            || ! $exportEnabled
            || ! $hasValidConfiguredSet;

        $preselected = $projection->setupUsable
            && count($attributeSets) === 1
            ? $attributeSets[0]['attribute_set_id']
            : null;

        return new AdobeProductExportSetupReadModel(
            account: $projection,
            availableAttributeSets: $attributeSets,
            configuredAttributeSetId: $configuredId,
            configuredAttributeSetName: $configuredName,
            configuredSetStale: $configuredStale,
            setupRequired: $setupRequired,
            preselectedAttributeSetId: $preselected,
            exportEnabled: $exportEnabled,
            configurationPaused: $configurationPaused,
        );
    }

    private function resolveConfiguredAttributeSetId(?SyncConfiguration $configuration): ?int
    {
        if ($configuration === null) {
            return null;
        }

        try {
            return AdobeProductExportExecutionConfiguration::fromPayload(
                $configuration->connectorExecutionConfiguration()->payload(),
            )->attributeSetId;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @param  list<array{attribute_set_id: int, attribute_set_name: string}>  $attributeSets
     */
    private function resolveAttributeSetName(array $attributeSets, ?int $attributeSetId): ?string
    {
        if ($attributeSetId === null) {
            return null;
        }

        foreach ($attributeSets as $attributeSet) {
            if (($attributeSet['attribute_set_id'] ?? null) === $attributeSetId) {
                return $attributeSet['attribute_set_name'] ?? null;
            }
        }

        return null;
    }
}
