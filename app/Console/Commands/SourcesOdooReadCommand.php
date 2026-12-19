<?php

namespace App\Console\Commands;

use App\Enums\DataSourceType;
use App\Models\DataSource;
use App\Services\Sources\Odoo\OdooCategoryReader;
use App\Services\Sources\Odoo\OdooProductReader;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Throwable;

final class SourcesOdooReadCommand extends Command
{
    protected $signature = 'sources:odoo-read {--source=} {--scope=} {--dry-run}';

    protected $description = 'Read Odoo products and categories into source records.';

    public function handle(OdooProductReader $productReader, OdooCategoryReader $categoryReader): int
    {
        $dryRun = (bool) $this->option('dry-run');

        try {
            foreach ($this->sources() as $source) {
                $counters = $productReader->run($source, $this->option('scope') ?: null, $dryRun)
                    ->merge($categoryReader->run($source, $dryRun));

                $this->line(sprintf(
                    'source=%s read=%d created=%d changed=%d',
                    $source->id,
                    $counters->read,
                    $counters->created,
                    $counters->changed,
                ));
            }
        } catch (Throwable $exception) {
            report($exception);
            $this->error('Odoo read failed.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /**
     * @return Collection<int, DataSource>
     */
    private function sources()
    {
        $query = DataSource::withoutWorkspaceScope()
            ->where('type', DataSourceType::Odoo)
            ->where('is_active', true)
            ->orderBy('id');

        if ($this->option('source')) {
            $query->whereKey($this->option('source'));
        }

        return $query->get();
    }
}
