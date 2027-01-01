<?php

namespace App\Models;

use App\Enums\AiProcessVersionStatus;
use App\Jobs\Catalog\AssignProductTypesJob;
use App\Services\Ai\Names\NameSettings;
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

    protected static function booted(): void
    {
        // The names dictionary says which category a type of goods belongs to, and the type of a product follows its category.
        self::saved(static function (self $version): void {
            if ($version->process === NameSettings::PROCESS && $version->status === AiProcessVersionStatus::Active) {
                foreach ($version->workspace_id === null ? Workspace::query()->pluck('id') : [$version->workspace_id] as $workspaceId) {
                    AssignProductTypesJob::dispatch((string) $workspaceId);
                }
            }
        });
    }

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
