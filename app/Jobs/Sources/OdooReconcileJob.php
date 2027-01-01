<?php

namespace App\Jobs\Sources;

use App\Enums\DataSourceType;
use App\Enums\SourceSyncCursorState;
use App\Models\DataSource;
use App\Models\SourceSyncCursor;
use App\Services\Sources\Odoo\OdooReconciler;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

final class OdooReconcileJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    /** The default queue stops a job after 60 seconds, which is not enough to list a large catalogue. */
    public int $timeout = 900;

    public bool $failOnTimeout = true;

    public function __construct(
        private readonly string $dataSourceId,
    ) {
        $this->onConnection('database_connectors');
        $this->onQueue('connectors');
    }

    public function handle(OdooReconciler $reconciler): void
    {
        $source = DataSource::withoutWorkspaceScope()->whereKey($this->dataSourceId)->first();

        if ($source === null || $source->type !== DataSourceType::Odoo || ! $source->is_active) {
            return;
        }

        if ($this->sourceInAuthFailed($source)) {
            return;
        }

        $reconciler->run($source, false);
    }

    private function sourceInAuthFailed(DataSource $source): bool
    {
        return SourceSyncCursor::withoutWorkspaceScope()
            ->where('workspace_id', $source->workspace_id)
            ->where('data_source_id', $source->id)
            ->where('state', SourceSyncCursorState::AuthFailed)
            ->exists();
    }
}
