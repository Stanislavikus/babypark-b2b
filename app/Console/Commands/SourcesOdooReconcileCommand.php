<?php

namespace App\Console\Commands;

use App\Enums\DataSourceType;
use App\Models\DataSource;
use App\Services\Sources\Odoo\OdooReconciler;
use Illuminate\Console\Command;
use Throwable;

final class SourcesOdooReconcileCommand extends Command
{
    protected $signature = 'sources:odoo-reconcile {--source=} {--dry-run}';

    protected $description = 'Reconcile Odoo catalog listings with stored source records.';

    public function handle(OdooReconciler $reconciler): int
    {
        $dryRun = (bool) $this->option('dry-run');

        try {
            $query = DataSource::withoutWorkspaceScope()
                ->where('type', DataSourceType::Odoo)
                ->where('is_active', true)
                ->orderBy('id');

            if ($this->option('source')) {
                $query->whereKey($this->option('source'));
            }

            foreach ($query->get() as $source) {
                $counters = $reconciler->run($source, $dryRun);
                $this->line(sprintf('source=%s changed=%d', $source->id, $counters->changed));
            }
        } catch (Throwable $exception) {
            report($exception);
            $this->error('Odoo reconcile failed.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
