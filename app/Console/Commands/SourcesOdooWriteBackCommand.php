<?php

namespace App\Console\Commands;

use App\Models\Product;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Sources\Odoo\Write\OdooNameWriteBackService;
use App\Services\Sources\Odoo\Write\OdooProductWriteBackService;
use App\Services\Sources\Odoo\Write\OdooStatusWriteBackService;
use Illuminate\Console\Command;

final class SourcesOdooWriteBackCommand extends Command
{
    protected $signature = 'sources:odoo-write-back
        {--source= : Data source workspace scope hint (unused; workspace from product)}
        {--product=* : Product IDs}
        {--only=all : name|status|all}
        {--execute : Perform HTTP writes}
        {--limit=20 : Max products}';

    protected $description = 'Dry-run or execute Odoo name/status write-back for test-scoped templates.';

    public function handle(
        OdooNameWriteBackService $nameWriter,
        OdooStatusWriteBackService $statusWriter,
        OdooProductWriteBackService $productWriter,
    ): int {
        $productIds = array_values(array_filter(array_map(
            static fn ($id): ?int => is_numeric($id) ? (int) $id : null,
            (array) $this->option('product'),
        )));

        if ($productIds === []) {
            $this->error('Pass at least one --product=');

            return self::FAILURE;
        }

        $limit = (int) $this->option('limit');
        $limit = max(1, min(20, $limit));
        $productIds = array_slice($productIds, 0, $limit);

        $only = (string) $this->option('only');
        $dryRun = ! (bool) $this->option('execute');

        $actor = User::query()->orderBy('id')->first();
        if ($actor === null) {
            $this->error('No user for command actor.');

            return self::FAILURE;
        }

        $rows = [];
        foreach ($productIds as $productId) {
            $product = Product::withoutWorkspaceScope()->find($productId);
            if ($product === null) {
                $rows[] = [$productId, '-', '-', '-', 'product_not_found'];

                continue;
            }

            $workspace = Workspace::withoutWorkspaceScope()->find($product->workspace_id);
            if ($workspace === null) {
                $rows[] = [$productId, '-', '-', '-', 'workspace_not_found'];

                continue;
            }

            if ($only === 'all') {
                $pair = $productWriter->pushAll($actor, $workspace, $product, $dryRun);
                $rows[] = [
                    $productId,
                    $pair['name']->kind,
                    $pair['status']->kind,
                    $pair['name']->skipReason ?? $pair['name']->status?->value ?? $pair['name']->message,
                    $pair['status']->skipReason ?? $pair['status']->status?->value ?? $pair['status']->message,
                ];

                continue;
            }

            $result = $only === 'name'
                ? $nameWriter->push($actor, $workspace, $product, $dryRun)
                : $statusWriter->push($actor, $workspace, $product, $dryRun);

            $rows[] = [
                $productId,
                $only,
                $result->kind,
                $result->skipReason ?? $result->status?->value ?? $result->message,
                '',
            ];
        }

        $this->table(['product_id', 'op_a', 'op_b', 'detail_a', 'detail_b'], $rows);

        return self::SUCCESS;
    }
}
