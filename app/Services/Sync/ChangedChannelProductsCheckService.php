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
use App\Support\Sync\Preview\ReusesSyncPreviewResults;
use App\Support\Sync\Preview\SyncPreviewConnectorCapabilityResolver;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Cache;

/**
 * Starts a readiness check when products of a channel have changed since the last one (ADR-104).
 * It checks the changed products only, asks no paid service and transfers nothing.
 */
final class ChangedChannelProductsCheckService
{
    /** After a failed check the store may be unreachable, asking every few minutes helps nobody. */
    private const int MINUTES_AFTER_FAILURE = 60;

    /** The store is asked for its settings to notice another structure, products alone are compared without it. */
    private const int MINUTES_BETWEEN_STORE_READS = 60;

    private const int CHUNK = 1000;

    public function __construct(
        private readonly SyncProductSelectionStore $selectionStore,
        private readonly SyncPreviewConfigurationSnapshotBuilder $snapshotBuilder,
        private readonly ProductCheckSignatureService $signatureService,
        private readonly SyncPreviewConnectorCapabilityResolver $capabilityResolver,
        private readonly SyncPreviewResultReuseService $reuseService,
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

        $capability = $account === null ? null : $this->capabilityResolver->resolve($account);

        if ($productIds === [] || ! $capability instanceof ReusesSyncPreviewResults) {
            return 0;
        }

        $snapshot = $this->snapshotBuilder->build($configuration, SyncSemanticOperation::Export);
        $changed = $this->differentFromLastCheck(
            $completed,
            $productIds,
            'input_signature',
            $this->signatureService->signatures($configuration->workspace_id, (string) $account->id, $productIds, $snapshot),
        );

        // The started check compares the structure of the store itself. The mark is set before the store
        // is asked, so a store that does not answer is left alone for the same time.
        if ($changed > 0 || ! Cache::add('channel-structure-compared:'.$configuration->id, true, now()->addMinutes(self::MINUTES_BETWEEN_STORE_READS))) {
            return $changed;
        }

        // Another structure of the store changes the answer of a product nobody touched.
        $signatures = $this->reuseService->signaturesFor(
            $configuration->workspace_id,
            (string) $account->id,
            $productIds,
            $snapshot,
            $capability,
            $capability->prepareRun($configuration->workspace_id, (string) $account->id, $snapshot),
        );

        return $this->differentFromLastCheck(
            $completed,
            $productIds,
            'context_signature',
            array_map(static fn (array $signature): ?string => $signature['context_signature'], $signatures),
        );
    }

    /**
     * @param  list<int>  $productIds
     * @param  'input_signature'|'context_signature'  $column
     * @param  array<int, string|null>  $current
     */
    private function differentFromLastCheck(SyncRun $completed, array $productIds, string $column, array $current): int
    {
        $different = 0;

        foreach (array_chunk($productIds, self::CHUNK) as $chunk) {
            $checked = SyncRunItem::withoutWorkspaceScope()
                ->where('workspace_id', $completed->workspace_id)
                ->where('sync_run_id', $completed->id)
                ->whereIntegerInRaw('product_id', $chunk)
                ->toBase()
                ->pluck($column, 'product_id');

            foreach ($chunk as $productId) {
                if (($checked[$productId] ?? null) === null || $checked[$productId] !== $current[$productId]) {
                    $different++;
                }
            }
        }

        return $different;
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
