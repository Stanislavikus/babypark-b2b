<?php

namespace App\Services\Sync;

use App\Enums\ProductChannelTransferDisabledReason;
use App\Enums\ProductChannelWorkbenchPanelState;
use App\Enums\SyncLiveMerchantLifecycleState;
use App\Enums\SyncPreviewMerchantPageState;
use App\Enums\SyncPreviewOutcome;
use App\Enums\SyncRunMode;
use App\Enums\SyncRunStatus;
use App\Enums\SyncSemanticOperation;
use App\Models\ConnectorAccount;
use App\Models\SyncConfiguration;
use App\Models\SyncConfigurationProductSelection;
use App\Models\SyncRun;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Connectors\Transport\TransportConfigurationException;
use App\Support\Sync\Preview\Merchant\SyncPreviewMerchantReadModel;
use App\Support\Sync\ProductChannel\ProductChannelWorkbenchReadModel;
use Illuminate\Support\Facades\DB;

final class ProductChannelWorkbenchReadService
{
    public function __construct(
        private readonly AdobeProductsExportPreviewAuthorizationService $previewAuthorizationService,
        private readonly AdobeProductsExportLiveAuthorizationService $liveAuthorizationService,
        private readonly SyncPreviewMerchantReadService $previewMerchantReadService,
        private readonly SyncLiveMerchantReadService $liveMerchantReadService,
        private readonly SyncPreviewConfigurationAttentionPresenter $configurationAttentionPresenter,
        private readonly SyncPreviewWorklistQuery $worklistQuery,
        private readonly SyncConfigurationLookupService $configurationLookupService,
    ) {}

    public function project(
        User $actor,
        Workspace $workspace,
        string $connectorAccountId,
    ): ProductChannelWorkbenchReadModel {
        $previewEligible = $this->previewAuthorizationService
            ->isEligiblePreviewTarget($actor, $workspace, $connectorAccountId);
        $liveEligible = $this->liveAuthorizationService
            ->isEligibleLiveTarget($actor, $workspace, $connectorAccountId);

        try {
            $previewRead = $previewEligible
                ? $this->previewMerchantReadService->project($actor, $workspace, $connectorAccountId)
                : null;
        } catch (TransportConfigurationException) {
            $previewRead = $this->degradedPreviewReadModel($actor, $workspace, $connectorAccountId);
        }

        try {
            $liveRead = $liveEligible
                ? $this->liveMerchantReadService->project($actor, $workspace, $connectorAccountId)
                : null;
        } catch (TransportConfigurationException) {
            $liveRead = null;
        }

        $configurationId = $previewRead?->configurationId ?? $liveRead?->configurationId;

        $counts = $this->channelOutcomeCounts($workspace, $configurationId, $previewRead?->displayedRunId);

        $previewPageState = $previewRead?->pageState ?? SyncPreviewMerchantPageState::ConfigurationAbsent;
        $configurationChangedSinceRun = ($previewRead?->configurationChangedSinceRun ?? false)
            || ($liveRead?->configurationChangedSinceRun ?? false);
        $hasChannelProductsWithoutRunItem = $counts['not_checked'] > 0
            && $previewRead?->pageState === SyncPreviewMerchantPageState::Completed;

        $configurationAttentionRows = [];
        $configurationAttentionAffectedProductCount = 0;

        if ($previewRead?->pageState === SyncPreviewMerchantPageState::Completed
            && $previewRead->displayedRunId !== null
            && $configurationId !== null) {
            [$configurationAttentionRows, $configurationAttentionAffectedProductCount] = $this
                ->configurationAttention($actor, $workspace, $connectorAccountId, $previewRead->displayedRunId, $configurationId);
        }

        $panelState = $this->resolvePanelState(
            $previewRead,
            $liveRead,
            $configurationChangedSinceRun,
            $hasChannelProductsWithoutRunItem,
        );

        $pollActive = in_array($panelState, [
            ProductChannelWorkbenchPanelState::PreviewQueued,
            ProductChannelWorkbenchPanelState::PreviewRunning,
            ProductChannelWorkbenchPanelState::LiveQueued,
            ProductChannelWorkbenchPanelState::LiveRunning,
        ], true);

        $canStartPreview = $previewRead?->canStartPreview ?? false;
        $canStartLive = $liveRead?->canStartLive ?? false;

        [$canTransfer, $transferDisabledReason] = $this->resolveTransferState(
            $liveEligible,
            $liveRead,
            $previewRead,
            $configurationChangedSinceRun,
            $hasChannelProductsWithoutRunItem,
            $counts,
        );

        $liveCompletedAtLabel = null;
        $liveSynchronizedCount = null;
        $liveNotAppliedCount = null;
        $liveNeedsAttentionCount = null;

        if ($liveRead?->lifecycleState === SyncLiveMerchantLifecycleState::Completed
            && $liveRead->resultPresentationTrusted
            && $liveRead->resultSummary !== null) {
            $summary = $liveRead->resultSummary;
            $liveCompletedAtLabel = $summary->completedAtLabel;
            $liveSynchronizedCount = $summary->synchronizedCount;
            $liveNotAppliedCount = $summary->notAppliedCount;
            $liveNeedsAttentionCount = $summary->needsAttentionCount;
        }

        $completedAtLabel = $previewRead?->resultSummary?->completedAtLabel;

        return new ProductChannelWorkbenchReadModel(
            panelState: $panelState,
            previewPageState: $previewPageState,
            pollActive: $pollActive,
            displayedRunId: $previewRead?->displayedRunId,
            configurationId: $configurationId,
            configurationChangedSinceRun: $configurationChangedSinceRun,
            hasChannelProductsWithoutRunItem: $hasChannelProductsWithoutRunItem,
            totalInChannel: $counts['total'],
            readyCount: $counts['ready'],
            warningCount: $counts['warning'],
            blockedCount: $counts['blocked'],
            notCheckedCount: $counts['not_checked'],
            completedAtLabel: $completedAtLabel,
            canStartPreview: $canStartPreview,
            canStartLive: $canStartLive,
            canTransfer: $canTransfer,
            transferDisabledReason: $transferDisabledReason,
            liveCompletedAtLabel: $liveCompletedAtLabel,
            liveSynchronizedCount: $liveSynchronizedCount,
            liveNotAppliedCount: $liveNotAppliedCount,
            liveNeedsAttentionCount: $liveNeedsAttentionCount,
            configurationAttentionRows: $configurationAttentionRows,
            configurationAttentionAffectedProductCount: $configurationAttentionAffectedProductCount,
            previewEligible: $previewEligible,
            liveEligible: $liveEligible,
        );
    }

