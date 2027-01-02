<?php

namespace App\Models;

use App\Support\Workspace\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;

/** A comparison of our links and versions with what the receiver really holds. */
final class ClassificationReconciliation extends Model
{
    use BelongsToWorkspace;

    public const UPDATED_AT = null;

    protected $fillable = [
        'workspace_id',
        'connection_id',
        'tree_version',
        'links',
        'is_matched',
        'differences',
    ];

    protected function casts(): array
    {
        return [
            'tree_version' => 'integer',
            'links' => 'integer',
            'is_matched' => 'boolean',
            'differences' => 'array',
        ];
    }
}
