<?php

namespace Tests\Feature\Localization;

use App\Enums\LocalizedValueOrigin;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\Localization\ProductLocalizedValueWriter;
use App\Support\Sync\Preview\ProductExecutionAggregateBuilder;
use Database\Seeders\ConnectorFoundationSeeder;
use Database\Seeders\WorkspaceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\InteractsWithFieldMappingFixtures;
use Tests\Concerns\InteractsWithWorkspaceRbac;
use Tests\TestCase;

/**
 * Reference test (task B5): what the shop-facing Preview/export plan reads must be byte-identical
 * before and after the L-1 migration + backfill, and must not move when other locales are written.
 * The plan input is ProductExecutionAggregateBuilder, which reads `products.name` /
 * `products.description` / weights through the FieldBinding storage_path.
 */
final class PreviewAggregateUnchangedByLocalizationTest extends TestCase
{
    use InteractsWithFieldMappingFixtures;
    use InteractsWithWorkspaceRbac;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(WorkspaceSeeder::class);
        $this->seed(ConnectorFoundationSeeder::class);
        $this->seedFieldDefinitions();
    }

    /** @return list<string> */
    private function seedPreLocalizationProducts(): array
    {
        $workspace = $this->defaultWorkspace();
        $typeId = DB::table('product_types')->where('workspace_id', $workspace->id)->where('is_default', true)->value('id');
        $ids = [];

        $rows = [
            ['name' => 'Коляска прогулянкова Cybex', 'description' => '<h2>Опис</h2><p>Легка <strong>коляска</strong></p>', 'meta_title' => 'Купити коляску', 'meta_description' => 'Легка коляска для прогулянок', 'net_weight' => 6.5, 'gross_weight' => 7.25],
            ['name' => 'Name only', 'description' => null, 'meta_title' => null, 'meta_description' => null, 'net_weight' => null, 'gross_weight' => null],
            ['name' => 'Пустий опис', 'description' => '', 'meta_title' => '', 'meta_description' => '', 'net_weight' => 1.0, 'gross_weight' => 1.5],
            ['name' => str_repeat('я', 255), 'description' => str_repeat('<p>текст</p>', 200), 'meta_title' => str_repeat('я', 70), 'meta_description' => str_repeat('я', 255), 'net_weight' => 0.001, 'gross_weight' => 99999.999],
        ];

        foreach ($rows as $index => $row) {
            $ids[] = (string) DB::table('products')->insertGetId(array_merge($row, [
                'workspace_id' => $workspace->id,
                'product_type_id' => $typeId,
                'onec_guid' => (string) Str::uuid(),
                'sku' => 'B5-'.$index,
                'is_active' => true,
                'created_at' => '2026-12-01 10:00:00',
                'updated_at' => '2026-12-01 10:00:00',
            ]));
        }

        ProductVariant::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'product_id' => (int) $ids[0],
            'onec_guid' => (string) Str::uuid(),
            'sku' => 'B5-VAR',
            'is_active' => true,
        ]);

        return $ids;
    }

    private function planInput(array $productIds): string
    {
        $workspace = $this->defaultWorkspace();

        $aggregates = app(ProductExecutionAggregateBuilder::class)->buildForProductIds(
            (string) $workspace->id,
            $productIds,
            ['field_mappings' => [
                ['field_binding_id' => $this->productBinding('name')->id, 'external_field_key' => 'name'],
                ['field_binding_id' => $this->productBinding('description')->id, 'external_field_key' => 'description'],
                ['field_binding_id' => $this->productVariantBinding('sku')->id, 'external_field_key' => 'sku'],
            ]],
        );

        $this->assertCount(count($productIds), $aggregates);

        return serialize($aggregates);
    }

    #[Test]
    public function the_aggregate_is_byte_identical_before_and_after_the_migration_and_backfill(): void
    {
        $migration = require database_path('migrations/2026_12_21_100200_add_translations_columns_to_products_table.php');
        $migration->down();

        $ids = $this->seedPreLocalizationProducts();
        $before = $this->planInput($ids);

        $migration->up();
        $after = $this->planInput($ids);

        $this->assertSame($before, $after);
        $this->assertGreaterThan(0, DB::table('product_localized_value_provenance')->count(), 'The backfill must really have run.');
    }

    #[Test]
    public function writing_other_locales_and_legacy_saves_do_not_change_the_aggregate(): void
    {
        $migration = require database_path('migrations/2026_12_21_100200_add_translations_columns_to_products_table.php');
        $migration->down();
        $ids = $this->seedPreLocalizationProducts();
        $before = $this->planInput($ids);
        $migration->up();

        $writer = app(ProductLocalizedValueWriter::class);
        foreach ($ids as $id) {
            $product = Product::withoutWorkspaceScope()->findOrFail($id);
            foreach (['name', 'description', 'meta_title', 'meta_description'] as $field) {
                if (trim((string) $product->getAttribute($field)) === '') {
                    continue;
                }

                $writer->set($product, $field, 'ru', 'RU '.$field, LocalizedValueOrigin::Manual);
                $writer->set($product, $field, 'en', 'EN '.$field, LocalizedValueOrigin::Manual);
                $writer->set($product, $field, 'de', 'DE '.$field, LocalizedValueOrigin::Manual);
            }

            // A legacy save that does not touch the four text columns.
            $product->unit = 'шт';
            $product->save();
        }

        $this->assertSame($before, $this->planInput($ids));

        // Removing a secondary locale again must not move it either.
        foreach ($ids as $id) {
            $product = Product::withoutWorkspaceScope()->findOrFail($id);
            $writer->clear($product, 'name', 'ru');
        }

        $this->assertSame($before, $this->planInput($ids));
    }

    #[Test]
    public function the_plan_input_reads_the_scalar_projection_not_the_translation_object(): void
    {
        $ids = $this->seedPreLocalizationProducts();
        $product = Product::withoutWorkspaceScope()->findOrFail($ids[0]);

        // Even if the object holds something else for the primary locale, export reads the column.
        DB::table('products')->where('id', $product->id)->update(['name_translations' => json_encode(['uk' => 'Інша назва в об’єкті'], JSON_UNESCAPED_UNICODE)]);

        $this->assertStringContainsString('Коляска прогулянкова Cybex', $this->planInput($ids));
        $this->assertStringNotContainsString('Інша назва в об’єкті', $this->planInput($ids));
    }
}
