<?php

namespace App\Services\Catalog;

use App\Exceptions\Catalog\InvalidCategoryBulkSelectionException;
use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use App\Services\Catalog\Classification\CategoryDecision;
use Illuminate\Support\Facades\DB;

/**
 * Workspace-scoped bulk updates to products.category_id use the same Eloquent save path
 * as EditProduct (model updating hooks), not direct query builder writes.
 */
class CategoryBulkAssignmentService
{
    public function __construct(
        private readonly ProductCategoryTreeOptions $categoryOptions,
        private readonly int $chunkSize = 100,
    ) {}

    /**
     * @param  array<int|string>  $productIds
     */
    public function preview(
        string $workspaceId,
        array $productIds,
        ?int $categoryId,
        bool $clearCategory,
    ): CategoryBulkMetrics {
        return $this->process(
            workspaceId: $workspaceId,
            productIds: $productIds,
            categoryId: $categoryId,
            clearCategory: $clearCategory,
            applyWrites: false,
        );
    }

    /**
     * @param  array<int|string>  $productIds
     */
    public function apply(
        string $workspaceId,
        array $productIds,
        ?int $categoryId,
        bool $clearCategory,
        ?User $actor = null,
    ): CategoryBulkMetrics {
        if (! $clearCategory) {
            $this->assertAssignableCategory($workspaceId, $categoryId);
        }

        return DB::transaction(function () use ($workspaceId, $productIds, $categoryId, $clearCategory, $actor): CategoryBulkMetrics {
            if (! $clearCategory) {
                $this->lockCategory($workspaceId, $categoryId);
            }

            return $this->process(
                workspaceId: $workspaceId,
                productIds: $productIds,
                categoryId: $categoryId,
                clearCategory: $clearCategory,
                applyWrites: true,
                decision: $actor === null ? null : CategoryDecision::byPerson($actor, 'bulk'),
            );
        });
    }

    /**
     * @param  array<int|string>  $productIds
     */
    private function process(
        string $workspaceId,
        array $productIds,
        ?int $categoryId,
        bool $clearCategory,
        bool $applyWrites,
        ?CategoryDecision $decision = null,
    ): CategoryBulkMetrics {
        $productIds = $this->normalizeProductIds($productIds);

        if ($productIds === []) {
            throw InvalidCategoryBulkSelectionException::emptyProducts();
        }

        $targetCategoryId = $clearCategory ? null : $categoryId;

        $willChange = 0;
        $alreadyInTarget = 0;
        $unchanged = 0;
        $skippedCrossWorkspace = 0;
        $selectedInWorkspace = 0;

        foreach (array_chunk($productIds, $this->chunkSize) as $chunk) {
            $query = Product::withoutWorkspaceScope()
                ->whereIn('id', $chunk)
                ->orderBy('id');

            if ($applyWrites) {
                $query->lockForUpdate();
            }

            $products = $query->get()->keyBy(static fn (Product $product): int => (int) $product->id);

            foreach ($chunk as $productId) {
                $product = $products->get($productId);

                if ($product === null) {
                    continue;
                }

                if ($product->workspace_id !== $workspaceId) {
                    $skippedCrossWorkspace++;

                    continue;
                }

                $selectedInWorkspace++;
                $current = $product->category_id === null ? null : (int) $product->category_id;

                if ($current === $targetCategoryId) {
                    if (! $clearCategory && $targetCategoryId !== null) {
                        $alreadyInTarget++;
                    }
                    $unchanged++;

                    continue;
                }

                $willChange++;

                if (! $applyWrites) {
                    continue;
                }

                $product->category_id = $targetCategoryId;
                $product->decideCategory($decision ?? CategoryDecision::unknown())->save();
            }
        }

        if ($selectedInWorkspace === 0 && $skippedCrossWorkspace > 0) {
            throw InvalidCategoryBulkSelectionException::emptyProducts();
        }

        return new CategoryBulkMetrics(
            selectedProductCount: $selectedInWorkspace,
            willChangeCount: $willChange,
            alreadyInTargetCategoryCount: $alreadyInTarget,
            unchangedCount: $unchanged,
            skippedCrossWorkspaceCount: $skippedCrossWorkspace,
            clearingCategory: $clearCategory,
        );
    }

    /**
     * @param  array<int|string>  $productIds
     * @return list<int>
     */
    private function normalizeProductIds(array $productIds): array
    {
        $products = array_values(array_unique(array_map(
            static fn ($id): int => (int) $id,
            $productIds,
        )));
        sort($products);

        return $products;
    }

    private function assertAssignableCategory(string $workspaceId, ?int $categoryId): void
    {
        if ($categoryId === null || $categoryId <= 0) {
            throw InvalidCategoryBulkSelectionException::categoryRequired();
        }

        $category = Category::withoutWorkspaceScope()->find($categoryId);

        if (! $category instanceof Category) {
            throw InvalidCategoryBulkSelectionException::categoryNotFound($categoryId);
        }

        if ((string) $category->workspace_id !== $workspaceId) {
            throw InvalidCategoryBulkSelectionException::categoryCrossWorkspace($categoryId);
        }

        $selectable = $this->categoryOptions->selectableOptions($workspaceId);

        if (! array_key_exists($categoryId, $selectable)) {
            throw InvalidCategoryBulkSelectionException::categoryInactive($categoryId);
        }
    }

    private function lockCategory(string $workspaceId, ?int $categoryId): void
    {
        if ($categoryId === null) {
            return;
        }

        Category::withoutWorkspaceScope()
            ->where('workspace_id', $workspaceId)
            ->whereKey($categoryId)
            ->lockForUpdate()
            ->firstOr(fn () => throw InvalidCategoryBulkSelectionException::categoryNotFound($categoryId));
    }
}
