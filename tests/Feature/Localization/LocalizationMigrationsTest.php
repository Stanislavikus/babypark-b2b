<?php

namespace Tests\Feature\Localization;

use App\Models\Workspace;
use App\Services\Localization\ProductTranslationsBackfill;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\CreatesLocalizedProductFixtures;
use Tests\TestCase;

/**
 * Up / down / up of the three L-1 migrations on the test database (SQLite).
 * The same round trip on MySQL 8 is run on the stand: this sandbox has no MySQL.
 */
final class LocalizationMigrationsTest extends TestCase
{
    use CreatesLocalizedProductFixtures;

    private const WORKSPACES = 'migrations/2026_12_21_100000_add_content_locales_to_workspaces_table.php';

    private const PROVENANCE = 'migrations/2026_12_21_100100_create_product_localized_value_provenance_table.php';

    private const PRODUCTS = 'migrations/2026_12_21_100200_add_translations_columns_to_products_table.php';

    protected function setUp(): void
    {
        parent::setUp();

        Artisan::call('migrate:fresh');
    }

    private function migration(string $path): object
    {
        return require database_path($path);
    }

    private function defaultProductTypeId(string $workspaceId): string
    {
        return (string) DB::table('product_types')->where('workspace_id', $workspaceId)->where('is_default', true)->value('id');
    }

    /** @param array<string, mixed> $attributes */
    private function rawProduct(string $workspaceId, array $attributes): int
    {
        return DB::table('products')->insertGetId(array_merge([
            'workspace_id' => $workspaceId,
            'product_type_id' => $this->defaultProductTypeId($workspaceId),
            'name' => 'Product',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ], $attributes));
    }

    #[Test]
    public function the_backfill_works_before_the_columns_of_later_fields_exist(): void
    {
        $id = $this->rawProduct((string) DB::table('workspaces')->value('id'), ['name' => 'Коляска', 'name_translations' => null]);
        $later = $this->migration('migrations/2026_12_27_190000_add_buyer_texts_to_products.php');
        $later->down();

        app(ProductTranslationsBackfill::class)->run();
        $this->assertSame(['uk' => 'Коляска'], json_decode((string) DB::table('products')->where('id', $id)->value('name_translations'), true));

        $later->up();
        $this->assertTrue(Schema::hasColumns('products', ['buyer_summary', 'faq_translations']));
    }

    #[Test]
    public function workspaces_migration_backfills_existing_rows_and_round_trips(): void
    {
        $migration = $this->migration(self::WORKSPACES);
        $migration->down();

        $this->assertFalse(Schema::hasColumn('workspaces', 'content_primary_locale'));
        $this->assertFalse(Schema::hasColumn('workspaces', 'content_locales'));

        $existing = (string) Str::uuid();
        DB::table('workspaces')->insert(['id' => $existing, 'name' => 'Legacy', 'is_default' => false, 'default_vat_rate' => 20, 'created_at' => now(), 'updated_at' => now()]);

        $migration->up();
        $migration->up(); // idempotent

        foreach (DB::table('workspaces')->get() as $row) {
            $this->assertSame('uk', $row->content_primary_locale);
            $this->assertSame(['uk', 'ru', 'en', 'de'], json_decode($row->content_locales, true));
        }

        $this->assertSame(2, DB::table('workspaces')->count());

        // A row inserted without the new columns still gets the database default for the primary locale.
        $raw = (string) Str::uuid();
        DB::table('workspaces')->insert(['id' => $raw, 'name' => 'Raw', 'is_default' => false, 'default_vat_rate' => 20, 'created_at' => now(), 'updated_at' => now()]);
        $this->assertSame('uk', DB::table('workspaces')->where('id', $raw)->value('content_primary_locale'));

        $migration->down();
        $this->assertFalse(Schema::hasColumn('workspaces', 'content_locales'));
        $migration->up();
        $this->assertTrue(Schema::hasColumn('workspaces', 'content_locales'));
    }

    #[Test]
    public function provenance_migration_creates_the_table_with_composite_foreign_keys_and_round_trips(): void
    {
        $migration = $this->migration(self::PROVENANCE);

        $this->assertTrue(Schema::hasTable('product_localized_value_provenance'));

        $foreignKeys = collect(Schema::getForeignKeys('product_localized_value_provenance'))
            ->map(fn (array $fk): string => implode(',', $fk['columns']).' -> '.$fk['foreign_table'].'('.implode(',', $fk['foreign_columns']).') on delete '.$fk['on_delete'])
            ->sort()->values()->all();

        $this->assertContains('workspace_id,product_id -> products(workspace_id,id) on delete cascade', $foreignKeys);
        $this->assertContains('workspace_id -> workspaces(id) on delete restrict', $foreignKeys);
        $this->assertContains('confirmed_by_user_id -> users(id) on delete set null', $foreignKeys);
        $this->assertCount(3, $foreignKeys);

        $unique = collect(Schema::getIndexes('product_localized_value_provenance'))
            ->first(fn (array $index): bool => $index['unique'] && $index['columns'] === ['workspace_id', 'product_id', 'field', 'locale']);
        $this->assertNotNull($unique, 'Unique (workspace_id, product_id, field, locale) is missing.');

        $migration->down();
        $this->assertFalse(Schema::hasTable('product_localized_value_provenance'));
        $migration->down(); // idempotent
        $migration->up();
        $migration->up(); // idempotent
        $this->assertTrue(Schema::hasTable('product_localized_value_provenance'));
    }

