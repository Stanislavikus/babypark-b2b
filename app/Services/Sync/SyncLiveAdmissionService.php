<?php

namespace App\Services\Sync;

use App\Enums\SyncConfigurationOperationalState;
use App\Enums\SyncDataDomain;
use App\Enums\SyncRunMode;
use App\Enums\SyncRunStatus;
use App\Enums\SyncSemanticOperation;
use App\Jobs\Connectors\SyncLiveRunJob;
use App\Models\ConnectorAccount;
use App\Models\SyncRun;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Workspace\WorkspaceAuthorization;
use App\Support\Connectors\ConnectorSyncSupportResolver;
use App\Support\Sync\Exceptions\SyncConfigurationNotFoundException;
use App\Support\Sync\Exceptions\SyncLiveAdmissionException;
use App\Support\Sync\Exceptions\SyncRuntimeTimingConfigurationException;
use App\Support\Sync\Live\ConnectorLiveRuntimeReadinessResolver;
use App\Support\Sync\Preview\SyncPreviewConfigurationReadinessResolver;
use App\Support\Workspace\WorkspacePermissions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class SyncLiveAdmissionService
{
    public function __construct(
        private readonly WorkspaceAuthorization $authorization,
        private readonly ConnectorSyncSupportResolver $syncSupportResolver,
        private readonly SyncConfigurationMutationCoordinator $mutationCoordinator,
        private readonly SyncPreviewConfigurationReadinessResolver $readinessResolver,
        private readonly SyncRunActiveRecoveryService $activeRecoveryService,
        private readonly SyncRuntimeTimingResolver $timingResolver,
        private readonly ConnectorCategoryMappingSnapshotService $categoryMappingSnapshotService,
        private readonly AdobeProductClassificationSnapshotService $classificationSnapshotService,
        private readonly SyncProductSelectionStore $selectionStore,
        private readonly ConnectorLiveRuntimeReadinessResolver $liveRuntimeReadinessResolver,
    ) {}

    /**
     * @param  list<int|string>|null  $productIds
     */
    public function admit(
        User $actor,
        ConnectorAccount $account,
        string $syncConfigurationId,
        ?array $productIds = null,
        bool $stripRemotePresenceBlockers = false,
    ): SyncRun {
        if (DB::transactionLevel() > 0 && ! app()->environment('testing')) {
            throw new \RuntimeException('Sync live admission must not run inside a nested transaction.');
        }

        $this->assertRuntimeReadyBeforeAdmission($actor, $account);

        $run = null;
        $admissionTiming = null;

        $normalizedProductIds = null;

        if ($productIds !== null) {
            $normalizedProductIds = array_values(array_unique(array_filter(
                array_map(static fn ($id): string => (string) $id, $productIds),
                static fn (string $id): bool => $id !== '',
            )));

            if ($normalizedProductIds === []) {
                throw SyncLiveAdmissionException::previewEvidenceMissing();
            }
        }

        DB::transaction(function () use (
            $actor,
            $account,
            $syncConfigurationId,
            $normalizedProductIds,
            $stripRemotePresenceBlockers,
            &$run,
            &$admissionTiming,
        ): void {
            try {
                $admissionTiming = $this->timingResolver->resolveAdmissionTiming();
            } catch (SyncRuntimeTimingConfigurationException) {
                throw SyncLiveAdmissionException::unsafeTimingConfiguration();
            }

            $lockedWorkspace = Workspace::query()
                ->whereKey($account->workspace_id)
                ->lockForUpdate()
                ->firstOrFail();

            if (! $this->authorization->allows($actor, $lockedWorkspace, WorkspacePermissions::RUN_SYNC_LIVE)) {
                throw SyncLiveAdmissionException::notAuthorized();
            }

            $configuration = $this->mutationCoordinator->lockConfiguration($account, $syncConfigurationId);

            $freshAccount = ConnectorAccount::withoutWorkspaceScope()
                ->where('workspace_id', $account->workspace_id)
                ->where('id', $account->id)
                ->firstOrFail();

            if (! $freshAccount->is_enabled) {
                throw SyncLiveAdmissionException::accountNotEnabled($freshAccount->id);
            }

            if ($configuration->workspace_id !== $freshAccount->workspace_id || $configuration->connector_account_id !== $freshAccount->id) {
                throw SyncConfigurationNotFoundException::forId($syncConfigurationId);
            }

            if ($configuration->operational_state !== SyncConfigurationOperationalState::Enabled) {
                throw SyncLiveAdmissionException::configurationNotEnabled($configuration->id);
            }

            if ($configuration->data_domain !== SyncDataDomain::Products) {
                throw SyncLiveAdmissionException::operationNotSupported();
            }

            if (! $configuration->enabledOperationSet()->contains(SyncSemanticOperation::Export)) {
                throw SyncLiveAdmissionException::operationNotEnabled(SyncSemanticOperation::Export->value);
            }

            if (! $this->syncSupportResolver->supports(
                $freshAccount,
                SyncDataDomain::Products,
                SyncSemanticOperation::Export,
                SyncRunMode::Live,
            )) {
                throw SyncLiveAdmissionException::operationNotSupported();
            }

            if (! $this->readinessResolver->resolve($freshAccount)->isReady($configuration)) {
                throw SyncLiveAdmissionException::attributeSetUnconfigured();
            }

            $this->activeRecoveryService->recoverStaleActiveRuns($configuration->id);

            $activeRunExists = SyncRun::withoutWorkspaceScope()
                ->where('sync_configuration_id', $configuration->id)
                ->whereIn('status', [SyncRunStatus::Queued, SyncRunStatus::Running])
                ->exists();

            if ($activeRunExists) {
                throw SyncLiveAdmissionException::activeRunExists($configuration->id);
            }

            $sourcePreview = SyncRun::withoutWorkspaceScope()
                ->where('workspace_id', $configuration->workspace_id)
                ->where('sync_configuration_id', $configuration->id)
                ->where('mode', SyncRunMode::Preview)
                ->where('semantic_operation', SyncSemanticOperation::Export)
                ->where('status', SyncRunStatus::Completed)
                ->where('configuration_revision', $configuration->configuration_revision)
                ->orderByDesc('completed_at')
                ->orderByDesc('id')
                ->first();

            if ($sourcePreview === null) {
                throw SyncLiveAdmissionException::previewEvidenceMissing();
            }

            $snapshot = is_array($sourcePreview->configuration_snapshot)
                ? $sourcePreview->configuration_snapshot
                : [];

            if ($normalizedProductIds !== null) {
                $snapshot['execution_target'] = [
                    'mode' => 'explicit_products',
                    'product_ids' => $normalizedProductIds,
                ];
            }

            $snapshotCategoryMappingRevision = $snapshot['category_mapping_revision'] ?? null;
            $currentCategoryMappingRevision = $this->categoryMappingSnapshotService->revision(
                $configuration->workspace_id,
                $configuration->connector_account_id,
            );

            if (! is_string($snapshotCategoryMappingRevision)
                || ! hash_equals($currentCategoryMappingRevision, $snapshotCategoryMappingRevision)
            ) {
                throw SyncLiveAdmissionException::previewEvidenceMissing();
            }

            if (
                $stripRemotePresenceBlockers
                && $normalizedProductIds !== null
                && $this->classificationSnapshotService->isApplicable(
                    $freshAccount,
                    $configuration,
                    SyncSemanticOperation::Export,
                )
            ) {
                $snapshot = $this->classificationSnapshotService->patchSnapshotStrippingRemotePresenceBlockersForProducts(
                    $snapshot,
                    $freshAccount,
                    $configuration,
                    $normalizedProductIds,
                );
            } elseif ($this->classificationSnapshotService->isApplicable(
                $freshAccount,
                $configuration,
                SyncSemanticOperation::Export,
            )) {
                $snapshotClassificationRevision = $snapshot['adobe_product_classification_revision'] ?? null;
                $currentClassificationRevision = $this->classificationSnapshotService->revision(
                    $freshAccount,
                    $configuration,
                    SyncSemanticOperation::Export,
                    $this->selectionStore->selectedProductIds($configuration),
                );

                if (! is_string($snapshotClassificationRevision)
                    || ! is_string($currentClassificationRevision)
                    || ! hash_equals($currentClassificationRevision, $snapshotClassificationRevision)
                ) {
                    throw SyncLiveAdmissionException::previewEvidenceMissing();
                }
            }

            $run = SyncRun::withoutWorkspaceScope()->create([
                'id' => (string) Str::uuid(),
                'workspace_id' => $configuration->workspace_id,
                'sync_configuration_id' => $configuration->id,
                'configuration_revision' => $configuration->configuration_revision,
                'mode' => SyncRunMode::Live,
                'semantic_operation' => SyncSemanticOperation::Export,
                'status' => SyncRunStatus::Queued,
                'initiated_by_user_id' => $actor->id,
                'configuration_snapshot' => $snapshot,
                'source_preview_run_id' => $sourcePreview->id,
                'queued_abandon_after' => now()->addSeconds($admissionTiming->queuedUndispatchedGraceSeconds),
            ]);
        });

        if (! $run instanceof SyncRun || $admissionTiming === null) {
            throw new \RuntimeException('Live run was not created during admission.');
        }

        try {
            SyncLiveRunJob::dispatch(
                $account->workspace_id,
                $account->id,
                $run->id,
                $admissionTiming->executionTiming,
            );
        } catch (\Throwable $exception) {
            SyncRun::withoutWorkspaceScope()
                ->where('workspace_id', $account->workspace_id)
                ->where('id', $run->id)
                ->where('status', SyncRunStatus::Queued)
                ->update([
                    'status' => SyncRunStatus::Failed,
                    'completed_at' => now(),
                ]);

            throw SyncLiveAdmissionException::dispatchFailed(previous: $exception);
        }

        SyncRun::withoutWorkspaceScope()
            ->where('workspace_id', $account->workspace_id)
            ->where('id', $run->id)
            ->where('status', SyncRunStatus::Queued)
            ->update([
                'queue_dispatch_confirmed_at' => now(),
            ]);

        return $run->refresh();
    }

    private function assertRuntimeReadyBeforeAdmission(User $actor, ConnectorAccount $account): void
    {
        $workspace = Workspace::query()->whereKey($account->workspace_id)->firstOrFail();

        if (! $this->authorization->allows($actor, $workspace, WorkspacePermissions::RUN_SYNC_LIVE)) {
            throw SyncLiveAdmissionException::notAuthorized();
        }

        $freshAccount = ConnectorAccount::withoutWorkspaceScope()
            ->where('workspace_id', $account->workspace_id)
            ->where('id', $account->id)
            ->firstOrFail();

        if (! $freshAccount->is_enabled) {
            throw SyncLiveAdmissionException::accountNotEnabled($freshAccount->id);
        }

        if (! $this->syncSupportResolver->supports(
            $freshAccount,
            SyncDataDomain::Products,
            SyncSemanticOperation::Export,
            SyncRunMode::Live,
        )) {
            throw SyncLiveAdmissionException::operationNotSupported();
        }

        $readiness = $this->liveRuntimeReadinessResolver->resolve($freshAccount);

        if (! $readiness->isReady($freshAccount->workspace_id, $freshAccount->id)) {
            throw SyncLiveAdmissionException::runtimeNotReady();
        }
    }
}
