<?php

namespace App\Models;

use App\Support\Workspace\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Category extends Model
{
    use BelongsToWorkspace;
    use HasFactory;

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
