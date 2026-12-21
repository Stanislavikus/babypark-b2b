<?php

namespace App\Console\Commands;

use App\Enums\DataSourceType;
use App\Models\DataSource;
use App\Services\Sources\Odoo\OdooFieldAllowlist;
use App\Services\Sources\Odoo\OdooReadScope;
use Illuminate\Console\Command;
use InvalidArgumentException;

final class SourcesOdooConfigureCommand extends Command
{
    protected $signature = 'sources:odoo-configure {data_source} {--field-map=} {--read-scope=} {--show}';

    protected $description = 'Validate and merge Odoo field_map and read_scope (max_templates caps templates only; use odoo_ids for exact slices).';

    public function handle(): int
    {
        $source = DataSource::withoutWorkspaceScope()->find($this->argument('data_source'));

        if ($source === null) {
            $this->error('Data source not found.');

            return self::FAILURE;
        }

        if ($source->type !== DataSourceType::Odoo) {
            $this->error('Data source is not of type Odoo.');

            return self::FAILURE;
        }

        $settings = is_array($source->settings) ? $source->settings : [];

        if ($this->option('show')) {
            $this->line(json_encode($this->publicSettings($settings), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

            return self::SUCCESS;
        }

        $changed = false;

        if ($this->option('field-map') !== null && $this->option('field-map') !== '') {
            $decoded = json_decode((string) $this->option('field-map'), true);
            if (! is_array($decoded)) {
                $this->error('field-map must be valid JSON object.');

                return self::FAILURE;
            }

            (new OdooFieldAllowlist)->assertFieldMapValid($this->normalizeStringMap($decoded));
            $settings['field_map'] = array_merge(
                is_array($settings['field_map'] ?? null) ? $settings['field_map'] : [],
                $this->normalizeStringMap($decoded),
            );
            $changed = true;
        }

        if ($this->option('read-scope') !== null && $this->option('read-scope') !== '') {
            $decoded = json_decode((string) $this->option('read-scope'), true);
            if (! is_array($decoded)) {
                $this->error('read-scope must be valid JSON object.');

                return self::FAILURE;
            }

            $fieldMap = is_array($settings['field_map'] ?? null) ? $this->normalizeStringMap($settings['field_map']) : [];
            OdooReadScope::assertReadScopeValid($decoded, $fieldMap);
            $settings['read_scope'] = array_merge(
                is_array($settings['read_scope'] ?? null) ? $settings['read_scope'] : [],
                $decoded,
            );
            $changed = true;
        }

        if (! $changed) {
            $this->line('No changes (pass --field-map and/or --read-scope, or use --show).');

            return self::SUCCESS;
        }

        try {
            OdooReadScope::fromDataSourceSettings($settings, $this->normalizeStringMap($settings['field_map'] ?? []));
            (new OdooFieldAllowlist)->assertFieldMapValid($this->normalizeStringMap($settings['field_map'] ?? []));
        } catch (InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $source->settings = $settings;
        $source->save();

        $this->line(json_encode($this->publicSettings($settings), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

        return self::SUCCESS;
    }

    /**
     * @param  array<string, mixed>  $settings
     * @return array<string, mixed>
     */
    private function publicSettings(array $settings): array
    {
        $filtered = $settings;
        unset($filtered['credentials'], $filtered['api_key']);

        return $filtered;
    }

    /**
     * @param  array<mixed, mixed>  $map
     * @return array<string, string>
     */
    private function normalizeStringMap(array $map): array
    {
        $normalized = [];

        foreach ($map as $key => $value) {
            if (is_string($key) && is_string($value)) {
                $normalized[$key] = $value;
            }
        }

        return $normalized;
    }
}
