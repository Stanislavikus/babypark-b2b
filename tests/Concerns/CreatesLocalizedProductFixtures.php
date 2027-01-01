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

    /**
     * The stored translation object, read straight from the database.
     *
     * Keys are sorted: MySQL stores a JSON object with its own key order (shorter keys first, then
     * alphabetical: `{"ru": …, "uk": …}`), SQLite keeps the written order, and no code may depend on
     * either. Compare with assertSameMap().
     *
     * @return array<string, string>
     */
    protected function storedTranslations(Product $product, string $field): array
    {
        $raw = DB::table('products')->where('id', $product->id)->value($field.'_translations');
        $map = is_string($raw) ? (array) json_decode($raw, true) : [];
        ksort($map, SORT_STRING);

        return $map;
    }

    /**
     * Same keys with the same values (strict: types included), whatever the key order is.
     *
     * @param  array<string, mixed>  $expected
     * @param  array<string, mixed>  $actual
     */
    protected function assertSameMap(array $expected, array $actual, string $message = ''): void
    {
        ksort($expected, SORT_STRING);
        ksort($actual, SORT_STRING);

        $this->assertSame($expected, $actual, $message);
    }

    /**
     * The raw text of a JSON column is a JSON OBJECT with exactly these keys and values, whatever
     * whitespace or key order the database engine gives it back in.
     *
     * @param  array<string, mixed>  $expected
     */
    protected function assertSameJsonObject(array $expected, mixed $raw, string $message = ''): void
    {
        $this->assertIsString($raw, $message ?: 'The column holds a JSON text.');

        $decoded = json_decode($raw, false, 512, JSON_THROW_ON_ERROR);
        $this->assertInstanceOf(\stdClass::class, $decoded, $message ?: 'The column holds a JSON object, not an array or a scalar.');

        $this->assertSameMap($expected, (array) $decoded, $message);
    }

    protected function storedProjection(Product $product, string $field): mixed
    {
        return DB::table('products')->where('id', $product->id)->value($field);
    }
}
