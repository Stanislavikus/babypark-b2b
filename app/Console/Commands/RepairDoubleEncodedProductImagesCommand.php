<?php

namespace App\Console\Commands;

use App\Models\Product;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class RepairDoubleEncodedProductImagesCommand extends Command
{
    protected $signature = 'products:repair-double-encoded-images
                            {--apply : Persist repairs in a transaction}
                            {--workspace= : Limit to a workspace ID}
                            {--sample=10 : Number of sample SKUs to print in dry-run}';

    protected $description = 'Repair products.images values that were stored as a JSON string containing a JSON array';

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');
        $workspaceId = $this->option('workspace');
        $sampleLimit = max(0, (int) $this->option('sample'));

        $query = Product::withoutWorkspaceScope()
            ->whereNotNull('images')
            ->when(is_string($workspaceId) && $workspaceId !== '', static fn ($builder) => $builder->where('workspace_id', $workspaceId));

        $candidates = 0;
        $samples = [];
        $repaired = 0;

        $query->orderBy('id')->chunkById(200, function ($products) use ($apply, $sampleLimit, &$candidates, &$samples, &$repaired): void {
            /** @var iterable<int, Product> $products */
            foreach ($products as $product) {
                $decoded = $this->decodeRepairableArray($product->getRawOriginal('images'));

                if ($decoded === null) {
                    continue;
                }

                $candidates++;

                if (count($samples) < $sampleLimit) {
                    $samples[] = (string) $product->sku;
                }

                if (! $apply) {
                    continue;
                }

                DB::transaction(function () use ($product, $decoded, &$repaired): void {
                    $locked = Product::withoutWorkspaceScope()
                        ->whereKey($product->id)
                        ->lockForUpdate()
                        ->first();

                    if (! $locked instanceof Product) {
                        return;
                    }

                    $current = $this->decodeRepairableArray($locked->getRawOriginal('images'));

                    if ($current === null) {
                        return;
                    }

                    $locked->images = $current;
                    $locked->save();
                    $repaired++;
                });
            }
        });

        $mode = $apply ? 'apply' : 'dry-run';
        $this->info("Mode: {$mode}");
        $this->info('Repairable rows: '.$candidates);

        if ($samples !== []) {
            $this->info('Sample SKUs: '.implode(', ', $samples));
        }

        if ($apply) {
            $this->info('Repaired rows: '.$repaired);
        }

        return self::SUCCESS;
    }

    /**
     * @return list<string>|null
     */
    private function decodeRepairableArray(mixed $raw): ?array
    {
        if (! is_string($raw) || trim($raw) === '') {
            return null;
        }

        $decoded = json_decode($raw, true);

        if (! is_array($decoded) || ! array_is_list($decoded)) {
            return null;
        }

        $urls = [];

        foreach ($decoded as $item) {
            if (! is_string($item) || trim($item) === '') {
                return null;
            }

            $urls[] = $item;
        }

        return $urls;
    }
}