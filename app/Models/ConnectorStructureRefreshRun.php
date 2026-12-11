<?php

namespace App\Models;

use App\Enums\ConnectorStructureRefreshRunStatus;
use App\Support\Workspace\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Concerns\HasVersion4Uuids as HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class ConnectorStructureRefreshRun extends Model
{
    use BelongsToWorkspace;
    use HasUuids;

    protected $fillable = [
        'workspace_id',
        'connector_account_id',
        'started_at',
        'finished_at',
        'status',
        'error_message',
        'diff_counts',
        'duration_ms',
    ];

    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
            'status' => ConnectorStructureRefreshRunStatus::class,
            'diff_counts' => 'array',
            'duration_ms' => 'integer',
        ];
    }

    public function connectorAccount(): BelongsTo
    {
        return $this->belongsTo(ConnectorAccount::class);
    }
}
