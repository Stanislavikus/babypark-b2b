<?php

namespace App\Console\Commands;

use App\Enums\DataSourceType;
use App\Models\DataSource;
use App\Services\Sources\Odoo\OdooAutoIntakeService;
use App\Services\Sources\Odoo\OdooBrandMappingService;
use App\Services\Sources\Odoo\OdooCategoryReader;
use App\Services\Sources\Odoo\OdooProductReader;
use App\Services\Sources\Odoo\OdooSourceReadFromStartService;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Throwable;

final class SourcesOdooReadCommand extends Command
{
    protected $signature = 'sources:odoo-read {--source=} {--scope=} {--dry-run} {--from-start}';

    protected $description = 'Read Odoo products and categories into source records.';

    public function handle(
        OdooProductReader $productReader,
        OdooCategoryReader $categoryReader,
        OdooSourceReadFromStartService $readFromStart,
        OdooAutoIntakeService $autoIntakeService,
        OdooBrandMappingService $brandMapping,
    ): int {
        $dryRun = (bool) $this->option('dry-run');
        $fromStart = (bool) $this->option('from-start');

        try {
            foreach ($this->sources() as $source) {
                if ($fromStart) {
                    $readFromStart->resetTemplateReadCursors($source);
                }

                $counters = $productReader->run($source, $this->option('scope') ?: null, $dryRun)
                    ->merge($categoryReader->run($source, $dryRun));

                if (! $dryRun) {
                    $autoIntakeService->runForSource($source->fresh(), dryRun: false);
                    $brandMapping->fillProducts($source);
                }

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
