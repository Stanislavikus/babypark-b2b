<?php

namespace App\Console\Commands;

use App\Enums\DataSourceType;
use App\Models\DataSource;
use App\Services\Sources\Odoo\Write\OdooNameAutoReturn;
use Illuminate\Console\Command;
use InvalidArgumentException;

final class SourcesOdooTryNameReturnCommand extends Command
{
    protected $signature = 'sources:odoo-try-name-return
        {source : Data source UUID}
        {--id=* : Odoo product.template ids, nothing is sent without them}';

    protected $description = 'Send approved names to the named Odoo cards once. The automatic return stays off.';

    public function handle(OdooNameAutoReturn $names): int
    {
        $source = DataSource::withoutWorkspaceScope()->find($this->argument('source'));
        if ($source === null || $source->type !== DataSourceType::Odoo) {
            $this->error('Odoo data source not found.');

            return self::FAILURE;
        }

        try {
            // One wrong id refuses the whole list.
            $sent = $names->trial($source, array_map(static fn (mixed $id): int => ctype_digit((string) $id) ? (int) $id : 0, (array) $this->option('id')));
        } catch (InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }
        $this->info('Names sent: '.$sent);

        return self::SUCCESS;
    }
}
