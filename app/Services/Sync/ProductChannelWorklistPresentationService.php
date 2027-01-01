<?php

namespace App\Services\Sync;

use App\Models\SyncConfiguration;
use App\Models\SyncRun;
use App\Models\SyncRunItem;
use App\Models\User;
use App\Models\Workspace;

final class ProductChannelWorklistPresentationService
{
    public function __construct(
        private readonly SyncPreviewWorklistPresenter $worklistPresenter,
        private readonly SyncPreviewWorklistQuery $worklistQuery,
    ) {}

    /**
     * @param  iterable<int|string>  $productIds
     * @return array<string, array<string, mixed>>
     */
    public function rowsByProductId(
        User $user,
        Workspace $workspace,
        string $connectorAccountId,
        ?string $displayedRunId,
        ?string $configurationId,
        iterable $productIds,
    ): array {
        $ids = array_values(array_filter(
            is_array($productIds) ? $productIds : iterator_to_array($productIds, false),
            static fn ($id): bool => is_int($id) || (is_string($id) && $id !== ''),
        ));

        if ($displayedRunId === null || $configurationId === null || $ids === []) {
            return [];
        }

        $run = SyncRun::withoutWorkspaceScope()
            ->where('workspace_id', $workspace->id)
            ->where('id', $displayedRunId)
            ->first();

        if ($run === null || ! $this->worklistQuery->isWorklistRenderable($run)) {
            return [];
        }

        $configuration = SyncConfiguration::withoutWorkspaceScope()
            ->where('workspace_id', $workspace->id)
            ->where('id', $configurationId)
            ->first();

        $items = SyncRunItem::withoutWorkspaceScope()
            ->where('workspace_id', $workspace->id)
            ->where('sync_run_id', $run->id)
            ->whereIn('product_id', $ids)
            ->with(['product.variants' => fn ($variantQuery) => $variantQuery->where('is_active', true)])
            ->get();

        if ($items->isEmpty()) {
            return [];
        }

        $rows = $this->worklistPresenter->presentRows(
            $run,
            $configuration,
            $connectorAccountId,
            $user,
            $workspace,
            $items,
            includeConfigurationOnlyRows: true,
        );

        $map = [];

        foreach ($rows as $row) {
            $productId = $row['product_id'] ?? null;

            if (is_int($productId) || (is_string($productId) && $productId !== '')) {
                $map[(string) $productId] = $row;
            }
        }

        return $map;
    }
}
