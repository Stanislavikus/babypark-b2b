<?php

namespace App\Services\Sources\Categories;

use App\Models\DataSource;
use App\Models\SourceCategory;

final class StoredSourceCategoryReader implements SourceCategoryReader
{
    public function listFor(DataSource $dataSource): array
    {
        $rows = SourceCategory::withoutWorkspaceScope()
            ->where('workspace_id', $dataSource->workspace_id)
            ->where('data_source_id', $dataSource->id)
            ->orderBy('sort_order')
            ->orderBy('name')
            ->orderBy('external_id')
            ->get();

        $nodes = [];

        foreach ($rows as $row) {
            $stored = is_array($row->localized_names) ? $row->localized_names : [];

            $nodes[] = new SourceCategoryNode(
                ref: (string) $row->external_id,
                parentRef: $row->parent_external_id !== null ? (string) $row->parent_external_id : null,
                name: (string) $row->name,
                localizedNames: $stored,
                sortOrder: (int) $row->sort_order,
                isMissing: $row->missing_since !== null,
            );
        }

        return $nodes;
    }
}
