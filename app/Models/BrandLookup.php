<?php

namespace App\Models;

use App\Enums\AiFailure;
use App\Enums\BrandLookupState;
use App\Support\Workspace\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Concerns\HasVersion4Uuids as HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** What the search has found for a brand and nobody has decided yet. The brand itself is changed only by a decision. */
class BrandLookup extends Model
{
    use BelongsToWorkspace;
    use HasUuids;

    protected $fillable = ['workspace_id', 'brand_id', 'state', 'failure', 'country_code', 'website_url', 'is_certain', 'logos', 'refused', 'found_at'];

    protected function casts(): array
    {
        return [
            'state' => BrandLookupState::class, 'failure' => AiFailure::class, 'is_certain' => 'boolean',
            'logos' => 'array', 'refused' => 'array', 'found_at' => 'datetime',
        ];
    }

    public function brand(): BelongsTo
    {
        return $this->belongsTo(Brand::class);
    }

    public function hasRefused(string $kind, string $value): bool
    {
        return in_array($value, $this->refused[$kind] ?? [], true);
    }
}
