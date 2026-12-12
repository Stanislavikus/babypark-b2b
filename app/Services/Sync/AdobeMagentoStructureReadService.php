<?php

namespace App\Services\Sync;

use App\Models\AdobeProductAttributeSet;
use App\Models\AdobeProductCategory;
use App\Models\Category;
use App\Models\ConnectorAccount;
use App\Models\ConnectorCategoryMapping;
use App\Models\ConnectorStructureRefreshRun;
use App\Models\RemoteCatalogSnapshot;
use App\Models\RemoteCatalogSnapshotItem;
use App\Models\RemoteCatalogSnapshotItemCategory;
use App\Services\Connectors\AdobeRemoteCatalogProjectionService;
use App\Support\Sync\MagentoStructure\MagentoStructureCategoryRowStatus;
use Illuminate\Support\Collection;

final class AdobeMagentoStructureReadService
{
    public function __construct(
        private readonly AdobeRemoteCatalogProjectionService $remoteCatalogProjection,
        private readonly MagentoCategoryMappingSuggestionService $suggestionService,
        private readonly AdobeMagentoStructureAttributeSetReadService $attributeSetReadService,
    ) {}

    /**
     * @return array{
     *     rows: list<array<string, mixed>>,
     *     counters: array<string, int>,
     *     unmapped_master_count: int,
     *     master_categories: list<array{id: int, name: string, parent_id: ?int}>,
     *     attribute_set_options: list<array{id: string, name: string}>,
     *     suggestions: array<int, array<string, mixed>>
     * }
     */
    public function categoriesTab(ConnectorAccount $account): array
    {
        $scope = [
            'workspace_id' => (string) $account->workspace_id,
            'connector_account_id' => (string) $account->id,
        ];

        $magentoCategories = AdobeProductCategory::withoutWorkspaceScope()
            ->where($scope)
            ->orderBy('level')
            ->orderBy('position')
            ->orderBy('name')
            ->get()
            ->keyBy('external_category_id');

        $mappings = ConnectorCategoryMapping::withoutWorkspaceScope()
            ->where($scope)
            ->get();

        $mappingsByMaster = $mappings->keyBy('category_id');
        $mappingsByExternal = $mappings->groupBy('external_category_id');

        $masterCategories = Category::withoutWorkspaceScope()
            ->where('workspace_id', $account->workspace_id)
            ->orderBy('name')
            ->get();

        $snapshot = $this->remoteCatalogProjection->currentSnapshot($account);
        $productCounts = $this->productCountsByExternalCategory($account, $snapshot);
        $newBaseline = $this->newCategoryBaselineAt($account);
        $setSummaries = $this->attributeSetSummaries($account);
        $setOptions = AdobeProductAttributeSet::withoutWorkspaceScope()
            ->where($scope)
            ->whereNull('missing_since')
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(static fn (AdobeProductAttributeSet $set): array => [
                'id' => (string) $set->id,
                'name' => (string) $set->name,
            ])
            ->values()
            ->all();

        $suggestions = $this->suggestionService->suggestForMasterCategories(
            $account,
            $masterCategories,
            $magentoCategories,
            $mappingsByMaster,
            $snapshot,
        );

        $rows = [];

        foreach ($magentoCategories as $externalId => $category) {
            $externalId = (string) $externalId;
            $mappedMasters = $mappingsByExternal->get($externalId, collect());
            $status = $this->rowStatus($category, $mappedMasters, $newBaseline);

            $rows[] = [
                'external_category_id' => $externalId,
                'name' => (string) $category->name,
                'breadcrumb' => (string) ($category->breadcrumb ?? ''),
                'level' => (int) $category->level,
                'parent_external_category_id' => $category->parent_external_category_id,
                'is_active' => (bool) $category->is_active,
                'missing_since' => $category->missing_since?->toIso8601String(),
                'product_count' => $productCounts[$externalId] ?? 0,
                'status' => $status->value,
                'mapped_master_category_ids' => $mappedMasters->pluck('category_id')->map(static fn ($id): int => (int) $id)->values()->all(),
                'default_attribute_set_id' => $mappedMasters->first()?->adobe_product_attribute_set_id,
            ];
        }

        $counters = [
            'all' => count($rows),
            'unmapped' => count(array_filter($rows, static fn (array $row): bool => $row['status'] === MagentoStructureCategoryRowStatus::Unmapped->value)),
            'new' => count(array_filter($rows, static fn (array $row): bool => $row['status'] === MagentoStructureCategoryRowStatus::New->value)),
            'missing' => count(array_filter($rows, static fn (array $row): bool => $row['status'] === MagentoStructureCategoryRowStatus::Missing->value)),
            'conflict' => count(array_filter($rows, static fn (array $row): bool => $row['status'] === MagentoStructureCategoryRowStatus::Conflict->value)),
            'mapped' => count(array_filter($rows, static fn (array $row): bool => $row['status'] === MagentoStructureCategoryRowStatus::Mapped->value)),
        ];

        $mappedMasterIds = $mappingsByMaster->keys()->map(static fn ($id): int => (int) $id)->all();

        return [
            'rows' => $rows,
            'counters' => $counters,
            'unmapped_master_count' => $masterCategories
                ->reject(static fn (Category $category): bool => in_array((int) $category->id, $mappedMasterIds, true))
                ->count(),
            'master_categories' => $masterCategories
                ->map(static fn (Category $category): array => [
                    'id' => (int) $category->id,
                    'name' => (string) $category->name,
                    'parent_id' => $category->parent_id !== null ? (int) $category->parent_id : null,
                ])
                ->values()
                ->all(),
            'attribute_set_options' => $setOptions,
            'attribute_set_summaries' => $setSummaries,
            'suggestions' => $suggestions,
        ];
    }

