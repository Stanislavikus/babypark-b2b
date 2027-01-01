<?php

namespace App\Services\Catalog\Brands;

use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;

/** Categories of the platform a site of a brand can be attached to: those where the brand has products, and the ones above them. */
final class BrandCategories
{
    /**
     * @param  list<int>  $also  kept in the list although the brand has no products there any more
     * @return array<int, string> category => its path
     */
    public static function options(Brand $brand, array $also = []): array
    {
        $categories = Category::withoutWorkspaceScope()->where('workspace_id', $brand->workspace_id)->get(['id', 'parent_id', 'name', 'localized_names'])->keyBy('id');
        $used = Product::withoutWorkspaceScope()->where('workspace_id', $brand->workspace_id)->where('brand_id', $brand->id)->whereNotNull('category_id')
            ->distinct()->pluck('category_id')->merge($also)->all();
        $options = [];
        foreach ($used as $id) {
            $path = [];
            for ($category = $categories->get($id); $category !== null && ! isset($path[$category->id]); $category = $categories->get($category->parent_id)) {
                $path[$category->id] = $category->nameFor(app()->getLocale());
            }
            $path = array_reverse($path, true);
            $names = [];
            foreach ($path as $step => $name) {
                $names[] = $name;
                $options[$step] = implode(' › ', $names);
            }
        }
        asort($options);

        return $options;
    }
}
