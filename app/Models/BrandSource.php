<?php

namespace App\Models;

use App\Enums\BrandSourceReason;
use App\Enums\BrandSourceState;
use App\Support\Workspace\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Concerns\HasVersion4Uuids as HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One address of the manufacturer: a whole site or a section of it. Written only by BrandSourceRegistry. */
class BrandSource extends Model
{
    use BelongsToWorkspace;
    use HasUuids;

    protected $fillable = ['workspace_id', 'brand_id', 'host', 'path', 'language', 'state', 'reason', 'linked_from', 'decided_by_user_id', 'decided_at'];

    protected function casts(): array
    {
        return ['state' => BrandSourceState::class, 'reason' => BrandSourceReason::class, 'decided_at' => 'datetime'];
    }

    public function brand(): BelongsTo
    {
        return $this->belongsTo(Brand::class);
    }
}
