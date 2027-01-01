<?php

namespace App\Models;

use App\Services\Ai\Attributes\PageRole;
use App\Support\Workspace\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Concerns\HasVersion4Uuids as HasUuids;
use Illuminate\Database\Eloquent\Model;

/** What one page of the internet says about one product. Every page speaks for itself: no page replaces the words of another. */
final class ProductCharacteristicPage extends Model
{
    use BelongsToWorkspace;
    use HasUuids;

    protected $fillable = ['workspace_id', 'product_id', 'identity', 'url_hash', 'url', 'name', 'role', 'model', 'asked', 'stated'];

    protected function casts(): array
    {
        return ['role' => PageRole::class, 'asked' => 'array', 'stated' => 'array'];
    }
}
