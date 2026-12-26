<?php

namespace App\Services\Sources\Odoo;

use App\Enums\DataSourceType;
use App\Models\DataSource;
use App\Models\Workspace;
use Illuminate\Database\UniqueConstraintViolationException;

final class OdooDataSourceLocator
{
    public function forWorkspace(Workspace $workspace): ?DataSource
    {
        return DataSource::withoutWorkspaceScope()
            ->where('workspace_id', $workspace->id)
            ->where('type', DataSourceType::Odoo)
            ->orderBy('sort_order')
            ->orderBy('created_at')
            ->first();
    }

    public function findOrCreate(Workspace $workspace, string $displayName): DataSource
    {
        $existing = $this->forWorkspace($workspace);

        if ($existing !== null) {
            return $existing;
        }

        try {
            return DataSource::withoutWorkspaceScope()->create([
                'workspace_id' => $workspace->id,
                'code' => 'odoo',
                'type' => DataSourceType::Odoo,
                'name' => $displayName,
                'sort_order' => 10,
                'is_active' => false,
                'settings' => [],
            ]);
        } catch (UniqueConstraintViolationException) {
            return DataSource::withoutWorkspaceScope()
                ->where('workspace_id', $workspace->id)
                ->where('code', 'odoo')
                ->firstOrFail();
        }
    }
}