    #[Test]
    public function products_migration_backfills_the_primary_locale_with_legacy_provenance_and_round_trips(): void
    {
        $migration = $this->migration(self::PRODUCTS);
        $migration->down();

        foreach (['name', 'description', 'meta_title', 'meta_description'] as $field) {
            $this->assertFalse(Schema::hasColumn('products', $field.'_translations'));
        }

        $default = Workspace::query()->where('is_default', true)->sole();
        $second = Workspace::query()->create(['name' => 'Second', 'content_primary_locale' => 'ru', 'content_locales' => ['ru', 'uk']]);

        $full = $this->rawProduct($default->id, ['name' => 'Коляска', 'description' => '<p>Опис</p>', 'meta_title' => 'SEO', 'meta_description' => 'SEO desc']);
        $nameOnly = $this->rawProduct($default->id, ['name' => 'Лише назва', 'description' => '', 'meta_title' => null]);
        $inSecond = $this->rawProduct($second->id, ['name' => 'Коляска RU', 'description' => '<p>Описание</p>']);

        $before = DB::table('products')->orderBy('id')->get(['id', 'name', 'description', 'meta_title', 'meta_description', 'updated_at'])->toArray();

        $migration->up();
        $migration->up(); // idempotent: a second run changes nothing

        $after = DB::table('products')->orderBy('id')->get(['id', 'name', 'description', 'meta_title', 'meta_description', 'updated_at'])->toArray();
        $this->assertSame(serialize($before), serialize($after), 'The migration must not touch the scalar projection columns.');

        $row = fn (int $id): object => DB::table('products')->where('id', $id)->first();

        $this->assertSame(['uk' => 'Коляска'], json_decode($row($full)->name_translations, true));
        $this->assertSame(['uk' => '<p>Опис</p>'], json_decode($row($full)->description_translations, true));
        $this->assertSame(['uk' => 'SEO'], json_decode($row($full)->meta_title_translations, true));
        $this->assertSame(['uk' => 'SEO desc'], json_decode($row($full)->meta_description_translations, true));

        $this->assertSame(['uk' => 'Лише назва'], json_decode($row($nameOnly)->name_translations, true));
        $this->assertSameJsonObject([], $row($nameOnly)->description_translations);
        $this->assertSameJsonObject([], $row($nameOnly)->meta_title_translations);
        $this->assertSameJsonObject([], $row($nameOnly)->meta_description_translations);

        $this->assertSame(['ru' => 'Коляска RU'], json_decode($row($inSecond)->name_translations, true));
        $this->assertSame(['ru' => '<p>Описание</p>'], json_decode($row($inSecond)->description_translations, true));

        $provenance = DB::table('product_localized_value_provenance')->orderBy('product_id')->orderBy('field')->get();
        $this->assertCount(4 + 1 + 2, $provenance);
        foreach ($provenance as $entry) {
            $this->assertSame('legacy_backfill', $entry->origin);
            $this->assertNull($entry->source_locale);
            $this->assertNull($entry->source_hash);
            $this->assertNull($entry->confirmed_by_user_id);
        }
        $this->assertSame(['ru'], $provenance->where('product_id', $inSecond)->pluck('locale')->unique()->values()->all());
        $this->assertSame($second->id, $provenance->firstWhere('product_id', $inSecond)->workspace_id);

        $this->assertSame(0, DB::table('products')->whereNull('name_translations')->orWhereNull('description_translations')->orWhereNull('meta_title_translations')->orWhereNull('meta_description_translations')->count());

        // down() drops the columns and the provenance that described them; up() rebuilds the primary-locale rows.
        $migration->down();
        $this->assertSame(0, DB::table('product_localized_value_provenance')->count());
        $this->assertFalse(Schema::hasColumn('products', 'name_translations'));
        $migration->up();
        $this->assertCount(7, DB::table('product_localized_value_provenance')->get());
        $this->assertSame(['uk' => 'Коляска'], json_decode($row($full)->name_translations, true));
    }
}
