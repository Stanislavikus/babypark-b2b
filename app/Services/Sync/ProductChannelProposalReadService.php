<?php

namespace App\Services\Sync;

use App\Enums\ProductChannelProblemKind;
use App\Enums\ProductChannelProposalLevel;
use App\Models\AdobeProductCategory;
use App\Models\Category;
use App\Models\ChannelProposalRejection;
use App\Models\ConnectorAccount;
use App\Models\Product;
use App\Services\Connectors\AdobeRemoteCatalogProjectionService;
use App\Support\Sync\AdobeProductEffectiveClassification;
use App\Support\Sync\ProductChannel\ProductChannelProposal;
use Illuminate\Support\Collection;

/**
 * Proposes a category and an attribute set of the channel from data the platform already has.
 * Only values that exist in the channel are proposed. No AI, no request to the outside, no writing.
 */
final class ProductChannelProposalReadService
{
    /** Fewer products in a category say nothing about its usual attribute set. */
    private const int MIN_PRODUCTS_FOR_SET = 3;

    private const float MIN_SHARE_FOR_SET = 0.8;

    /** The set of every product of a category is its rule only when there are enough of them. */
    private const int MIN_PRODUCTS_FOR_EXACT_SET = 10;

    public function __construct(
        private readonly MagentoCategoryMappingSuggestionService $suggestionService,
        private readonly AdobeRemoteCatalogProjectionService $remoteCatalogProjection,
        private readonly ProductChannelProposalConsistencyService $consistency,
    ) {}

    /**
     * Categories a product can be placed in now, keyed by the external ID.
     *
     * @return Collection<string, AdobeProductCategory>
     */
    public function availableCategories(ConnectorAccount $account): Collection
    {
        return AdobeProductCategory::withoutWorkspaceScope()
            ->where('workspace_id', $account->workspace_id)
            ->where('connector_account_id', $account->id)
            ->whereNull('missing_since')
            ->where('is_active', true)
            ->where('level', '>=', 2)
            ->orderBy('external_category_id')
            ->get()
            ->keyBy(static fn (AdobeProductCategory $category): string => (string) $category->external_category_id);
    }

