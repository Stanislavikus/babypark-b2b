<?php

namespace Tests\Concerns;

use App\Models\Product;
use App\Models\ProductLocalizedValueProvenance;
use App\Models\Workspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

trait CreatesLocalizedProductFixtures
{
    /**
     * @param  list<string>  $locales
     */
    protected function localizedWorkspace(
        array $locales = ['uk', 'ru', 'en', 'de'],
        string $primary = 'uk',
        string $name = 'Localized workspace',
    ): Workspace {
        return Workspace::query()->create([
            'name' => $name.' '.Str::random(5),
            'is_default' => false,
            'content_primary_locale' => $primary,
            'content_locales' => $locales,
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    protected function localizedProduct(Workspace $workspace, array $attributes = []): Product
    {
        return Product::withoutWorkspaceScope()->create(array_merge([
            'workspace_id' => $workspace->id,
            'onec_guid' => (string) Str::uuid(),
            'sku' => 'L1-'.Str::random(8),
            'name' => 'Коляска',
            'is_active' => true,
        ], $attributes));
    }

    protected function provenanceRow(Product $product, string $field, string $locale): ?ProductLocalizedValueProvenance
    {
        return ProductLocalizedValueProvenance::withoutWorkspaceScope()
            ->where('workspace_id', $product->workspace_id)
            ->where('product_id', $product->id)
            ->where('field', $field)
            ->where('locale', $locale)
            ->first();
    }

    protected function provenanceCount(Product $product): int
    {
        return ProductLocalizedValueProvenance::withoutWorkspaceScope()
            ->where('product_id', $product->id)
            ->count();
    }

    /** @return array<string, string> the stored translation object, read straight from the database */
    protected function storedTranslations(Product $product, string $field): array
    {
        $raw = DB::table('products')->where('id', $product->id)->value($field.'_translations');

        return is_string($raw) ? (array) json_decode($raw, true) : [];
    }

    protected function storedProjection(Product $product, string $field): mixed
    {
        return DB::table('products')->where('id', $product->id)->value($field);
    }
}
