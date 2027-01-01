<?php

namespace App\Models;

use App\Support\Workspace\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Concerns\HasVersion4Uuids as HasUuids;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\Pivot;

final class ProductSourceCategory extends Pivot
{
    use BelongsToWorkspace;
    use HasUuids;

    public $incrementing = false;

    protected $table = 'product_source_categories';

    protected $fillable = [
        'workspace_id',
        'product_id',
        'source_category_id',
    ];

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function sourceCategory(): BelongsTo
    {
        return $this->belongsTo(SourceCategory::class);
    }
}
