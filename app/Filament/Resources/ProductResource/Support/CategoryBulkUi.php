<?php

namespace App\Filament\Resources\ProductResource\Support;

use App\Services\Catalog\CategoryBulkAssignmentService;
use App\Services\Catalog\CategoryBulkMetrics;

class CategoryBulkUi
{
    /** Same cap as bulk Magento classification on the product channel workbench. */
    public const BULK_ASSIGNMENT_PRODUCT_LIMIT = 200;

    public static function assignmentService(): CategoryBulkAssignmentService
    {
        return app(CategoryBulkAssignmentService::class);
    }

    public static function formatPreviewText(CategoryBulkMetrics $metrics): string
    {
        if ($metrics->clearingCategory) {
            return __('products.bulk.b2b_category.preview_clearing', [
                'change' => $metrics->willChangeCount,
                'unchanged' => $metrics->unchangedCount,
            ]);
        }

        return __('products.bulk.b2b_category.preview_assign', [
            'change' => $metrics->willChangeCount,
            'already' => $metrics->alreadyInTargetCategoryCount,
            'unchanged' => $metrics->unchangedCount,
        ]);
    }

    public static function formatResultNotification(CategoryBulkMetrics $metrics): string
    {
        return __('products.bulk.b2b_category.result', [
            'updated' => $metrics->willChangeCount,
            'unchanged' => $metrics->unchangedCount,
        ]);
    }
}
