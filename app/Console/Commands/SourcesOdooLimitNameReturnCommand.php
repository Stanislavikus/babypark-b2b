<?php

namespace App\Console\Commands;

use App\Enums\DataSourceType;
use App\Models\DataSource;
use App\Services\Sources\Odoo\Write\OdooNameAutoReturn;
use Illuminate\Console\Command;

final class SourcesOdooLimitNameReturnCommand extends Command
{
    protected $signature = 'sources:odoo-limit-name-return
        {source : Data source UUID}
        {--id=* : Odoo product.template ids of the trial}
        {--all : Take the limit away}';

    protected $description = 'Limit the automatic return of approved names to a few Odoo cards. Does not switch it on.';

    public function handle(OdooNameAutoReturn $names): int
    {
        $source = DataSource::withoutWorkspaceScope()->find($this->argument('source'));
        if ($source === null || $source->type !== DataSourceType::Odoo) {
            $this->error('Odoo data source not found.');

            return self::FAILURE;
        }

        $ids = (array) $this->option('id');
        if (($ids === []) !== (bool) $this->option('all') || array_any($ids, static fn (mixed $id): bool => ! ctype_digit((string) $id))) {
            $this->error('Pass either --id= with whole numbers or --all.');

            return self::FAILURE;
        }

        $names->limitTo($source, $ids === [] ? null : array_values(array_unique(array_map(intval(...), $ids))));
        $this->info($ids === [] ? 'No limit.' : 'Limited to: '.implode(', ', $ids));

        return self::SUCCESS;
    }
}
