<?php

namespace App\Services\Sync;

use App\Enums\AdobeProductsExportRunStartResult;
use App\Enums\SyncRunMode;
use App\Enums\SyncRunStatus;
use App\Enums\SyncSemanticOperation;
use App\Models\ConnectorAccount;
use App\Models\SyncConfiguration;
use App\Models\SyncRun;
use App\Models\SyncRunItem;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * Starts a readiness check when products of a channel have changed since the last one (ADR-102).
 * It checks the changed products only, asks no paid service and transfers nothing.
 */
final class ChangedChannelProductsCheckService
{
    /** After a failed check the store may be unreachable, asking every few minutes helps nobody. */
    private const int MINUTES_AFTER_FAILURE = 60;

    private const int CHUNK = 1000;

    public function __construct(
        private readonly SyncProductSelectionStore $selectionStore,
        private readonly SyncPreviewConfigurationSnapshotBuilder $snapshotBuilder,
        private readonly ProductCheckSignatureService $signatureService,
        private readonly AdobeProductsExportRunStarter $runStarter,
    ) {}

    /** A check right after a person changed something on the screen. */
    public function startFor(User $actor, Workspace $workspace, string $connectorAccountId): bool
    {
        try {
            return $this->runStarter->startPreview($actor, $workspace, $connectorAccountId, onlyChanged: true) === AdobeProductsExportRunStartResult::Started;
        } catch (AuthorizationException) {
            return false;
        }
    }

    /** @return int number of changed products a check was started for */
    public function run(SyncConfiguration $configuration): int
    {
        $last = $this->lastRun($configuration);

        // The first check is started by a person: it says that the setup is finished.
        if ($last === null || in_array($last->status, [SyncRunStatus::Queued, SyncRunStatus::Running], true)) {
            return 0;
        }

        if ($last->status === SyncRunStatus::Failed && $last->completed_at?->gt(now()->subMinutes(self::MINUTES_AFTER_FAILURE))) {
            return 0;
        }

        $completed = $last->status === SyncRunStatus::Completed ? $last : $this->lastRun($configuration, SyncRunStatus::Completed);
        // It acts with the rights of the person who started the last check, asked again at every run.
        $actor = $completed?->initiatedByUser;
        $workspace = $configuration->workspace;

        if (! $actor instanceof User || ! $actor->is_active || ! $workspace instanceof Workspace) {
            return 0;
        }

        $changed = $this->changedProductsCount($configuration, $completed);

        return $changed > 0 && $this->startFor($actor, $workspace, (string) $configuration->connector_account_id) ? $changed : 0;
    }

    private function changedProductsCount(SyncConfiguration $configuration, SyncRun $completed): int
    {
        $productIds = $this->selectionStore->selectedProductIds($configuration);
        $account = ConnectorAccount::withoutWorkspaceScope()->with('connectorDefinition')->find($configuration->connector_account_id);

        if ($productIds === [] || $account?->connectorDefinition?->code !== 'adobe_commerce') {
            return 0;
        }

        $current = $this->signatureService->signatures(
            $configuration->workspace_id,
            (string) $configuration->connector_account_id,
            $productIds,
            $this->snapshotBuilder->build($configuration, SyncSemanticOperation::Export),
        );
        $changed = 0;

        foreach (array_chunk($productIds, self::CHUNK) as $chunk) {
            $checked = SyncRunItem::withoutWorkspaceScope()
                ->where('workspace_id', $configuration->workspace_id)
                ->where('sync_run_id', $completed->id)
                ->whereIntegerInRaw('product_id', $chunk)
                ->pluck('input_signature', 'product_id');

            foreach ($chunk as $productId) {
                if (($checked[$productId] ?? null) === null || $checked[$productId] !== $current[$productId]) {
                    $changed++;
                }
            }
        }

        return $changed;
    }

    private function lastRun(SyncConfiguration $configuration, ?SyncRunStatus $status = null): ?SyncRun
    {
        return SyncRun::withoutWorkspaceScope()
            ->where('workspace_id', $configuration->workspace_id)
            ->where('sync_configuration_id', $configuration->id)
            ->where('mode', SyncRunMode::Preview)
            ->where('semantic_operation', SyncSemanticOperation::Export)
            ->when($status !== null, fn ($query) => $query->where('status', $status))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->first();
    }
}
