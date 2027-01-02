<?php

namespace App\Console\Commands;

use App\Enums\DataSourceType;
use App\Models\DataSource;
use App\Services\Sources\Odoo\Write\OdooStatusRecheck;
use Illuminate\Console\Command;

final class SourcesOdooRecheckStatusCommand extends Command
{
    protected $signature = 'sources:odoo-recheck-status {--held : Only products whose status is held}';

    protected $description = 'Compare the status and the Magento sections of the products Odoo may receive, and send what differs.';

    public function handle(OdooStatusRecheck $recheck): int
    {
        foreach (DataSource::withoutWorkspaceScope()->where('type', DataSourceType::Odoo)->get() as $source) {
            $this->line($source->id.': '.$recheck->run($source, (bool) $this->option('held')));
        }

        return self::SUCCESS;
    }
}
