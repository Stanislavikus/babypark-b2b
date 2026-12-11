<?php

namespace App\Services\Sync;

use App\Models\AdobeProductAttributeSet;
use App\Models\AdobeProductCategory;
use App\Models\Category;
use App\Models\ConnectorAccount;
use App\Models\ConnectorCategoryMapping;
use App\Models\RemoteCatalogSnapshot;
use App\Models\RemoteCatalogSnapshotItem;
use App\Models\RemoteCatalogSnapshotItemCategory;
use App\Services\Connectors\AdobeRemoteCatalogProjectionService;
use Illuminate\Support\Collection;

final class MagentoCategoryMappingSuggestionService
{
    public function __construct(
        private readonly MagentoCategoryNameMatchScorer $nameMatchScorer,
        private readonly AdobeRemoteCatalogProjectionService $remoteCatalogProjection,
    ) {}

    /**
     * @param  Collection<int, Category>  $masterCategories
     * @param  Collection<int, AdobeProductCategory>  $magentoCategories keyed by external_category_id
     * @param  Collection<int, ConnectorCategoryMapping>  $mappings keyed by category_id
     * @return array<int, array{
     *     category_id: int,
     *     external_category_id: ?string,
     *     name_score: ?float,
     *     is_green: bool,
     *     adobe_product_attribute_set_id: ?string,
     *     predominant_count: int,
     *     predominant_total: int,
     *     predominant_label: ?string
     * }>
     */
    public function suggestForMasterCategories(
        ConnectorAccount $account,
        Collection $masterCategories,
        Collection $magentoCategories,
        Collection $mappings,
        ?RemoteCatalogSnapshot $snapshot = null,
    ): array {
        $snapshot ??= $this->remoteCatalogProjection->currentSnapshot($account);
        $predominantByExternal = $this->predominantSetsByExternalCategory($account, $snapshot);
        $suggestions = [];

        foreach ($masterCategories as $category) {
            if ($mappings->has($category->id)) {
                continue;
            }

            $parentName = $category->parent_id !== null
                ? ($masterCategories->firstWhere('id', $category->parent_id)?->name)
                : null;

            $bestExternalId = null;
            $bestScore = 0.0;

            foreach ($magentoCategories as $externalId => $magentoCategory) {
                if ($magentoCategory->missing_since !== null || ! $magentoCategory->is_active) {
                    continue;
                }

                [$leaf, $parentSegment] = $this->magentoSegments($magentoCategory);
                $score = $this->nameMatchScorer->score(
                    (string) $category->name,
                    is_string($parentName) ? $parentName : null,
                    $leaf,
                    $parentSegment,
                );

                if ($score > $bestScore) {
                    $bestScore = $score;
                    $bestExternalId = (string) $externalId;
                }
            }

            $predominant = $bestExternalId !== null
                ? ($predominantByExternal[$bestExternalId] ?? null)
                : null;

            $suggestions[$category->id] = [
                'category_id' => (int) $category->id,
                'external_category_id' => $bestScore > 0 ? $bestExternalId : null,
                'name_score' => $bestScore > 0 ? $bestScore : null,
                'is_green' => $bestScore >= $this->nameMatchScorer->greenThreshold(),
                'adobe_product_attribute_set_id' => $predominant['set_id'] ?? null,
                'predominant_count' => $predominant['count'] ?? 0,
                'predominant_total' => $predominant['total'] ?? 0,
                'predominant_label' => $predominant['label'] ?? null,
            ];
        }

        return $suggestions;
    }

    /**
     * @return array<string, array{set_id: ?string, count: int, total: int, label: ?string}>
     */
    public function predominantSetsByExternalCategory(ConnectorAccount $account, ?RemoteCatalogSnapshot $snapshot): array
    {
        if (! $snapshot instanceof RemoteCatalogSnapshot) {
            return [];
        }

        $itemIds = RemoteCatalogSnapshotItem::withoutWorkspaceScope()
            ->where('workspace_id', $account->workspace_id)
            ->where('snapshot_id', $snapshot->id)
            ->pluck('id', 'id');

        if ($itemIds->isEmpty()) {
            return [];
        }

        $rows = RemoteCatalogSnapshotItemCategory::withoutWorkspaceScope()
            ->where('workspace_id', $account->workspace_id)
            ->whereIn('snapshot_item_id', $itemIds->keys())
            ->join(
                'remote_catalog_snapshot_items',
                'remote_catalog_snapshot_items.id',
                '=',
                'remote_catalog_snapshot_item_categories.snapshot_item_id',
            )
            ->get([
                'remote_catalog_snapshot_item_categories.external_category_id',
                'remote_catalog_snapshot_items.external_attribute_set_id',
            ]);

        $counts = [];

        foreach ($rows as $row) {
            $externalId = (string) $row->external_category_id;
            $setId = $row->external_attribute_set_id;

            if (! is_int($setId) && ! ctype_digit((string) $setId)) {
                continue;
            }

            $providerSetId = (int) $setId;
            $counts[$externalId][$providerSetId] = ($counts[$externalId][$providerSetId] ?? 0) + 1;
            $counts[$externalId]['__total'] = ($counts[$externalId]['__total'] ?? 0) + 1;
        }

        $setsByProvider = AdobeProductAttributeSet::withoutWorkspaceScope()
            ->where('workspace_id', $account->workspace_id)
            ->where('connector_account_id', $account->id)
            ->whereNull('missing_since')
            ->get()
            ->keyBy('provider_attribute_set_id');

        $result = [];

        foreach ($counts as $externalId => $bucket) {
            $total = (int) ($bucket['__total'] ?? 0);
            unset($bucket['__total']);

            if ($total === 0 || $bucket === []) {
                $result[$externalId] = ['set_id' => null, 'count' => 0, 'total' => 0, 'label' => null];

                continue;
            }

            arsort($bucket);
            $topCounts = array_values($bucket);
            $topKeys = array_keys($bucket);

            if (count($topCounts) > 1 && $topCounts[0] === $topCounts[1]) {
                $result[$externalId] = ['set_id' => null, 'count' => 0, 'total' => $total, 'label' => null];

                continue;
            }

            $winnerProviderId = (int) $topKeys[0];
            $winnerCount = (int) $topCounts[0];
            $set = $setsByProvider->get($winnerProviderId);

            $result[$externalId] = [
                'set_id' => $set?->id,
                'count' => $winnerCount,
                'total' => $total,
                'label' => $set?->name,
            ];
        }

        return $result;
    }

    /**
     * @return array{0: string, 1: ?string}
     */
    private function magentoSegments(AdobeProductCategory $category): array
    {
        $leaf = (string) $category->name;
        $parentSegment = null;
        $path = (string) ($category->provider_path ?? $category->breadcrumb ?? '');

        if ($path !== '' && str_contains($path, '/')) {
            $segments = array_values(array_filter(explode('/', $path), static fn (string $part): bool => $part !== ''));

            if (count($segments) >= 2) {
                $parentSegment = $segments[count($segments) - 2];
            }
        }

        return [$leaf, $parentSegment];
    }
}