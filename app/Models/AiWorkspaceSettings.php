<?php

namespace App\Models;

use App\Support\Workspace\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Concerns\HasVersion4Uuids as HasUuids;
use Illuminate\Database\Eloquent\Model;

class AiWorkspaceSettings extends Model
{
    use BelongsToWorkspace;
    use HasUuids;

    protected $table = 'ai_workspace_settings';

    protected $fillable = ['workspace_id', 'is_enabled', 'budget_total_usd', 'platform_limit_usd', 'settings'];

    protected $attributes = ['is_enabled' => false];

    protected function casts(): array
    {
        return [
            'is_enabled' => 'boolean',
            'budget_total_usd' => 'decimal:4',
            'platform_limit_usd' => 'decimal:4',
            'settings' => 'array',
        ];
    }
}
