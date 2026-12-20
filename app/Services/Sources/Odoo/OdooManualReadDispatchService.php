<?php

namespace App\Services\Sources\Odoo;

use App\Enums\SourceSyncCursorState;
use App\Jobs\Sources\OdooReadJob;
use App\Models\DataSource;
use App\Models\SourceSyncCursor;
use Illuminate\Support\Facades\Cache;

final class OdooManualReadDispatchService
{
    public function canDispatchNow(DataSource $dataSource): bool
    {
        if (! $dataSource->is_active) {
            return false;
        }

        if ($this->hasActiveCursorLock($dataSource)) {
            return false;
        }

        $key = $this->rateLimitKey($dataSource);

        return ! Cache::has($key);
    }

    public function dispatch(DataSource $dataSource): void
    {
        if (! $this->canDispatchNow($dataSource)) {
            throw new \RuntimeException(__('odoo.health.read_now.blocked'));
        }

        Cache::put($this->rateLimitKey($dataSource), true, now()->addMinute());
        OdooReadJob::dispatch((string) $dataSource->id, null);
    }

    private function hasActiveCursorLock(DataSource $dataSource): bool
    {
        foreach ([OdooProductReader::SCOPE_TEMPLATE, OdooProductReader::SCOPE_VARIANT] as $scope) {
            $row = SourceSyncCursor::withoutWorkspaceScope()
                ->where('workspace_id', $dataSource->workspace_id)
                ->where('data_source_id', $dataSource->id)
                ->where('scope', $scope)
                ->first();

            if ($row === null) {
                continue;
            }

            if ($row->lock_token !== null && $row->locked_until !== null && $row->locked_until->isFuture()) {
                return true;
            }

            if ($row->state === SourceSyncCursorState::Running) {
                return true;
            }
        }

        return false;
    }

    private function rateLimitKey(DataSource $dataSource): string
    {
        return 'odoo_manual_read:'.$dataSource->id;
    }
}