    /**
     * @return array<string, array{group_count: int, field_count: int, required_count: int, name: string}>
     */
    public function attributeSetSummaries(ConnectorAccount $account): array
    {
        $sets = AdobeProductAttributeSet::withoutWorkspaceScope()
            ->where('workspace_id', $account->workspace_id)
            ->where('connector_account_id', $account->id)
            ->whereNull('missing_since')
            ->withCount([
                'groups' => static fn ($query) => $query->whereNull('missing_since'),
                'memberships' => static fn ($query) => $query->whereNull('missing_since'),
            ])
            ->get();

        $requiredCounts = $this->attributeSetReadService->requiredCountsForSets($account, $sets);
        $summaries = [];

        foreach ($sets as $set) {
            $summaries[(string) $set->id] = [
                'name' => (string) $set->name,
                'group_count' => (int) $set->groups_count,
                'field_count' => (int) $set->memberships_count,
                'required_count' => $requiredCounts[(string) $set->id] ?? 0,
            ];
        }

        return $summaries;
    }

    private function rowStatus(
        AdobeProductCategory $category,
        Collection $mappedMasters,
        ?\DateTimeInterface $newBaseline,
    ): MagentoStructureCategoryRowStatus {
        if ($category->missing_since !== null) {
            return $mappedMasters->isNotEmpty()
                ? MagentoStructureCategoryRowStatus::Conflict
                : MagentoStructureCategoryRowStatus::Missing;
        }

        if ($newBaseline !== null && $category->first_seen_at !== null && $category->first_seen_at->greaterThan($newBaseline)) {
            return MagentoStructureCategoryRowStatus::New;
        }

        if ($mappedMasters->isEmpty()) {
            return MagentoStructureCategoryRowStatus::Unmapped;
        }

        return MagentoStructureCategoryRowStatus::Mapped;
    }

    private function newCategoryBaselineAt(ConnectorAccount $account): ?\DateTimeInterface
    {
        $run = ConnectorStructureRefreshRun::withoutWorkspaceScope()
            ->where('workspace_id', $account->workspace_id)
            ->where('connector_account_id', $account->id)
            ->where('status', 'success')
            ->orderByDesc('finished_at')
            ->first();

        return $run?->finished_at;
    }

    /**
     * @return array<string, int>
     */
    private function productCountsByExternalCategory(ConnectorAccount $account, ?RemoteCatalogSnapshot $snapshot): array
    {
        if (! $snapshot instanceof RemoteCatalogSnapshot) {
            return [];
        }

        $itemIds = RemoteCatalogSnapshotItem::withoutWorkspaceScope()
            ->where('workspace_id', $account->workspace_id)
            ->where('snapshot_id', $snapshot->id)
            ->pluck('id');

        if ($itemIds->isEmpty()) {
            return [];
        }

        return RemoteCatalogSnapshotItemCategory::withoutWorkspaceScope()
            ->where('workspace_id', $account->workspace_id)
            ->whereIn('snapshot_item_id', $itemIds)
            ->selectRaw('external_category_id, COUNT(DISTINCT snapshot_item_id) as product_count')
            ->groupBy('external_category_id')
            ->pluck('product_count', 'external_category_id')
            ->map(static fn ($count): int => (int) $count)
            ->all();
    }
}
