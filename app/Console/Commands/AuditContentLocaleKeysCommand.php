<?php

namespace App\Console\Commands;

use App\Services\Localization\ContentLocaleResolver;
use App\Services\Localization\LocalizedKeyAudit;
use Illuminate\Console\Command;

class AuditContentLocaleKeysCommand extends Command
{
    protected $signature = 'content:audit-locale-keys
                            {--apply-map= : Move values between keys, "from:to[,from:to]" (e.g. en:uk). Without it the command only reports}
                            {--dry-run : With --apply-map: show what would move and change nothing}';

    protected $description = 'Report the distinct locale keys stored in localizable dynamic field values, flag keys outside config/content_locales.php, and optionally move named keys';

    public function handle(LocalizedKeyAudit $audit, ContentLocaleResolver $locales): int
    {
        $rawMap = $this->option('apply-map');
        $map = null;

        if ($rawMap !== null && $rawMap !== '') {
            $map = $this->parseMap((string) $rawMap, $locales);

            if ($map === null) {
                return self::FAILURE;
            }
        }

        $supported = implode(', ', $locales->supported());
        $report = $audit->report();

        $this->info("Supported content locales (config/content_locales.php): {$supported}");
        $this->line("Value rows scanned: {$report['rows_scanned']}; malformed (not a JSON object): {$report['rows_malformed']}");

        if ($report['keys'] === []) {
            $this->line('No localizable dynamic values with locale keys found.');
        } else {
            $this->table(
                ['Key', 'Product rows', 'Variant rows', 'Total rows', 'In supported list'],
                array_map(
                    static fn (string $key, array $entry): array => [
                        $key,
                        $entry['product'],
                        $entry['variant'],
                        $entry['total'],
                        $entry['supported'] ? 'yes' : 'NO — outside the list',
                    ],
                    array_keys($report['keys']),
                    $report['keys'],
                ),
            );
        }

        if ($map === null) {
            $this->line('Report only: nothing was changed. To move a key use --apply-map=from:to (add --dry-run to preview).');

            return self::SUCCESS;
        }

        $dryRun = (bool) $this->option('dry-run');
        $result = $audit->apply($map, $dryRun);

        $this->newLine();
        $this->info($dryRun ? 'DRY RUN — nothing was written.' : 'Applied.');
        $this->table(
            ['Map', $dryRun ? 'Rows that would move' : 'Rows moved'],
            array_map(static fn (string $pair, int $count): array => [$pair, $count], array_keys($result['moved']), $result['moved']),
        );

        if ($result['conflicts'] !== []) {
            $this->warn(count($result['conflicts']).' conflict(s): the target key already has a value, row skipped.');
            $this->table(
                ['Table', 'Row id', 'Workspace', 'Field binding', 'From', 'To'],
                array_map(static fn (array $c): array => [$c['table'], $c['id'], $c['workspace_id'], $c['field_binding_id'], $c['from'], $c['to']], array_slice($result['conflicts'], 0, 100)),
            );

            if (count($result['conflicts']) > 100) {
                $this->line('… and '.(count($result['conflicts']) - 100).' more.');
            }
        }

        return self::SUCCESS;
    }

    /** @return ?array<string, string> */
    private function parseMap(string $raw, ContentLocaleResolver $locales): ?array
    {
        $map = [];

        foreach (explode(',', $raw) as $pair) {
            $parts = explode(':', trim($pair));

            if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
                $this->error("Invalid --apply-map entry [{$pair}]; expected from:to.");

                return null;
            }

            [$from, $to] = $parts;

            if ($from === $to) {
                $this->error("Invalid --apply-map entry [{$pair}]: source and target are the same key.");

                return null;
            }

            if (! $locales->isSupported($to)) {
                $this->error("Target key [{$to}] is not in config/content_locales.php; values are only moved INTO a supported locale.");

                return null;
            }

            if (isset($map[$from])) {
                $this->error("Source key [{$from}] is mapped twice.");

                return null;
            }

            $map[$from] = $to;
        }

        return $map;
    }
}
