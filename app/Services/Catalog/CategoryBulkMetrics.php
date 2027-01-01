<?php

namespace App\Services\Catalog;

final readonly class CategoryBulkMetrics
{
    public function __construct(
        public int $selectedProductCount,
        public int $willChangeCount,
        public int $alreadyInTargetCategoryCount,
        public int $unchangedCount,
        public int $skippedCrossWorkspaceCount,
        public bool $clearingCategory,
    ) {}
}
