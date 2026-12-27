<?php

namespace App\Models;

use App\Enums\BrandSourceReason;
use App\Enums\BrandSourceState;
use App\Services\Catalog\Brands\BrandAddress;
use App\Support\Workspace\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Concerns\HasVersion4Uuids as HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/** One address of the manufacturer: a whole site or a section of it. Written only by BrandSourceRegistry. */
class BrandSource extends Model
{
    use BelongsToWorkspace;
    use HasUuids;

    protected $fillable = ['workspace_id', 'brand_id', 'host', 'path', 'url', 'language', 'state', 'reason', 'linked_from',
        'for_all_categories', 'takes_facts', 'for_buyers', 'fits', 'note', 'decided_by_user_id', 'decided_at'];

    protected function casts(): array
    {
        return ['state' => BrandSourceState::class, 'reason' => BrandSourceReason::class, 'decided_at' => 'datetime',
            'for_all_categories' => 'boolean', 'takes_facts' => 'boolean', 'for_buyers' => 'boolean', 'fits' => 'boolean'];
    }

    public function brand(): BelongsTo
    {
        return $this->belongsTo(Brand::class);
    }

    /** Categories of the platform, never those of a source or a channel. */
    public function categories(): BelongsToMany
    {
        return $this->belongsToMany(Category::class, 'brand_source_categories');
    }

    public function address(): ?BrandAddress
    {
        return BrandAddress::parse($this->host.$this->path);
    }

    /** What a buyer and the search open. */
    public function link(): string
    {
        return $this->url ?? 'https://'.$this->host.$this->path;
    }
}