    /**
     * @param  Collection<int, Product>  $products  products without a usable category or attribute set
     * @param  array<string, AdobeProductEffectiveClassification>  $classifications
     * @param  array<int, true>  $needsCategory  product IDs
     * @param  array<int, true>  $needsSet  product IDs
     * @param  Collection<string, AdobeProductCategory>  $available
     * @return array<int, array<string, ProductChannelProposal>> by product and kind
     */
    public function propose(
        ConnectorAccount $account,
        Collection $products,
        array $classifications,
        array $needsCategory,
        array $needsSet,
        Collection $available,
    ): array {
        if ($products->isEmpty() || $available->isEmpty()) {
            return [];
        }

        $categories = $this->masterCategories($account, $products->pluck('category_id')->filter()->unique()->values()->all());
        $snapshot = $this->remoteCatalogProjection->currentSnapshot($account);
        $suggestions = $needsCategory === [] ? [] : $this->suggestionService->suggestForMasterCategories(
            $account,
            $categories,
            $available,
            collect(),
            $snapshot,
        );
        $usualSets = $this->suggestionService->predominantSetsByExternalCategory($account, $snapshot);
        $rejected = $this->rejections($account, $products->pluck('id')->all());
        $this->consistency->prepare($account, $available, $products->pluck('category_id')->filter()->unique()->values()->all());
        $labels = $this->categoryLabels($account, array_intersect_key($classifications, $products->keyBy('id')->all()), $available);

        $proposals = [];

        foreach ($products as $product) {
            $productId = (int) $product->id;
            $classification = $classifications[(string) $productId] ?? null;
            $master = $product->category_id !== null ? $categories->firstWhere('id', $product->category_id) : null;
            $externalId = $classification?->externalCategoryIds[0] ?? null;
            $categoryLevel = ProductChannelProposalLevel::Exact;

            if (isset($needsCategory[$productId])) {
                $suggestion = $master !== null ? ($suggestions[$master->id] ?? null) : null;
                $externalId = ($suggestion['is_green'] ?? false) ? (string) $suggestion['external_category_id'] : null;

                if ($externalId === null || isset($rejected[$productId][ProductChannelProblemKind::Category->value][$externalId])) {
                    continue;
                }

                [$categoryLevel, $doubts] = $this->categoryLevel(
                    $product,
                    $externalId,
                    $suggestion['is_exact'],
                    isset($needsSet[$productId]) ? null : $classification?->attributeSetName,
                    $usualSets[$externalId] ?? null,
                    $available,
                );

                $proposals[$productId][ProductChannelProblemKind::Category->value] = new ProductChannelProposal(
                    productId: $productId,
                    kind: ProductChannelProblemKind::Category,
                    currentLabel: $this->currentCategoryLabel($classification, $labels),
                    proposedValue: $externalId,
                    proposedLabel: $labels[$externalId],
                    reason: implode(' ', [__('product_channels.workbench.problems.reasons.category_name', [
                        'category' => $master->name,
                        'percent' => (int) floor(100 * (float) $suggestion['name_score']),
                    ]), ...$doubts]),
                    masterCategoryId: (int) $master->id,
                    masterCategoryName: (string) $master->name,
                    level: $categoryLevel,
                );
            }

            if (! isset($needsSet[$productId]) || $externalId === null) {
                continue;
            }

            $usual = $usualSets[$externalId] ?? null;

            if ($usual === null
                || $usual['set_id'] === null
                || $usual['total'] < self::MIN_PRODUCTS_FOR_SET
                || isset($rejected[$productId][ProductChannelProblemKind::AttributeSet->value][(string) $usual['set_id']])
                || $usual['count'] / $usual['total'] < self::MIN_SHARE_FOR_SET) {
                continue;
            }

            $doubts = [];

            // A category somebody chose for this very product is a decision, any other one is looked at like a proposed one.
            if (! isset($needsCategory[$productId]) && $classification?->categorySource !== 'product_override') {
                [$categoryLevel, $doubts] = $this->categoryLevel($product, $externalId, true, null, null, $available);
            }

            // A category chosen for this product alone says nothing about the other products of its category.
            $followsCategory = $master !== null
                && (isset($needsCategory[$productId]) || $classification?->categorySource === 'category_mapping');

            $proposals[$productId][ProductChannelProblemKind::AttributeSet->value] = new ProductChannelProposal(
                productId: $productId,
                kind: ProductChannelProblemKind::AttributeSet,
                currentLabel: null,
                proposedValue: (string) $usual['set_id'],
                proposedLabel: (string) $usual['label'],
                reason: implode(' ', [__('product_channels.workbench.problems.reasons.usual_set', [
                    'count' => $usual['count'],
                    'total' => $usual['total'],
                    'category' => $labels[$externalId] ?? $externalId,
                ]), ...$doubts]),
                masterCategoryId: $followsCategory ? (int) $master->id : null,
                masterCategoryName: $followsCategory ? (string) $master->name : null,
                level: $categoryLevel->atMost($usual['count'] === $usual['total'] && $usual['total'] >= self::MIN_PRODUCTS_FOR_EXACT_SET
                    ? ProductChannelProposalLevel::Exact
                    : ProductChannelProposalLevel::Confirm),
            );
        }

        return $proposals;
    }

