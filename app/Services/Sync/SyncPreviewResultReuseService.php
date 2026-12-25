<?php

namespace App\Services\Sync;

use App\Enums\SyncRunMode;
use App\Enums\SyncRunStatus;
use App\Models\SyncConfiguration;
use App\Models\SyncRun;
use App\Models\SyncRunItem;
use App\Support\Sync\Preview\ReusesSyncPreviewResults;
use App\Support\Sync\Preview\SyncPreviewConnectorCapability;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * A check of changed products is still a complete check: every product of the channel has an answer in it (ADR-102).
 * The answer of a product that did not change is taken from the last check instead of being worked out again.
 */
final class SyncPreviewResultReuseService
{
    private const int CHUNK = 500;

    public function __construct(
        private readonly ProductCheckSignatureService $signatureService,
    ) {}

    /**
     * Taken before the products are read: a change during the check makes the next one read the product again.
     *
     * @param  list<string>  $productIds
     * @param  array<string, mixed>  $snapshot
     * @return array<int, array{input_signature: ?string, context_signature: string}>
     */
    public function signaturesFor(
        string $workspaceId,
        string $connectorAccountId,
        array $productIds,
        array $snapshot,
        SyncPreviewConnectorCapability $capability,
        object $runContext,
    ): array {
        if (! $capability instanceof ReusesSyncPreviewResults) {
            return [];
        }

        $classifications = array_column($snapshot['adobe_product_classifications'] ?? [], null, 'product_id');
        $signatures = [];

        foreach ($this->signatureService->signatures($workspaceId, $connectorAccountId, array_map('intval', $productIds), $snapshot) as $productId => $signature) {
            $signatures[$productId] = [
                'input_signature' => $signature,
                'context_signature' => $capability->contextSignature($runContext, $classifications[(string) $productId] ?? null),
            ];
        }

        return $signatures;
    }

    /**
     * @param  list<string>  $productIds
     * @param  array<int, array{input_signature: ?string, context_signature: string}>  $signatures
     * @return list<string> products that still have to be checked
     */
    public function keepUnchanged(SyncRun $run, array $productIds, array $signatures): array
    {
        $previous = $run->only_changed && $signatures !== []
            ? $this->completedRuns($run)->orderByDesc('completed_at')->orderByDesc('id')->first()
            : null;

        if ($previous === null) {
            return $productIds;
        }

        $kept = [];

        foreach (array_chunk($productIds, self::CHUNK) as $chunk) {
            $items = SyncRunItem::withoutWorkspaceScope()
                ->where('workspace_id', $run->workspace_id)
                ->where('sync_run_id', $previous->id)
                ->whereIntegerInRaw('product_id', $chunk)
                ->whereNotNull('input_signature')
                ->toBase()
                ->get(['product_id', 'outcome', 'findings', 'input_signature', 'context_signature']);
            $now = now();
            $rows = [];

            foreach ($items as $item) {
                $current = $signatures[(int) $item->product_id] ?? null;

                if ($current === null
                    || $current['input_signature'] !== $item->input_signature
                    || $current['context_signature'] !== $item->context_signature) {
                    continue;
                }

                $kept[(int) $item->product_id] = true;
                $rows[] = (array) $item + [
                    'id' => (string) Str::uuid(),
                    'workspace_id' => $run->workspace_id,
                    'sync_run_id' => $run->id,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            SyncRunItem::withoutWorkspaceScope()->insert($rows);
        }

        return array_values(array_filter($productIds, static fn (string $id): bool => ! isset($kept[(int) $id])));
    }

    /**
     * Checks of changed products come many times a day. An older one says nothing that the new one does not,
     * unless a transfer refers to it. Checks a person started are never removed.
     */
    public function forgetReplacedRuns(SyncRun $run): void
    {
        DB::transaction(function () use ($run): void {
            // A transfer chooses its check under the same lock.
            SyncConfiguration::withoutWorkspaceScope()->whereKey($run->sync_configuration_id)->lockForUpdate()->first();

            $replaced = $this->completedRuns($run)
                ->where('only_changed', true)
                ->whereNotIn('id', SyncRun::withoutWorkspaceScope()
                    ->where('workspace_id', $run->workspace_id)
                    ->where('sync_configuration_id', $run->sync_configuration_id)
                    ->whereNotNull('source_preview_run_id')
                    ->pluck('source_preview_run_id'))
                ->pluck('id');

            SyncRunItem::withoutWorkspaceScope()->where('workspace_id', $run->workspace_id)->whereIn('sync_run_id', $replaced)->delete();
            SyncRun::withoutWorkspaceScope()->where('workspace_id', $run->workspace_id)->whereIn('id', $replaced)->delete();
        });
    }

    /** Earlier completed checks of the same channel. */
    private function completedRuns(SyncRun $run): Builder
    {
        return SyncRun::withoutWorkspaceScope()
            ->where('workspace_id', $run->workspace_id)
            ->where('sync_configuration_id', $run->sync_configuration_id)
            ->where('mode', SyncRunMode::Preview)
            ->where('semantic_operation', $run->semantic_operation)
            ->where('status', SyncRunStatus::Completed)
            ->whereKeyNot($run->id);
    }
}