    /**
     * @return array{total: int, ready: int, warning: int, blocked: int, not_checked: int}
     */
    private function channelOutcomeCounts(
        Workspace $workspace,
        ?string $configurationId,
        ?string $displayedRunId,
    ): array {
        if ($configurationId === null) {
            return [
                'total' => 0,
                'ready' => 0,
                'warning' => 0,
                'blocked' => 0,
                'not_checked' => 0,
            ];
        }

        $base = SyncConfigurationProductSelection::withoutWorkspaceScope()
            ->where('workspace_id', $workspace->id)
            ->where('sync_configuration_id', $configurationId);

        $total = (clone $base)->count();

        if ($displayedRunId === null || $total === 0) {
            return [
                'total' => $total,
                'ready' => 0,
                'warning' => 0,
                'blocked' => 0,
                'not_checked' => $total,
            ];
        }

        $row = DB::table('sync_configuration_product_selections as scps')
            ->leftJoin('sync_run_items as sri', function ($join) use ($displayedRunId, $workspace): void {
                $join->on('sri.product_id', '=', 'scps.product_id')
                    ->where('sri.sync_run_id', '=', $displayedRunId)
                    ->where('sri.workspace_id', '=', $workspace->id);
            })
            ->where('scps.workspace_id', $workspace->id)
            ->where('scps.sync_configuration_id', $configurationId)
            ->selectRaw('COUNT(*) as total')
            ->selectRaw('SUM(CASE WHEN sri.outcome = ? THEN 1 ELSE 0 END) as ready_count', [SyncPreviewOutcome::Ready->value])
            ->selectRaw('SUM(CASE WHEN sri.outcome = ? THEN 1 ELSE 0 END) as warning_count', [SyncPreviewOutcome::Warning->value])
            ->selectRaw('SUM(CASE WHEN sri.outcome = ? THEN 1 ELSE 0 END) as blocked_count', [SyncPreviewOutcome::Blocked->value])
            ->selectRaw('SUM(CASE WHEN sri.id IS NULL THEN 1 ELSE 0 END) as not_checked_count')
            ->first();

        return [
            'total' => (int) ($row->total ?? $total),
            'ready' => (int) ($row->ready_count ?? 0),
            'warning' => (int) ($row->warning_count ?? 0),
            'blocked' => (int) ($row->blocked_count ?? 0),
            'not_checked' => (int) ($row->not_checked_count ?? 0),
        ];
    }

