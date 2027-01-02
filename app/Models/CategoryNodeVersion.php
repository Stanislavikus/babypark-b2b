<?php

namespace App\Models;

use App\Support\Workspace\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/** What a category was called and where it stood from this version of the tree on. */
final class CategoryNodeVersion extends Model
{
    use BelongsToWorkspace;

    public const UPDATED_AT = null;

    protected $fillable = [
        'workspace_id',
        'category_id',
        'tree_version',
        'public_id',
        'parent_public_id',
        'name',
        'is_active',
        'actor_id',
    ];

    protected static function booted(): void
    {
        self::updating(static fn () => throw new LogicException('History is never rewritten.'));
        self::deleting(static fn () => throw new LogicException('History is never erased.'));
    }

    protected function casts(): array
    {
        return [
            'category_id' => 'integer',
            'tree_version' => 'integer',
            'is_active' => 'boolean',
            'actor_id' => 'integer',
        ];
    }
}
