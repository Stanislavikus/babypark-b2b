<?php

namespace App\Models;

use App\Enums\DataSourceType;
use App\Support\Workspace\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Concerns\HasVersion4Uuids as HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Validation\ValidationException;

final class DataSource extends Model
{
    use BelongsToWorkspace;
    use HasFactory;
    use HasUuids;

    public const CODE_PATTERN = '/^[a-z0-9_-]+$/';

    protected $fillable = [
        'workspace_id',
        'code',
        'type',
        'name',
        'settings',
        'sort_order',
        'is_active',
    ];

    protected static function booted(): void
    {
        self::saving(function (DataSource $dataSource): void {
            $code = (string) $dataSource->getAttribute('code');
            if ($code !== '' && preg_match(self::CODE_PATTERN, $code) !== 1) {
                throw ValidationException::withMessages([
                    'code' => 'Код джерела може містити лише малі латинські літери, цифри, дефіс та підкреслення.',
                ]);
            }
        });
    }

    protected function casts(): array
    {
        return [
            'type' => DataSourceType::class,
            'settings' => 'array',
            'sort_order' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    public function sourceCategories(): HasMany
    {
        return $this->hasMany(SourceCategory::class);
    }

    public function products(): HasMany
    {
        return $this->hasMany(Product::class);
    }

    public function sourceRecords(): HasMany
    {
        return $this->hasMany(SourceRecord::class);
    }

    public function sourceSyncCursors(): HasMany
    {
        return $this->hasMany(SourceSyncCursor::class);
    }
}
