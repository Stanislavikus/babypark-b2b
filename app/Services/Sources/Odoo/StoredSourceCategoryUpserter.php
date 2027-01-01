<?php

namespace App\Services\Sources\Odoo;

use App\Models\DataSource;
use App\Models\SourceCategory;
use Illuminate\Support\Carbon;

final class StoredSourceCategoryUpserter
{
    /**
     * @param  array{
     *     external_id: string,
     *     parent_external_id: ?string,
     *     name: string,
     *     localized_names?: array<string, string>
     * }  $payload
     */
    public function upsert(DataSource $dataSource, array $payload): void
    {
        SourceCategory::withoutWorkspaceScope()->updateOrCreate(
            [
                'workspace_id' => $dataSource->workspace_id,
                'data_source_id' => $dataSource->id,
                'external_id' => $payload['external_id'],
            ],
            [
                'parent_external_id' => $payload['parent_external_id'],
                'name' => $payload['name'],
                'localized_names' => $payload['localized_names'] ?? [],
                'missing_since' => null,
            ],
        );
    }

    public function markMissing(DataSource $dataSource, string $externalId): void
    {
        SourceCategory::withoutWorkspaceScope()
            ->where('workspace_id', $dataSource->workspace_id)
            ->where('data_source_id', $dataSource->id)
            ->where('external_id', $externalId)
            ->update(['missing_since' => Carbon::now()]);
    }

    /**
     * @param  list<string>  $seenExternalIds
     */
    public function markAbsentAsMissing(DataSource $dataSource, array $seenExternalIds, bool $listingComplete): void
    {
        if (! $listingComplete) {
            return;
        }

        $seen = array_fill_keys($seenExternalIds, true);

        SourceCategory::withoutWorkspaceScope()
            ->where('workspace_id', $dataSource->workspace_id)
            ->where('data_source_id', $dataSource->id)
            ->orderBy('id')
            ->each(function (SourceCategory $category) use ($seen): void {
                if (isset($seen[$category->external_id])) {
                    if ($category->missing_since !== null) {
                        $category->missing_since = null;
                        $category->save();
                    }

                    return;
                }

                if ($category->missing_since === null) {
                    $category->missing_since = Carbon::now();
                    $category->save();
                }
            });
    }
}