    /**
     * @return array{0: list<array<string, mixed>>, 1: int}
     */
    private function configurationAttention(
        User $actor,
        Workspace $workspace,
        string $connectorAccountId,
        string $displayedRunId,
        string $configurationId,
    ): array {
        $run = SyncRun::withoutWorkspaceScope()
            ->where('workspace_id', $workspace->id)
            ->where('id', $displayedRunId)
            ->first();

        if ($run === null || ! $this->worklistQuery->isWorklistRenderable($run)) {
            return [[], 0];
        }

        $channelProductIds = SyncConfigurationProductSelection::withoutWorkspaceScope()
            ->where('workspace_id', $workspace->id)
            ->where('sync_configuration_id', $configurationId)
            ->pluck('product_id')
            ->all();

        if ($channelProductIds === []) {
            return [[], 0];
        }

        $items = $this->worklistQuery
            ->baseQuery($workspace, $run)
            ->whereIn('product_id', $channelProductIds)
            ->orderBy('product_id')
            ->get();

        $configuration = SyncConfiguration::withoutWorkspaceScope()
            ->where('workspace_id', $workspace->id)
            ->where('id', $configurationId)
            ->first();

        $rows = $this->configurationAttentionPresenter->presentRows(
            $run,
            $configuration,
            $connectorAccountId,
            $actor,
            $workspace,
            $items,
        );

        return [array_slice($rows, 0, 3), $this->configurationAttentionPresenter->affectedProductCount($items)];
    }

    private function resolvePanelState(
        mixed $previewRead,
        mixed $liveRead,
        bool $configurationChangedSinceRun,
        bool $hasChannelProductsWithoutRunItem,
    ): ProductChannelWorkbenchPanelState {
        if ($liveRead !== null) {
            if ($liveRead->lifecycleState === SyncLiveMerchantLifecycleState::Queued) {
                return ProductChannelWorkbenchPanelState::LiveQueued;
            }

            if ($liveRead->lifecycleState === SyncLiveMerchantLifecycleState::Running) {
                return ProductChannelWorkbenchPanelState::LiveRunning;
            }

            if ($liveRead->lifecycleState === SyncLiveMerchantLifecycleState::Completed
                && $previewRead?->pageState !== SyncPreviewMerchantPageState::Queued
                && $previewRead?->pageState !== SyncPreviewMerchantPageState::Running) {
                return ProductChannelWorkbenchPanelState::LiveCompleted;
            }
        }

        if ($previewRead === null) {
            return ProductChannelWorkbenchPanelState::NeverChecked;
        }

        return match ($previewRead->pageState) {
            SyncPreviewMerchantPageState::Queued => ProductChannelWorkbenchPanelState::PreviewQueued,
            SyncPreviewMerchantPageState::Running => ProductChannelWorkbenchPanelState::PreviewRunning,
            SyncPreviewMerchantPageState::Failed => ProductChannelWorkbenchPanelState::PreviewFailed,
            SyncPreviewMerchantPageState::Completed => ($configurationChangedSinceRun || $hasChannelProductsWithoutRunItem)
                ? ProductChannelWorkbenchPanelState::PreviewStale
                : ProductChannelWorkbenchPanelState::PreviewFresh,
            default => ProductChannelWorkbenchPanelState::NeverChecked,
        };
    }

    /**
     * @param  array{total: int, ready: int, warning: int, blocked: int, not_checked: int}  $counts
     * @return array{0: bool, 1: ?ProductChannelTransferDisabledReason}
     */
    private function resolveTransferState(
        bool $liveEligible,
        mixed $liveRead,
        mixed $previewRead,
        bool $configurationChangedSinceRun,
        bool $hasChannelProductsWithoutRunItem,
        array $counts,
    ): array {
        if (! $liveEligible) {
            return [false, ProductChannelTransferDisabledReason::NoPermission];
        }

        if ($liveRead === null) {
            return [false, ProductChannelTransferDisabledReason::LiveUnsupported];
        }

        if ($liveRead->setupBarrier !== null || $liveRead->currentSetupRequired) {
            return [false, ProductChannelTransferDisabledReason::SetupBarrier];
        }

        if (! $liveRead->liveSupportAvailable) {
            return [false, ProductChannelTransferDisabledReason::LiveUnsupported];
        }

        if (in_array($liveRead->lifecycleState, [
            SyncLiveMerchantLifecycleState::Queued,
            SyncLiveMerchantLifecycleState::Running,
        ], true)
            || ($previewRead?->hasActiveRun ?? false)
            || $liveRead->blockedByActiveRun) {
            return [false, ProductChannelTransferDisabledReason::ActiveRun];
        }

        if ($previewRead?->pageState !== SyncPreviewMerchantPageState::Completed) {
            return [false, ProductChannelTransferDisabledReason::NotChecked];
        }

        if ($configurationChangedSinceRun || $hasChannelProductsWithoutRunItem) {
            return [false, ProductChannelTransferDisabledReason::Stale];
        }

        if (($counts['ready'] + $counts['warning']) < 1) {
            return [false, ProductChannelTransferDisabledReason::NothingReady];
        }

        if (! $liveRead->canStartLive) {
            return [false, ProductChannelTransferDisabledReason::Stale];
        }

        return [true, null];
    }

