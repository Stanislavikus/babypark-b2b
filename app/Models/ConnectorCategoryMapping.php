<?php

namespace App\Models;

use App\Services\ProductStructure\ProductTypeByCategory;
use App\Support\Workspace\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Concerns\HasVersion4Uuids as HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class ConnectorCategoryMapping extends Model
{
    use BelongsToWorkspace;
    use HasUuids;

    protected $fillable = [
        'workspace_id',
        'connector_account_id',
        'category_id',
        'external_category_id',
        'adobe_product_attribute_set_id',
    ];

    protected static function booted(): void
    {
        self::saved(static function (self $mapping): void {
            if ($mapping->wasRecentlyCreated || $mapping->wasChanged('adobe_product_attribute_set_id')) {
                app(ProductTypeByCategory::class)->assign((string) $mapping->workspace_id, [(int) $mapping->category_id]);
            }
        });
        self::deleted(static fn (self $mapping) => app(ProductTypeByCategory::class)->assign((string) $mapping->workspace_id, [(int) $mapping->category_id]));
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    public function connectorAccount(): BelongsTo
    {
        return $this->belongsTo(ConnectorAccount::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function adobeProductAttributeSet(): BelongsTo
    {
        return $this->belongsTo(AdobeProductAttributeSet::class, 'adobe_product_attribute_set_id');
    }
}
