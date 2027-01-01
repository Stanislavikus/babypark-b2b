<?php

namespace App\Console\Commands;

use App\Services\Sources\Odoo\Write\OdooWriteOperationRepository;
use Illuminate\Console\Command;

final class SourcesOdooFailStaleWriteOperationsCommand extends Command
{
    protected $signature = 'sources:odoo-fail-stale-write-operations {--minutes=10}';

    protected $description = 'Mark Odoo write journal rows stuck in pending longer than the threshold as failed.';

    public function handle(OdooWriteOperationRepository $operations): int
    {
        $minutes = max(1, (int) $this->option('minutes'));
        $count = $operations->markStalePendingFailed($minutes);
        $this->line("Marked {$count} pending operations as failed.");

        return self::SUCCESS;
    }
}
