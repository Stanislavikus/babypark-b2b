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

    public function __construct(
        private readonly string $dataSourceId,
    ) {}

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
