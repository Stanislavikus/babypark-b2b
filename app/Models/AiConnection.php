<?php

namespace App\Models;

use App\Support\Workspace\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Concerns\HasVersion4Uuids as HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AiConnection extends Model
{
    use BelongsToWorkspace;
    use HasUuids;

    public const CHECK_OK = 'ok';

    protected $hidden = ['credentials'];

    protected $fillable = [
        'workspace_id',
        'driver',
        'label',
        'credentials',
        'is_enabled',
        'settings',
        'last_check_at',
        'last_check_status',
        'models_synced_at',
    ];

    protected $attributes = ['is_enabled' => false];

    protected function casts(): array
    {
        return [
            'credentials' => 'encrypted:array',
            'is_enabled' => 'boolean',
            'settings' => 'array',
            'last_check_at' => 'datetime',
            'models_synced_at' => 'datetime',
        ];
    }

    public function models(): HasMany
    {
        return $this->hasMany(AiModel::class);
    }
}
