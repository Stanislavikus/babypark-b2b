<?php

namespace Tests\Integration\MySql;

use App\Services\ProductStructure\ProductStructureIdentity;
use Database\Seeders\WorkspaceSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class DataSourcesFoundationMySqlTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::connection()->getDriverName() !== 'mysql') {
            $this->markTestSkipped('MySQL-only integration test.');
        }

        $this->seed(WorkspaceSeeder::class);
    }

    #[Test]
    public function foundation_migration_rolls_back_and_reapplies_on_mysql(): void
    {
        $this->assertTrue(Schema::hasTable('data_sources'));
        $this->assertTrue(Schema::hasTable('source_categories'));
        $this->assertTrue(Schema::hasTable('product_source_categories'));
        $this->assertTrue(Schema::hasTable('source_records'));
        $this->assertTrue(Schema::hasTable('source_sync_cursors'));
        $this->assertTrue(Schema::hasColumn('products', 'data_source_id'));

        // source_brand_mappings references data_sources: roll back first.
        Artisan::call('migrate:rollback', [
            '--path' => 'database/migrations/2026_12_22_170000_create_source_brand_mappings_table.php',
        ]);

        // source_write_operations (E-3a) references source_records and data_sources: roll back first.
        Artisan::call('migrate:rollback', [
            '--path' => 'database/migrations/2026_12_21_190000_create_source_write_operations_table.php',
        ]);

        Artisan::call('migrate:rollback', [
            '--path' => 'database/migrations/2026_12_18_220000_create_source_records_foundation.php',
        ]);

        $this->assertFalse(Schema::hasTable('source_sync_cursors'));
        $this->assertFalse(Schema::hasTable('source_records'));

        Artisan::call('migrate:rollback', [
            '--path' => 'database/migrations/2026_12_16_200000_create_data_sources_foundation.php',
        ]);

        $this->assertFalse(Schema::hasTable('product_source_categories'));
        $this->assertFalse(Schema::hasTable('source_categories'));
        $this->assertFalse(Schema::hasTable('data_sources'));
        $this->assertFalse(Schema::hasColumn('products', 'data_source_id'));

        Artisan::call('migrate', [
            '--path' => 'database/migrations/2026_12_16_200000_create_data_sources_foundation.php',
        ]);

        Artisan::call('migrate', [
            '--path' => 'database/migrations/2026_12_18_220000_create_source_records_foundation.php',
        ]);

        Artisan::call('migrate', [
            '--path' => 'database/migrations/2026_12_21_190000_create_source_write_operations_table.php',
        ]);

        Artisan::call('migrate', [
            '--path' => 'database/migrations/2026_12_22_170000_create_source_brand_mappings_table.php',
        ]);

        $this->assertTrue(Schema::hasTable('data_sources'));
        $this->assertTrue(Schema::hasColumn('products', 'data_source_id'));
        $this->assertTrue(Schema::hasTable('source_records'));
        $this->assertTrue(Schema::hasTable('source_sync_cursors'));
        $this->assertTrue(Schema::hasTable('source_write_operations'));
        $this->assertTrue(Schema::hasTable('source_brand_mappings'));
    }

    #[Test]
    public function mysql_enforces_data_source_code_uniqueness_within_workspace(): void
    {
        $workspaceId = (string) DB::table('workspaces')->where('is_default', true)->value('id');

        DB::table('data_sources')->insert([
            'id' => (string) Str::uuid(),
            'workspace_id' => $workspaceId,
            'code' => 'dup-code',
            'type' => 'odoo',
            'name' => 'First',
            'sort_order' => 0,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->expectException(QueryException::class);

        DB::table('data_sources')->insert([
            'id' => (string) Str::uuid(),
            'workspace_id' => $workspaceId,
            'code' => 'dup-code',
            'type' => 'file',
            'name' => 'Second',
            'sort_order' => 0,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    #[Test]
    public function mysql_enforces_source_category_external_id_uniqueness_per_source(): void
    {
        $workspaceId = (string) DB::table('workspaces')->where('is_default', true)->value('id');
        $sourceId = (string) Str::uuid();

        DB::table('data_sources')->insert([
            'id' => $sourceId,
            'workspace_id' => $workspaceId,
            'code' => 'odoo-uniq',
            'type' => 'odoo',
            'name' => 'Odoo',
            'sort_order' => 0,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('source_categories')->insert([
            'id' => (string) Str::uuid(),
            'workspace_id' => $workspaceId,
            'data_source_id' => $sourceId,
            'external_id' => 'same-ext',
            'name' => 'One',
            'sort_order' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->expectException(QueryException::class);

        DB::table('source_categories')->insert([
            'id' => (string) Str::uuid(),
            'workspace_id' => $workspaceId,
            'data_source_id' => $sourceId,
            'external_id' => 'same-ext',
            'name' => 'Two',
            'sort_order' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    #[Test]
    public function mysql_rejects_cross_workspace_source_category_for_data_source(): void
    {
        $workspaceA = (string) DB::table('workspaces')->where('is_default', true)->value('id');
        $workspaceB = (string) Str::uuid();

        DB::table('workspaces')->insert([
            'id' => $workspaceB,
            'name' => 'Workspace B',
            'is_default' => false,
            'default_vat_rate' => 20,
            'default_price_display_mode' => 'tax_inclusive_primary',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $sourceId = (string) Str::uuid();
        DB::table('data_sources')->insert([
            'id' => $sourceId,
            'workspace_id' => $workspaceA,
            'code' => 'platform-fk',
            'type' => 'platform',
            'name' => 'Платформа',
            'sort_order' => 0,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->expectException(QueryException::class);

        DB::table('source_categories')->insert([
            'id' => (string) Str::uuid(),
            'workspace_id' => $workspaceB,
            'data_source_id' => $sourceId,
            'external_id' => 'cross',
            'name' => 'Cross',
            'sort_order' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    #[Test]
    public function mysql_rejects_product_source_category_across_workspaces(): void
    {
        $workspaceA = (string) DB::table('workspaces')->where('is_default', true)->value('id');
        $workspaceB = (string) Str::uuid();

        DB::table('workspaces')->insert([
            'id' => $workspaceB,
            'name' => 'Workspace B',
            'is_default' => false,
            'default_vat_rate' => 20,
            'default_price_display_mode' => 'tax_inclusive_primary',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $sourceId = (string) Str::uuid();
        DB::table('data_sources')->insert([
            'id' => $sourceId,
            'workspace_id' => $workspaceA,
            'code' => 'odoo-fk',
            'type' => 'odoo',
            'name' => 'Odoo',
            'sort_order' => 0,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $categoryId = (string) Str::uuid();
        DB::table('source_categories')->insert([
            'id' => $categoryId,
            'workspace_id' => $workspaceA,
            'data_source_id' => $sourceId,
            'external_id' => '10',
            'name' => 'Cat',
            'sort_order' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $productTypeId = ProductStructureIdentity::basicProductTypeId($workspaceB);
        DB::table('product_types')->insert([
            'id' => $productTypeId,
            'workspace_id' => $workspaceB,
            'code' => 'basic_product',
            'localized_labels' => json_encode(['en' => 'Basic Product'], JSON_THROW_ON_ERROR),
            'status' => 'active',
            'is_default' => true,
            'structure_revision' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $productId = DB::table('products')->insertGetId([
            'workspace_id' => $workspaceB,
            'product_type_id' => $productTypeId,
            'onec_guid' => (string) Str::uuid(),
            'sku' => 'FK-PSC-001',
            'name' => 'Wrong workspace product',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->expectException(QueryException::class);

        DB::table('product_source_categories')->insert([
            'id' => (string) Str::uuid(),
            'workspace_id' => $workspaceB,
            'product_id' => $productId,
            'source_category_id' => $categoryId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
