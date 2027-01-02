<?php

namespace App\Models;

use App\Support\Workspace\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Concerns\HasVersion4Uuids as HasUuids;
use Illuminate\Database\Eloquent\Model;

/** The category tree of a shop as other systems know it: a permanent id and the version of the tree. */
final class CategoryCatalogue extends Model
{
    use BelongsToWorkspace;
    use HasUuids;

    protected $fillable = [
        'workspace_id',
        'tree_version',
    ];

    protected function casts(): array
    {
        return [
            'tree_version' => 'integer',
        ];
    }
}
