<?php

namespace App\Models;

use App\Services\Ai\BuyerVoice\BuyerVoiceCardObserver;
use App\Support\Workspace\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Concerns\HasVersion4Uuids as HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

#[ObservedBy(BuyerVoiceCardObserver::class)]
class Brand extends Model
{
    use BelongsToWorkspace;
    use HasUuids;

    protected $fillable = [
        'workspace_id',
        'name',
        'logo_media_asset_id',
        'short_description',
        'country_code',
        'website_url',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    public function logo(): BelongsTo
    {
        return $this->belongsTo(MediaAsset::class, 'logo_media_asset_id');
    }

    public function products(): HasMany
    {
        return $this->hasMany(Product::class);
    }

    public function sources(): HasMany
    {
        return $this->hasMany(BrandSource::class);
    }

    public function lookup(): HasOne
    {
        return $this->hasOne(BrandLookup::class);
    }
}
