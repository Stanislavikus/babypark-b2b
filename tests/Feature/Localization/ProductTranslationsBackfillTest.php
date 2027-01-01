<?php

namespace Tests\Feature\Localization;

use App\Enums\LocalizedValueOrigin;
use App\Models\Product;
use App\Models\Workspace;
use App\Services\Localization\ProductLocalizedValueWriter;
use App\Services\Localization\ProductTranslationsBackfill;
use Database\Seeders\WorkspaceSeeder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\CreatesLocalizedProductFixtures;
use Tests\TestCase;

class ProductTranslationsBackfillTest extends TestCase
{
    use CreatesLocalizedProductFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(WorkspaceSeeder::class);
    }

    /** @param array<string, mixed> $attributes */
    private function rawProduct(Workspace $workspace, array $attributes): int
    {
        return DB::table('products')->insertGetId(array_merge([
            'workspace_id' => $workspace->id,
            'product_type_id' => DB::table('product_types')->where('workspace_id', $workspace->id)->where('is_default', true)->value('id'),
            'name' => 'Product',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ], $attributes));
    }

    /** @return array<string, mixed> */
    private function decoded(int $id, string $field): array
    {
        $raw = DB::table('products')->where('id', $id)->value($field.'_translations');

        if ($raw === null) {
            return ['__null__' => true];
        }

        $map = (array) json_decode($raw, true);
        ksort($map, SORT_STRING); // key order of a JSON object is the database's business

        return $map;
    }

    /** @return list<array<string, mixed>> */
    private function projections(): array
    {
        return DB::table('products')->orderBy('id')->get(['id', 'name', 'description', 'meta_title', 'meta_description', 'updated_at'])
            ->map(fn (object $row): array => (array) $row)->all();
    }

    private function resetTranslations(): void
    {
        DB::table('products')->update([
            'name_translations' => null,
            'description_translations' => null,
            'meta_title_translations' => null,
            'meta_description_translations' => null,
        ]);
        DB::table('product_localized_value_provenance')->delete();
    }

    #[Test]
    public function it_copies_each_non_empty_scalar_into_the_workspace_primary_locale_only(): void
    {
        $default = Workspace::query()->where('is_default', true)->sole();
        $russian = Workspace::query()->create(['name' => 'RU shop', 'content_primary_locale' => 'ru', 'content_locales' => ['ru', 'uk']]);

        $full = $this->rawProduct($default, ['name' => 'Коляска', 'description' => '<p>Опис</p>', 'meta_title' => 'SEO', 'meta_description' => 'SEO desc']);
        $partial = $this->rawProduct($default, ['name' => 'Назва', 'description' => '', 'meta_title' => '   ', 'meta_description' => null]);
        $other = $this->rawProduct($russian, ['name' => 'Коляска RU', 'description' => null]);
        $projectionsBefore = $this->projections();

        $stats = app(ProductTranslationsBackfill::class)->run();

        $this->assertSame(['uk' => 'Коляска'], $this->decoded($full, 'name'));
        $this->assertSame(['uk' => '<p>Опис</p>'], $this->decoded($full, 'description'));
        $this->assertSame(['uk' => 'SEO'], $this->decoded($full, 'meta_title'));
        $this->assertSame(['uk' => 'SEO desc'], $this->decoded($full, 'meta_description'));
        $this->assertSame(['uk' => 'Назва'], $this->decoded($partial, 'name'));
        $this->assertSame([], $this->decoded($partial, 'description'));
        $this->assertSame([], $this->decoded($partial, 'meta_title'));
        $this->assertSame(['ru' => 'Коляска RU'], $this->decoded($other, 'name'));
        $this->assertSame([], $this->decoded($other, 'description'));

        $this->assertSame(6, $stats['values_copied']);
        $this->assertSame(6, $stats['provenance_created']);
        $this->assertSame(3, $stats['products_scanned']);
        $this->assertSame($projectionsBefore, $this->projections(), 'Projection columns and updated_at must stay untouched.');

        $this->assertSame(6, DB::table('product_localized_value_provenance')->where('origin', 'legacy_backfill')->count());
        $this->assertSame($russian->id, DB::table('product_localized_value_provenance')->where('product_id', $other)->value('workspace_id'));
        $this->assertSame('ru', DB::table('product_localized_value_provenance')->where('product_id', $other)->value('locale'));
    }

    #[Test]
    public function a_translation_saved_while_the_backfill_runs_is_kept(): void
    {
        $workspace = Workspace::query()->where('is_default', true)->sole();
        $id = $this->rawProduct($workspace, ['name' => 'Коляска']);
        $this->resetTranslations();
        $saved = false;

        // The moment after the list of products is read and before the first product is filled.
        DB::listen(function (QueryExecuted $query) use (&$saved, $id): void {
            if (! $saved && preg_match('/^select .id. from .products./i', $query->sql) === 1) {
                $saved = true;
                app(ProductLocalizedValueWriter::class)->set(
                    Product::withoutWorkspaceScope()->findOrFail($id), 'name', 'ru', 'Коляска RU', LocalizedValueOrigin::Manual,
                );
            }
        });

        app(ProductTranslationsBackfill::class)->run();

        $this->assertTrue($saved);
        $this->assertSame(['ru' => 'Коляска RU'], $this->decoded($id, 'name'));
        $this->assertSame(['ru'], DB::table('product_localized_value_provenance')->where('product_id', $id)->pluck('locale')->all());
    }

    #[Test]
    public function a_second_run_changes_nothing(): void
    {
        $default = Workspace::query()->where('is_default', true)->sole();
        $this->rawProduct($default, ['name' => 'Коляска', 'description' => '<p>Опис</p>']);
        $this->rawProduct($default, ['name' => 'Інша']);
        $backfill = app(ProductTranslationsBackfill::class);

        $backfill->run();
        $snapshot = [DB::table('products')->orderBy('id')->get()->toArray(), DB::table('product_localized_value_provenance')->orderBy('id')->get()->toArray()];

        $second = $backfill->run();

        $this->assertSame(0, $second['values_copied']);
        $this->assertSame(0, $second['provenance_created']);
        $this->assertSame(0, $second['products_updated']);
        $this->assertEquals($snapshot, [DB::table('products')->orderBy('id')->get()->toArray(), DB::table('product_localized_value_provenance')->orderBy('id')->get()->toArray()]);
    }

    #[Test]
    public function a_rerun_never_overwrites_existing_translations_or_copies_a_fallback_projection(): void
    {
        $default = Workspace::query()->where('is_default', true)->sole();
        $product = $this->localizedProduct($default, ['description' => null]);
        // uk is empty, ru exists: the projection holds the ru text. A re-run must not turn it into uk.
        app(ProductLocalizedValueWriter::class)->set($product, 'description', 'ru', '<p>Описание</p>', LocalizedValueOrigin::Manual);
        $this->assertSame('<p>Описание</p>', $this->storedProjection($product, 'description'));

        app(ProductTranslationsBackfill::class)->run();

        $this->assertSame(['ru' => '<p>Описание</p>'], $this->storedTranslations($product, 'description'));
        $this->assertNull($this->provenanceRow($product, 'description', 'uk'));
        $this->assertSame(LocalizedValueOrigin::Manual, $this->provenanceRow($product, 'description', 'ru')->origin);
    }

    #[Test]
    public function a_rerun_repairs_rows_that_were_written_around_the_model_layer(): void
    {
        $default = Workspace::query()->where('is_default', true)->sole();
        // Inserted with the query builder: no model events, so no translation object and no provenance.
        $id = $this->rawProduct($default, ['name' => 'Через DB::table']);
        $this->assertSame(['__null__' => true], $this->decoded($id, 'name'));

        app(ProductTranslationsBackfill::class)->run();

        $this->assertSame(['uk' => 'Через DB::table'], $this->decoded($id, 'name'));
        $this->assertSame([], $this->decoded($id, 'description'));
        $this->assertSame('legacy_backfill', DB::table('product_localized_value_provenance')->where('product_id', $id)->value('origin'));
    }

    #[Test]
    public function a_workspace_with_an_unsupported_primary_is_skipped_but_columns_still_become_objects(): void
    {
        $default = Workspace::query()->where('is_default', true)->sole();
        $odd = Workspace::query()->create(['name' => 'Odd']);
        DB::table('workspaces')->where('id', $odd->id)->update(['content_primary_locale' => 'pl']);
        $product = $this->rawProduct($odd, ['name' => 'Dziwny']);
        $this->rawProduct($default, ['name' => 'Нормальний']);

        $stats = app(ProductTranslationsBackfill::class)->run();

        $this->assertSame(1, $stats['skipped_without_primary_locale']);
        $this->assertSame([], $this->decoded($product, 'name'));
        $this->assertSame(0, DB::table('product_localized_value_provenance')->where('product_id', $product)->count());
    }

    #[Test]
    public function it_walks_the_table_in_chunks_and_can_be_limited_to_one_workspace(): void
    {
        $default = Workspace::query()->where('is_default', true)->sole();
        $other = Workspace::query()->create(['name' => 'Other', 'content_locales' => ['uk']]);
        $ids = [];
        foreach (range(1, 7) as $number) {
            $ids[] = $this->rawProduct($default, ['name' => "Товар {$number}"]);
        }
        $foreign = $this->rawProduct($other, ['name' => 'Чужий']);
        $this->resetTranslations();

        $stats = (new ProductTranslationsBackfill(chunkSize: 2))->run($default->id);

        $this->assertSame(7, $stats['products_scanned']);
        foreach ($ids as $number => $id) {
            $this->assertSame(['uk' => 'Товар '.($number + 1)], $this->decoded($id, 'name'));
        }
        $this->assertSame(['__null__' => true], $this->decoded($foreign, 'name'), 'Another workspace must not be touched.');
    }

    #[Test]
    public function the_artisan_command_runs_the_same_backfill(): void
    {
        $default = Workspace::query()->where('is_default', true)->sole();
        $id = $this->rawProduct($default, ['name' => 'Через команду']);

        $this->assertSame(0, Artisan::call('content:backfill-product-translations'));

        $this->assertSame(['uk' => 'Через команду'], $this->decoded($id, 'name'));
    }
}
