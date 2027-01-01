<?php

namespace App\Services\Sources\Odoo\Write;

use App\Models\AdobeProductCategory;
use App\Models\ConnectorAccount;
use App\Models\Product;
use App\Services\Sync\AdobeProductClassificationReadService;

final class OdooMagentoCategoryLinesFormatter
{
    public function __construct(
        private readonly AdobeProductClassificationReadService $classificationReadService,
    ) {}

    public function formatForProduct(ConnectorAccount $adobeAccount, Product $product): string
    {
        $resolved = $this->classificationReadService->resolve($adobeAccount, $product);
        $ids = $resolved->externalCategoryIds;

        if ($ids === []) {
            return '';
        }

        $labels = AdobeProductCategory::withoutWorkspaceScope()
            ->where('workspace_id', $product->workspace_id)
            ->where('connector_account_id', $adobeAccount->id)
            ->whereIn('external_category_id', $ids)
            ->get()
            ->mapWithKeys(function (AdobeProductCategory $category): array {
                $path = filled($category->breadcrumb)
                    ? (string) $category->breadcrumb
                    : (filled($category->name)
                        ? (string) $category->name
                        : (string) $category->external_category_id);

                return [(string) $category->external_category_id => str_replace(' > ', ' / ', $path)];
            })
            ->all();

        return self::joinCategoryLines($ids, $labels);
    }

    /**
     * @param  list<string>  $externalCategoryIds
     * @param  array<string, string>  $labelsByExternalId
     */
    public static function joinCategoryLines(array $externalCategoryIds, array $labelsByExternalId): string
    {
        if ($externalCategoryIds === []) {
            return '';
        }

        $lines = [];
        foreach ($externalCategoryIds as $externalId) {
            $lines[] = $labelsByExternalId[$externalId] ?? $externalId;
        }

        return implode("\n", $lines);
    }
}
