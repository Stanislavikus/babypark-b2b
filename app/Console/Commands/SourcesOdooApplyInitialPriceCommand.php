<?php

namespace App\Console\Commands;

use App\Enums\DataSourceType;
use App\Models\DataSource;
use App\Models\SourceRecord;
use App\Models\User;
use App\Services\Sources\Odoo\OdooProductReader;
use App\Services\Sources\Odoo\OdooTemplateInitialPriceApplicator;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Throwable;

final class SourcesOdooApplyInitialPriceCommand extends Command
{
    protected $signature = 'sources:odoo-apply-initial-price {--source=} {--user=} {--dry-run}';

    protected $description = 'Apply Odoo template list_price to linked products missing a base master price.';

    public function handle(OdooTemplateInitialPriceApplicator $applicator): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $userId = $this->option('user');

        if (! is_string($userId) || $userId === '') {
            $this->error('The --user option is required.');

            return self::FAILURE;
        }

        $user = User::query()->find($userId);

        if ($user === null) {
            $this->error('User not found.');

            return self::FAILURE;
        }

        $applied = 0;
        $skipped = 0;
        $failed = 0;

        try {
            foreach ($this->sources() as $source) {
                $records = SourceRecord::withoutWorkspaceScope()
                    ->where('workspace_id', $source->workspace_id)
                    ->where('data_source_id', $source->id)
                    ->where('external_model', OdooProductReader::SCOPE_TEMPLATE)
                    ->whereNotNull('product_id')
                    ->orderBy('id')
                    ->get();

                foreach ($records as $record) {
                    $product = $record->product;

                    if ($product === null) {
                        $skipped++;

                        continue;
                    }

                    $snapshot = is_array($record->source_snapshot) ? $record->source_snapshot : [];

                    if ($applicator->sellNetFromSnapshot($snapshot) === null) {
                        $skipped++;

                        continue;
                    }

                    $product->loadMissing('variants');
                    $needsPrice = false;

                    foreach ($product->variants as $variant) {
                        if (! $applicator->variantHasBasePrice($source->workspace, $variant)) {
                            $needsPrice = true;
                            break;
                        }
                    }

                    if (! $needsPrice) {
                        $skipped++;

                        continue;
                    }

                    if ($dryRun) {
                        $applied++;

                        continue;
                    }

                    try {
                        $applicator->applyFromTemplateSnapshot($user, $source->workspace, $product, $snapshot);
                        $applied++;
                    } catch (Throwable $exception) {
                        report($exception);
                        $failed++;
                    }
                }
            }
        } catch (Throwable $exception) {
            report($exception);
            $this->error('Apply initial price failed.');

            return self::FAILURE;
        }

        $this->line(sprintf('applied=%d skipped=%d failed=%d', $applied, $skipped, $failed));

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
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

        $sourceId = $this->option('source');

        if (is_string($sourceId) && $sourceId !== '') {
            $query->whereKey($sourceId);
        }

        return $query->get();
    }
}
