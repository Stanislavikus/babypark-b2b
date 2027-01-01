<?php

namespace App\Console\Commands;

use App\Enums\SyncDataDomain;
use App\Models\SyncConfiguration;
use App\Services\Sync\ChangedChannelProductsCheckService;
use Illuminate\Console\Command;
use Throwable;

final class ChannelsCheckChangedProductsCommand extends Command
{
    protected $signature = 'channels:check-changed-products';

    protected $description = 'Check the readiness of channel products that changed since the last check. Transfers nothing.';

    public function handle(ChangedChannelProductsCheckService $checks): int
    {
        $failed = false;

        foreach (SyncConfiguration::withoutWorkspaceScope()->where('data_domain', SyncDataDomain::Products)->orderBy('id')->get() as $configuration) {
            try {
                $changed = $checks->run($configuration);
            } catch (Throwable $exception) {
                // One broken channel must not stop the others.
                report($exception);
                $failed = true;

                continue;
            }

            if ($changed > 0) {
                $this->line(sprintf('channel=%s changed=%d', $configuration->id, $changed));
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
