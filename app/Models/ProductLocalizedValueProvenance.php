<?php

namespace App\Models;

use App\Enums\LocalizedProductField;
use App\Enums\LocalizedValueOrigin;
use App\Support\Workspace\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Provenance of one localized Product core text value (one row per workspace, product, field, locale).
 * Stores no text: see docs/03-DOMAIN_MODEL.md → "Multilingual product content" §4.
 */
class ProductLocalizedValueProvenance extends Model
{
    use BelongsToWorkspace;

    protected $table = 'product_localized_value_provenance';

    protected $fillable = [
        'workspace_id',
        'product_id',
        'field',
        'locale',
        'origin',
        'source_locale',
        'source_hash',
        'confirmed_by_user_id',
        'confirmed_at',
        'ai_suggestion_id',
    ];

    protected function casts(): array
    {
        return [
            'field' => LocalizedProductField::class,
            'origin' => LocalizedValueOrigin::class,
            'confirmed_at' => 'datetime',
        ];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function confirmedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmed_by_user_id');
    }
}
