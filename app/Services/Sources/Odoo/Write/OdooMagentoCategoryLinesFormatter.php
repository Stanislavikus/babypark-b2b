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

    /**
     * Every section of the product as a full path by names, one in a line.
     *
     * @throws OdooStatusHeld when a part of them is not known: an incomplete list would erase what Odoo shows
     */
    public function formatForProduct(ConnectorAccount $adobeAccount, Product $product): string
    {
        $ids = $this->classificationReadService->resolve($adobeAccount, $product)->externalCategoryIds;
        if ($ids === []) {
            throw new OdooStatusHeld(OdooStatusHeld::CATEGORY_UNRESOLVED);
        }

        $categories = AdobeProductCategory::withoutWorkspaceScope()
            ->where('workspace_id', $product->workspace_id)
            ->where('connector_account_id', $adobeAccount->id)
            ->whereIn('external_category_id', $ids)->whereNull('missing_since')->get()->keyBy('external_category_id');

        return implode("\n", array_map(function (string $id) use ($categories): string {
            $category = $categories->get($id) ?? throw new OdooStatusHeld(OdooStatusHeld::CATEGORY_MISSING);

            return $this->path($category);
        }, $ids));
    }

    private function path(AdobeProductCategory $category): string
    {
        $names = array_map(trim(...), explode(' > ', (string) $category->breadcrumb));
        // The root of the store is not in the path: a category of level 3 has two names. An unknown name is left out by the reader.
        if (in_array('', $names, true) || count($names) < (int) $category->level - 1 || end($names) === (string) $category->external_category_id) {
            throw new OdooStatusHeld(OdooStatusHeld::PATH_INCOMPLETE);
        }

        return implode(' / ', $names);
    }
}
