<?php

namespace App\Console\Commands;

use App\Enums\DataSourceType;
use App\Models\DataSource;
use App\Services\Sources\Odoo\OdooWriteScope;
use Illuminate\Console\Command;
use InvalidArgumentException;

final class SourcesOdooConfigureWriteScopeCommand extends Command
{
    protected $signature = 'sources:odoo-configure-write-scope
        {--source= : Data source UUID}
        {--ids=* : Allowed Odoo product.template ids}';

    protected $description = 'Configure Odoo write_scope.odoo_ids (empty list means writes are forbidden).';

    public function handle(): int
    {
        $sourceId = $this->option('source');
        if (! is_string($sourceId) || $sourceId === '') {
            $this->error('Pass --source=');

            return self::FAILURE;
        }

        $source = DataSource::withoutWorkspaceScope()->find($sourceId);
        if ($source === null || $source->type !== DataSourceType::Odoo) {
            $this->error('Odoo data source not found.');

            return self::FAILURE;
        }

        $ids = [];
        foreach ((array) $this->option('ids') as $raw) {
            if (is_string($raw) && ctype_digit($raw)) {
                $ids[] = (int) $raw;
            } elseif (is_int($raw)) {
                $ids[] = $raw;
            }
        }

        try {
            $scope = OdooWriteScope::assertValid(['odoo_ids' => $ids]);
        } catch (InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $settings = is_array($source->settings) ? $source->settings : [];
        $settings['write_scope'] = array_merge(
            is_array($settings['write_scope'] ?? null) ? $settings['write_scope'] : [],
            $scope,
        );
        $source->settings = $settings;
        $source->save();

        $this->line(json_encode($settings['write_scope'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

        return self::SUCCESS;
    }
}
