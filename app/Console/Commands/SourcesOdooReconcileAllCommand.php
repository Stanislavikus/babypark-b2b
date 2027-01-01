<?php

namespace App\Console\Commands;

use App\Enums\DataSourceType;
use App\Enums\SourceSyncCursorState;
use App\Jobs\Sources\OdooReconcileJob;
use App\Models\ConnectorAccount;
use App\Models\DataSource;
use App\Models\SourceSyncCursor;
use App\Services\Sources\Odoo\OdooSourceSettings;
use Illuminate\Console\Command;

final class SourcesOdooReconcileAllCommand extends Command
{
    protected $signature = 'sources:odoo-reconcile-all';

    protected $description = 'Dispatch nightly Odoo reconcile jobs for active sources.';

    public function handle(): int
    {
        DataSource::withoutWorkspaceScope()
            ->where('type', DataSourceType::Odoo)
            ->where('is_active', true)
            ->orderBy('id')
            ->each(function (DataSource $source): void {
                if ($this->shouldSkip($source)) {
                    return;
                }

                OdooReconcileJob::dispatch((string) $source->id);
            });

        return self::SUCCESS;
    }

    private function shouldSkip(DataSource $source): bool
    {
        try {
            $settings = OdooSourceSettings::from($source);
        } catch (\Throwable) {
            return true;
        }

        $account = ConnectorAccount::withoutWorkspaceScope()
            ->whereKey($settings->connectorAccountId)
            ->where('workspace_id', $source->workspace_id)
            ->where('is_enabled', true)
            ->exists();

        if (! $account) {
            return true;
        }

        return SourceSyncCursor::withoutWorkspaceScope()
            ->where('workspace_id', $source->workspace_id)
            ->where('data_source_id', $source->id)
            ->whereIn('state', [SourceSyncCursorState::AuthFailed, SourceSyncCursorState::Paused])
            ->exists();
    }
}
