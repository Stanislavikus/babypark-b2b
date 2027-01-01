<?php

namespace App\Models;

use App\Support\Workspace\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Concerns\HasVersion4Uuids as HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class SourceCategory extends Model
{
    use BelongsToWorkspace;
    use HasFactory;
    use HasUuids;

    protected $fillable = [
        'workspace_id',
        'data_source_id',
        'external_id',
        'parent_external_id',
        'name',
        'localized_names',
        'sort_order',
        'missing_since',
    ];

    protected function casts(): array
    {
        return [
            'localized_names' => 'array',
            'sort_order' => 'integer',
            'missing_since' => 'datetime',
        ];
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    public function dataSource(): BelongsTo
    {
        return $this->belongsTo(DataSource::class);
    }

    public function productSourceCategories(): HasMany
    {
        return $this->hasMany(ProductSourceCategory::class);
    }
}
