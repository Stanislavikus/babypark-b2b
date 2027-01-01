<?php

namespace App\Console\Commands;

use App\Models\SyncConfiguration;
use App\Services\Sync\ProductChannelIntakeRuleService;
use Illuminate\Console\Command;
use Throwable;

final class ChannelsAddNewProductsCommand extends Command
{
    protected $signature = 'channels:add-new-products';

    protected $description = 'Add new products to the channels whose owner switched on a rule for new products.';

    public function handle(ProductChannelIntakeRuleService $rules): int
    {
        $failed = false;

        foreach (SyncConfiguration::withoutWorkspaceScope()->whereNotNull('new_products_rule')->orderBy('id')->get() as $configuration) {
            try {
                $result = $rules->run($configuration);
            } catch (Throwable $exception) {
                // One broken channel must not stop the others.
                report($exception);
                $failed = true;

                continue;
            }

            if ($result['added'] > 0) {
                $this->line(sprintf(
                    'channel=%s added=%d check_started=%s',
                    $configuration->id,
                    $result['added'],
                    $result['check_started'] ? 'yes' : 'no',
                ));
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
