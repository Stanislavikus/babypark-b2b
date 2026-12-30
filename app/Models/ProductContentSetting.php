<?php

namespace App\Models;

use App\Support\Workspace\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Concerns\HasVersion4Uuids as HasUuids;
use Illuminate\Database\Eloquent\Model;

/** The exception of one product: which texts to write for it. Holds only what differs from the settings above it. */
final class ProductContentSetting extends Model
{
    use BelongsToWorkspace;
    use HasUuids;

    protected $fillable = ['workspace_id', 'product_id', 'rules'];

    protected function casts(): array
    {
        return ['rules' => 'array'];
    }
}
