<?php

namespace App\Services\Sync;

use App\Enums\ConnectorStructureRefreshRunStatus;
use App\Models\ConnectorAccount;
use App\Models\ConnectorStructureRefreshRun;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

final class AdobeMagentoStructureRefreshReadService
{
    public const STALE_RUNNING_MINUTES = 20;

    public const STALE_RUNNING_FAILURE_MESSAGE = 'прервано по таймауту';

    public function latestRun(ConnectorAccount $account): ?ConnectorStructureRefreshRun
    {
        return ConnectorStructureRefreshRun::withoutWorkspaceScope()
            ->where('workspace_id', $account->workspace_id)
            ->where('connector_account_id', $account->id)
            ->orderByDesc('started_at')
            ->first();
    }

    public function isRunning(ConnectorAccount $account): bool
    {
        return $this->activeRunningQuery($account)->exists();
    }

    public function failStaleRunningRuns(ConnectorAccount $account): int
    {
        $stale = ConnectorStructureRefreshRun::withoutWorkspaceScope()
            ->where('workspace_id', $account->workspace_id)
            ->where('connector_account_id', $account->id)
            ->where('status', ConnectorStructureRefreshRunStatus::Running)
            ->where('started_at', '<', now()->subMinutes(self::STALE_RUNNING_MINUTES))
            ->get();

        foreach ($stale as $run) {
            $run->fill([
                'finished_at' => now(),
                'status' => ConnectorStructureRefreshRunStatus::Failed,
                'error_message' => self::STALE_RUNNING_FAILURE_MESSAGE,
            ])->save();
        }

        return $stale->count();
    }

    /**
     * @return Builder<ConnectorStructureRefreshRun>
     */
    private function activeRunningQuery(ConnectorAccount $account): Builder
    {
        return ConnectorStructureRefreshRun::withoutWorkspaceScope()
            ->where('workspace_id', $account->workspace_id)
            ->where('connector_account_id', $account->id)
            ->where('status', ConnectorStructureRefreshRunStatus::Running)
            ->where('started_at', '>=', now()->subMinutes(self::STALE_RUNNING_MINUTES));
    }

    public function isStale(ConnectorAccount $account, int $hours = 24): bool
    {
        $latestSuccess = ConnectorStructureRefreshRun::withoutWorkspaceScope()
            ->where('workspace_id', $account->workspace_id)
            ->where('connector_account_id', $account->id)
            ->where('status', ConnectorStructureRefreshRunStatus::Success)
            ->orderByDesc('finished_at')
            ->first();

        if (! $latestSuccess?->finished_at instanceof Carbon) {
            return true;
        }

        return $latestSuccess->finished_at->lte(now()->subHours($hours));
    }
}
