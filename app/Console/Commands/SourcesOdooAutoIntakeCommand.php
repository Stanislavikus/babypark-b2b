<?php

namespace App\Console\Commands;

use App\Enums\DataSourceType;
use App\Models\DataSource;
use App\Services\Sources\Odoo\OdooAutoIntakeService;
use Illuminate\Console\Command;

final class SourcesOdooAutoIntakeCommand extends Command
{
    protected $signature = 'sources:odoo-auto-intake {--source=} {--dry-run}';

    protected $description = 'Create platform draft cards from the Odoo new-products queue (auto-intake settings).';

    public function handle(OdooAutoIntakeService $autoIntake): int
    {
        $dryRun = (bool) $this->option('dry-run');

        $query = DataSource::withoutWorkspaceScope()
            ->where('type', DataSourceType::Odoo)
            ->where('is_active', true)
            ->orderBy('id');

        if ($this->option('source')) {
            $query->whereKey($this->option('source'));
        }

        foreach ($query->get() as $source) {
            $result = $autoIntake->runForSource($source, $dryRun);

            if (! $result['ran']) {
                continue;
            }

            $this->line(sprintf(
                'source=%s created=%d skipped=%d failed=%d dry_run=%s',
                $source->id,
                $result['created'],
                $result['skipped'],
                $result['failed'],
                $dryRun ? 'yes' : 'no',
            ));
        }

        return self::SUCCESS;
    }
}
