<?php

namespace App\Services\Sources\Categories;

use App\Models\Category;
use App\Models\DataSource;

final class PlatformSourceCategoryReader implements SourceCategoryReader
{
    public function listFor(DataSource $dataSource): array
    {
        $categories = Category::withoutWorkspaceScope()
            ->where('workspace_id', $dataSource->workspace_id)
            ->orderBy('sort_order')
            ->orderBy('name')
            ->orderBy('id')
            ->get();

        $nodes = [];

        foreach ($categories as $category) {
            $localized = $category->localizedNames();
            unset($localized['uk']);

            $nodes[] = new SourceCategoryNode(
                ref: (string) $category->id,
                parentRef: $category->parent_id !== null ? (string) $category->parent_id : null,
                name: (string) $category->name,
                localizedNames: $localized,
                sortOrder: (int) $category->sort_order,
                isMissing: false,
            );
        }

        return $nodes;
    }
}
