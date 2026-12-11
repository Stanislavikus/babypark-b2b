<?php

namespace App\Services\Sync;

use App\Enums\ConnectorStructureRefreshRunStatus;
use App\Models\ConnectorAccount;
use App\Models\ConnectorStructureRefreshRun;
use Illuminate\Support\Carbon;

final class AdobeMagentoStructureRefreshReadService
{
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
        return ConnectorStructureRefreshRun::withoutWorkspaceScope()
            ->where('workspace_id', $account->workspace_id)
            ->where('connector_account_id', $account->id)
            ->where('status', ConnectorStructureRefreshRunStatus::Running)
            ->exists();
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