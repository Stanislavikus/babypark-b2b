<?php

namespace App\Services\Sources\Odoo;

use App\Enums\SourceSyncCursorState;
use App\Jobs\Sources\OdooReadJob;
use App\Models\DataSource;
use App\Models\SourceSyncCursor;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Sources\Odoo\Exceptions\OdooIntakeValidationException;
use Illuminate\Support\Facades\Cache;

final class OdooManualReadDispatchService
{
    public function __construct(
        private readonly OdooConnectorAccess $access,
    ) {}

    public function canDispatchNow(DataSource $dataSource): bool
    {
        if (! $dataSource->is_active) {
            return false;
        }

        if ($this->hasActiveCursorLock($dataSource)) {
            return false;
        }

        return ! Cache::has($this->rateLimitKey($dataSource));
    }

    public function dispatch(User $user, Workspace $workspace, DataSource $dataSource): void
    {
        $this->access->assertCanManage($user, $workspace);

        if (! $dataSource->is_active || $this->hasActiveCursorLock($dataSource)) {
            throw new OdooIntakeValidationException(__('odoo.health.read_now.blocked'));
        }

        if (! Cache::add($this->rateLimitKey($dataSource), true, now()->addMinute())) {
            throw new OdooIntakeValidationException(__('odoo.health.read_now.rate_limited'));
        }

        OdooReadJob::dispatch((string) $dataSource->id, null);
    }

    public function dispatchFromStart(User $user, Workspace $workspace, DataSource $dataSource, OdooSourceReadFromStartService $fromStart): void
    {
        $this->access->assertCanManage($user, $workspace);

        if (! $dataSource->is_active || $this->hasActiveCursorLock($dataSource)) {
            throw new OdooIntakeValidationException(__('odoo.health.read_now.blocked'));
        }

        if (! Cache::add($this->rateLimitKey($dataSource), true, now()->addMinute())) {
            throw new OdooIntakeValidationException(__('odoo.health.read_now.rate_limited'));
        }

        $fromStart->resetTemplateReadCursors($dataSource);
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
