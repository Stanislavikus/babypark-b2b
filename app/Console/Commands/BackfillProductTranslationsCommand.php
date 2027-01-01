<?php

namespace App\Console\Commands;

use App\Services\Localization\ProductTranslationsBackfill;
use Illuminate\Console\Command;

class BackfillProductTranslationsCommand extends Command
{
    protected $signature = 'content:backfill-product-translations
                            {--workspace= : Limit to one workspace id}';

    protected $description = 'Copy non-empty products.name/description/meta_title/meta_description into the primary-locale key of the *_translations columns (idempotent: only fills empty translation objects)';

    public function handle(ProductTranslationsBackfill $backfill): int
    {
        $workspaceId = $this->option('workspace');
        $stats = $backfill->run(is_string($workspaceId) && $workspaceId !== '' ? $workspaceId : null);

        $this->table(['Counter', 'Value'], array_map(
            static fn (string $key, int $value): array => [$key, $value],
            array_keys($stats),
            $stats,
        ));

        return self::SUCCESS;
    }
}