    private function degradedPreviewReadModel(
        User $actor,
        Workspace $workspace,
        string $connectorAccountId,
    ): ?SyncPreviewMerchantReadModel {
        if (! $this->previewAuthorizationService->isEligiblePreviewTarget($actor, $workspace, $connectorAccountId)) {
            return null;
        }

        $account = ConnectorAccount::withoutWorkspaceScope()
            ->where('workspace_id', $workspace->id)
            ->where('id', $connectorAccountId)
            ->first();

        if (! $account instanceof ConnectorAccount) {
            return null;
        }

        $configuration = $this->configurationLookupService->findProductsDefaultContext($account);

        if ($configuration === null) {
            return null;
        }

        $activeRun = SyncRun::withoutWorkspaceScope()
            ->where('workspace_id', $workspace->id)
            ->where('sync_configuration_id', $configuration->id)
            ->where('mode', SyncRunMode::Preview)
            ->where('semantic_operation', SyncSemanticOperation::Export)
            ->whereIn('status', [SyncRunStatus::Queued, SyncRunStatus::Running])
            ->latest('created_at')
            ->first();

        if ($activeRun !== null) {
            $pageState = $activeRun->status === SyncRunStatus::Running
                ? SyncPreviewMerchantPageState::Running
                : SyncPreviewMerchantPageState::Queued;

            return new SyncPreviewMerchantReadModel(
                pageState: $pageState,
                platformName: '',
                accountName: (string) $account->name,
                accountSetupUsable: true,
                canManageSetup: $this->previewAuthorizationService->canManageSetup($actor, $workspace),
                canStartPreview: false,
                configurationChangedSinceRun: false,
                displayedRunId: $activeRun->id,
                configurationId: $configuration->id,
                resultSummary: null,
                hasActiveRun: true,
            );
        }

        $latestRun = SyncRun::withoutWorkspaceScope()
            ->where('workspace_id', $workspace->id)
            ->where('sync_configuration_id', $configuration->id)
            ->where('mode', SyncRunMode::Preview)
            ->where('semantic_operation', SyncSemanticOperation::Export)
            ->whereIn('status', [SyncRunStatus::Completed, SyncRunStatus::Failed])
            ->latest('finished_at')
            ->latest('created_at')
            ->first();

        if ($latestRun === null) {
            return new SyncPreviewMerchantReadModel(
                pageState: SyncPreviewMerchantPageState::ReadyToPreview,
                platformName: '',
                accountName: (string) $account->name,
                accountSetupUsable: true,
                canManageSetup: $this->previewAuthorizationService->canManageSetup($actor, $workspace),
                canStartPreview: true,
                configurationChangedSinceRun: false,
                displayedRunId: null,
                configurationId: $configuration->id,
                resultSummary: null,
                hasActiveRun: false,
            );
        }

        $pageState = $latestRun->status === SyncRunStatus::Failed
            ? SyncPreviewMerchantPageState::Failed
            : SyncPreviewMerchantPageState::Completed;

        return new SyncPreviewMerchantReadModel(
            pageState: $pageState,
            platformName: '',
            accountName: (string) $account->name,
            accountSetupUsable: true,
            canManageSetup: $this->previewAuthorizationService->canManageSetup($actor, $workspace),
            canStartPreview: true,
            configurationChangedSinceRun: $latestRun->configuration_revision !== $configuration->configuration_revision,
            displayedRunId: $latestRun->id,
            configurationId: $configuration->id,
            resultSummary: null,
            hasActiveRun: false,
        );
    }
}
