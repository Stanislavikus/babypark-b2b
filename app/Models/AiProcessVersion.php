<?php

namespace App\Models;

use App\Enums\AiProcessVersionStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasVersion4Uuids as HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Not workspace-scoped, because a row without a workspace is the platform standard. Read it only through `ownedBy()`.
 */
class AiProcessVersion extends Model
{
    use HasUuids;

    public const PLATFORM_OWNER = 'platform';

    protected $fillable = [
        'workspace_id', 'process', 'version', 'status', 'settings', 'created_by', 'published_by', 'published_at',
    ];

    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'status' => AiProcessVersionStatus::class,
            'settings' => 'array',
            'published_at' => 'datetime',
        ];
    }

    /** @return Builder<self> */
    public static function ownedBy(?Workspace $workspace, string $process): Builder
    {
        return self::query()
            ->where('owner_key', $workspace === null ? self::PLATFORM_OWNER : (string) $workspace->id)
            ->where('process', $process);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function publisher(): BelongsTo
    {
        return $this->belongsTo(User::class, 'published_by');
    }
}
