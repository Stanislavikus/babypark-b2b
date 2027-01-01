<?php

namespace App\Models;

use App\Enums\SyncRunMode;
use App\Enums\SyncRunStatus;
use App\Enums\SyncSemanticOperation;
use App\Support\Workspace\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Concerns\HasVersion4Uuids as HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SyncRun extends Model
{
    use BelongsToWorkspace;
    use HasFactory;
    use HasUuids;

    protected $fillable = [
        'workspace_id',
        'sync_configuration_id',
        'configuration_revision',
        'mode',
        'semantic_operation',
        'status',
        'initiated_by_user_id',
        'configuration_snapshot',
        'source_preview_run_id',
        'started_at',
        'completed_at',
        'queued_abandon_after',
        'queue_dispatch_confirmed_at',
        'writer_deadline_at',
        'recoverable_after',
        'only_changed',
    ];

    protected function casts(): array
    {
        return [
            'mode' => SyncRunMode::class,
            'semantic_operation' => SyncSemanticOperation::class,
            'status' => SyncRunStatus::class,
            'configuration_snapshot' => 'array',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
            'queued_abandon_after' => 'datetime',
            'queue_dispatch_confirmed_at' => 'datetime',
            'writer_deadline_at' => 'datetime',
            'recoverable_after' => 'datetime',
            'only_changed' => 'boolean',
        ];
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    public function syncConfiguration(): BelongsTo
    {
        return $this->belongsTo(SyncConfiguration::class);
    }

    public function initiatedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'initiated_by_user_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(SyncRunItem::class);
    }

    public function sourcePreviewRun(): BelongsTo
    {
        return $this->belongsTo(self::class, 'source_preview_run_id');
    }
}