    /**
     * @param  ?string  $setNow  the set the product has already
     * @param  ?array{set_id: ?string, count: int, total: int, label: ?string}  $usualSet
     * @param  Collection<string, AdobeProductCategory>  $available
     * @return array{0: ProductChannelProposalLevel, 1: list<string>} the level and the reasons to doubt
     */
    private function categoryLevel(
        Product $product,
        string $externalId,
        bool $isExact,
        ?string $setNow,
        ?array $usualSet,
        Collection $available,
    ): array {
        $level = $isExact ? ProductChannelProposalLevel::Exact : ProductChannelProposalLevel::Confirm;
        $doubts = [];
        $named = $this->consistency->namedCategory($product, $externalId, $available);

        if ($named['category'] !== null) {
            $level = $level->atMost($named['usual'] ? ProductChannelProposalLevel::Confirm : ProductChannelProposalLevel::Individual);
            // Said for the product it is unusual for. For a whole category it would split one decision into many.
            $doubts = $named['usual'] ? [] : [__('product_channels.workbench.problems.doubts.named_category', ['category' => $named['category']->name])];
        }

        if (($usualType = $this->consistency->unusualType($product)) !== null) {
            $level = ProductChannelProposalLevel::Individual;
            $doubts[] = __('product_channels.workbench.problems.doubts.unusual_type', ['type' => $product->merchant_type, 'usual' => $usualType]);
        }

        if ($setNow !== null
            && ($usualSet['label'] ?? null) !== null
            && $usualSet['label'] !== $setNow
            && $usualSet['total'] >= self::MIN_PRODUCTS_FOR_SET
            && $usualSet['count'] / $usualSet['total'] >= self::MIN_SHARE_FOR_SET) {
            $level = $level->atMost(ProductChannelProposalLevel::Confirm);
            $doubts[] = __('product_channels.workbench.problems.doubts.other_set', ['set' => $setNow, 'usual' => $usualSet['label']]);
        }

        return [$level, $doubts];
    }

    /**
     * @param  list<int>  $productIds
     * @return array<int, array<string, array<string, true>>> by product, field and value
     */
    private function rejections(ConnectorAccount $account, array $productIds): array
    {
        $rejected = [];

        foreach (ChannelProposalRejection::withoutWorkspaceScope()
            ->where('workspace_id', $account->workspace_id)
            ->where('connector_account_id', $account->id)
            ->whereIntegerInRaw('product_id', $productIds)
            ->get() as $rejection) {
            $rejected[(int) $rejection->product_id][$rejection->field][$rejection->proposed_value] = true;
        }

        return $rejected;
    }

    /**
     * @param  list<int>  $categoryIds
     * @return Collection<int, Category> the categories and their parents
     */
    private function masterCategories(ConnectorAccount $account, array $categoryIds): Collection
    {
        if ($categoryIds === []) {
            return collect();
        }

        $scope = Category::withoutWorkspaceScope()->where('workspace_id', $account->workspace_id);
        $categories = (clone $scope)->whereIn('id', $categoryIds)->orderBy('id')->get();
        $parents = (clone $scope)
            ->whereIn('id', $categories->pluck('parent_id')->filter()->diff($categoryIds)->unique()->all())
            ->orderBy('id')
            ->get();

        return $categories->concat($parents)->values();
    }

    /**
     * @param  array<string, AdobeProductEffectiveClassification>  $classifications
     * @param  Collection<string, AdobeProductCategory>  $available
     * @return array<string, string>
     */
    private function categoryLabels(ConnectorAccount $account, array $classifications, Collection $available): array
    {
        $unavailableIds = collect($classifications)
            ->flatMap(static fn (AdobeProductEffectiveClassification $item): array => $item->externalCategoryIds)
            ->unique()
            ->reject(static fn (string $id): bool => $available->has($id));

        $unavailable = $unavailableIds->isEmpty() ? collect() : AdobeProductCategory::withoutWorkspaceScope()
            ->where('workspace_id', $account->workspace_id)
            ->where('connector_account_id', $account->id)
            ->whereIn('external_category_id', $unavailableIds->values()->all())
            ->get();

        return $available->values()->concat($unavailable)
            ->mapWithKeys(static fn (AdobeProductCategory $category): array => [
                (string) $category->external_category_id => (string) ($category->breadcrumb ?: $category->name ?: $category->external_category_id),
            ])
            ->all();
    }

    /** @param  array<string, string>  $labels */
    private function currentCategoryLabel(?AdobeProductEffectiveClassification $classification, array $labels): ?string
    {
        $ids = $classification?->externalCategoryIds ?? [];

        return $ids === []
            ? null
            : implode(', ', array_map(static fn (string $id): string => $labels[$id] ?? $id, $ids));
    }
}
