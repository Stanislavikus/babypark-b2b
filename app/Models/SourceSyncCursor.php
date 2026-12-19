<?php

namespace App\Models;

use App\Enums\SourceSyncCursorState;
use App\Support\Workspace\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Concerns\HasVersion4Uuids as HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class SourceSyncCursor extends Model
{
    use BelongsToWorkspace;
    use HasFactory;
    use HasUuids;

    protected $fillable = [
        'workspace_id',
        'data_source_id',
        'scope',
        'cursor',
        'state',
        'last_attempt_at',
        'last_success_at',
        'last_error_at',
        'last_full_reconcile_at',
        'last_error_code',
        'last_error_message',
        'lock_token',
        'locked_until',
    ];

    protected function casts(): array
    {
        return [
            'cursor' => 'array',
            'state' => SourceSyncCursorState::class,
            'last_attempt_at' => 'datetime',
            'last_success_at' => 'datetime',
            'last_error_at' => 'datetime',
            'last_full_reconcile_at' => 'datetime',
            'locked_until' => 'datetime',
        ];
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    public function dataSource(): BelongsTo
    {
        return $this->belongsTo(DataSource::class);
    }
}
