<?php

namespace App\Models;

use App\Support\Workspace\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Concerns\HasVersion4Uuids as HasUuids;
use Illuminate\Database\Eloquent\Model;

/** A declined proposal to make products variants of one product. */
class VariantGroupRejection extends Model
{
    use BelongsToWorkspace;
    use HasUuids;

    protected $fillable = ['workspace_id', 'fingerprint', 'product_ids', 'rejected_by'];

    protected function casts(): array
    {
        return ['product_ids' => 'array'];
    }
}
