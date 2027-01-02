<?php

namespace App\Models;

use App\Services\Catalog\Classification\CatalogueHistory;
use App\Support\Workspace\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class Category extends Model
{
    use BelongsToWorkspace;
    use HasFactory;
    use SoftDeletes;

    /** A deleted category is kept in the archive: its id is known to other systems and is never given to another one. */
    public const string DELETED_AT = 'archived_at';

    /** @return list<string> */
    public static function contentLocales(): array
    {
        /** @var list<string> $locales */
        $locales = config('content_locales.locales', ['uk', 'ru', 'en']);

        return $locales;
    }

    public static function primaryContentLocale(): string
    {
        return (string) config('content_locales.primary', 'uk');
    }

    /** @return list<string> */
    public static function secondaryContentLocales(): array
    {
        return array_values(array_filter(
            self::contentLocales(),
            fn (string $locale): bool => $locale !== self::primaryContentLocale(),
        ));
    }

    public static function localizedNameFormField(string $locale): string
    {
        return $locale === self::primaryContentLocale() ? 'name' : 'name_'.$locale;
    }

    protected $fillable = [
        'workspace_id',
        'onec_guid',
        'name',
        'localized_names',
        'parent_id',
        'sort_order',
        'is_active',
        'stock_display_threshold',
    ];

    protected static function booted(): void
    {
        static::creating(static function (Category $category): void {
            $category->setAttribute('public_id', (string) Str::uuid());
        });
    }

    /** A change of the tree and its history are one transaction, also when events are off. */
    public function save(array $options = []): bool
    {
        if ($this->exists && ! $this->isDirty(['name', 'parent_id', 'is_active', self::DELETED_AT])) {
            return parent::save($options);
        }

        return DB::transaction(function () use ($options): bool {
            $saved = parent::save($options);
            if ($saved) {
                app(CatalogueHistory::class)->changed($this);
            }

            return $saved;
        });
    }

    public function delete(): ?bool
    {
        return DB::transaction(function (): ?bool {
            $deleted = parent::delete();
            if ($deleted) {
                app(CatalogueHistory::class)->changed($this);
            }

            return $deleted;
        });
    }

    protected function casts(): array
    {
        return [
            'localized_names' => 'array',
            'sort_order' => 'integer',
            'is_active' => 'boolean',
            'stock_display_threshold' => 'integer',
        ];
    }

    /** @return array<string, string> */
    public function localizedNames(): array
    {
        $stored = is_array($this->localized_names) ? $this->localized_names : [];
        $names = ['uk' => (string) $this->name];

        foreach (self::contentLocales() as $locale) {
            if ($locale === self::primaryContentLocale()) {
                continue;
            }

            $value = $stored[$locale] ?? null;
            if (! is_string($value)) {
                continue;
            }

            $trimmed = trim($value);
            if ($trimmed !== '') {
                $names[$locale] = $trimmed;
            }
        }

        return $names;
    }

    public function nameFor(string $locale): string
    {
        $names = $this->localizedNames();

        return $names[$locale] ?? (string) $this->name;
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(Category::class, 'parent_id');
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    public function children(): HasMany
    {
        return $this->hasMany(Category::class, 'parent_id')
            ->orderBy('sort_order')
            ->orderBy('name')
            ->orderBy('id');
    }

    public function products(): HasMany
    {
        return $this->hasMany(Product::class);
    }
}
