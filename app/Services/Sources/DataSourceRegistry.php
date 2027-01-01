<?php

namespace App\Services\Sources;

use App\Enums\DataSourceType;
use App\Models\DataSource;
use App\Models\Workspace;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;

final class DataSourceRegistry
{
    public function platform(Workspace $workspace): DataSource
    {
        $existing = DataSource::withoutWorkspaceScope()
            ->where('workspace_id', $workspace->id)
            ->where('code', 'platform')
            ->first();

        if ($existing !== null) {
            return $existing;
        }

        try {
            return DataSource::withoutWorkspaceScope()->create([
                'workspace_id' => $workspace->id,
                'code' => 'platform',
                'type' => DataSourceType::Platform,
                'name' => 'Платформа',
                'sort_order' => 0,
                'is_active' => true,
            ]);
        } catch (UniqueConstraintViolationException) {
            return DataSource::withoutWorkspaceScope()
                ->where('workspace_id', $workspace->id)
                ->where('code', 'platform')
                ->firstOrFail();
        }
    }

    /**
     * @return Collection<int, DataSource>
     */
    public function forWorkspace(Workspace $workspace): Collection
    {
        $platformType = DataSourceType::Platform->value;

        return DataSource::withoutWorkspaceScope()
            ->where('workspace_id', $workspace->id)
            ->orderByRaw('CASE WHEN type = ? THEN 0 ELSE 1 END', [$platformType])
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();
    }

    public function find(Workspace $workspace, string $id): ?DataSource
    {
        return DataSource::withoutWorkspaceScope()
            ->where('workspace_id', $workspace->id)
            ->whereKey($id)
            ->first();
    }
}
