<?php

namespace Tests\Integration\MySql;

use App\Enums\DataSourceType;
use App\Models\DataSource;
use App\Services\ProductStructure\ProductStructureIdentity;
use App\Services\Sources\Records\SourceCursorStore;
use Database\Seeders\WorkspaceSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Process\Process;
use Tests\TestCase;

final class SourceRecordsFoundationMySqlTest extends TestCase
{
    private const PARALLEL_CURSOR_ACQUIRE_ITERATIONS = 20;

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
    public function source_records_migration_rolls_back_and_reapplies_on_mysql(): void
    {
        $this->assertTrue(Schema::hasTable('source_records'));
        $this->assertTrue(Schema::hasTable('source_sync_cursors'));

        // source_write_operations (E-3a) references source_records: roll back in reverse order.
        Artisan::call('migrate:rollback', [
            '--path' => 'database/migrations/2026_12_21_190000_create_source_write_operations_table.php',
        ]);

        Artisan::call('migrate:rollback', [
            '--path' => 'database/migrations/2026_12_18_220000_create_source_records_foundation.php',
        ]);

        $this->assertFalse(Schema::hasTable('source_sync_cursors'));
        $this->assertFalse(Schema::hasTable('source_records'));

        Artisan::call('migrate', [
            '--path' => 'database/migrations/2026_12_18_220000_create_source_records_foundation.php',
        ]);

        Artisan::call('migrate', [
            '--path' => 'database/migrations/2026_12_21_190000_create_source_write_operations_table.php',
        ]);

        $this->assertTrue(Schema::hasTable('source_records'));
        $this->assertTrue(Schema::hasTable('source_sync_cursors'));
        $this->assertTrue(Schema::hasTable('source_write_operations'));
    }

    #[Test]
    public function mysql_rejects_cross_workspace_data_source_on_source_record(): void
    {
        $workspaceA = (string) DB::table('workspaces')->where('is_default', true)->value('id');
        $workspaceB = $this->createWorkspaceB();

        $sourceId = (string) Str::uuid();
        DB::table('data_sources')->insert([
            'id' => $sourceId,
            'workspace_id' => $workspaceA,
            'code' => 'odoo-cross-ws',
            'type' => 'odoo',
            'name' => 'Odoo',
            'sort_order' => 0,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->expectException(QueryException::class);

        DB::table('source_records')->insert([
            'id' => (string) Str::uuid(),
            'workspace_id' => $workspaceB,
            'data_source_id' => $sourceId,
            'external_model' => 'product.template',
            'external_id' => '1',
            'source_state' => 'active',
            'missing_streak' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    #[Test]
    public function mysql_rejects_product_from_other_workspace_on_source_record(): void
    {
        $workspaceA = (string) DB::table('workspaces')->where('is_default', true)->value('id');
        $workspaceB = $this->createWorkspaceB();

        $sourceId = (string) Str::uuid();
        DB::table('data_sources')->insert([
            'id' => $sourceId,
            'workspace_id' => $workspaceA,
            'code' => 'odoo-fk-product',
            'type' => DataSourceType::Odoo->value,
            'name' => 'Odoo',
            'sort_order' => 0,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $productId = $this->insertWorkspaceBProduct($workspaceB);

        $this->expectException(QueryException::class);

        DB::table('source_records')->insert([
            'id' => (string) Str::uuid(),
            'workspace_id' => $workspaceA,
            'data_source_id' => $sourceId,
            'external_model' => 'product.template',
            'external_id' => 'tpl',
            'product_id' => $productId,
            'source_state' => 'active',
            'missing_streak' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    #[Test]
    public function mysql_rejects_variant_from_other_workspace_on_source_record(): void
    {
        $workspaceA = (string) DB::table('workspaces')->where('is_default', true)->value('id');
        $workspaceB = $this->createWorkspaceB();

        $sourceId = (string) Str::uuid();
        DB::table('data_sources')->insert([
            'id' => $sourceId,
            'workspace_id' => $workspaceA,
            'code' => 'odoo-fk-variant',
            'type' => DataSourceType::Odoo->value,
            'name' => 'Odoo',
            'sort_order' => 0,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $productId = $this->insertWorkspaceBProduct($workspaceB);
        $variantId = DB::table('product_variants')->insertGetId([
            'workspace_id' => $workspaceB,
            'product_id' => $productId,
            'onec_guid' => (string) Str::uuid(),
            'sku' => 'FK-VAR',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->expectException(QueryException::class);

        DB::table('source_records')->insert([
            'id' => (string) Str::uuid(),
            'workspace_id' => $workspaceA,
            'data_source_id' => $sourceId,
            'external_model' => 'product.product',
            'external_id' => 'var',
            'product_variant_id' => $variantId,
            'source_state' => 'active',
            'missing_streak' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    #[Test]
    public function mysql_restricts_deleting_data_source_with_source_records(): void
    {
        $workspaceId = (string) DB::table('workspaces')->where('is_default', true)->value('id');
        $sourceId = (string) Str::uuid();

        DB::table('data_sources')->insert([
            'id' => $sourceId,
            'workspace_id' => $workspaceId,
            'code' => 'odoo-restrict-delete',
            'type' => 'odoo',
            'name' => 'Odoo',
            'sort_order' => 0,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('source_records')->insert([
            'id' => (string) Str::uuid(),
            'workspace_id' => $workspaceId,
            'data_source_id' => $sourceId,
            'external_model' => 'product.template',
            'external_id' => 'del',
            'source_state' => 'active',
            'missing_streak' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->expectException(QueryException::class);

        DB::table('data_sources')->where('id', $sourceId)->delete();
    }

    #[Test]
    public function parallel_upsert_from_two_processes_creates_single_source_record(): void
    {
        Artisan::call('migrate:fresh');
        $this->seed(WorkspaceSeeder::class);

        $workspaceId = (string) DB::table('workspaces')->where('is_default', true)->value('id');
        $sourceId = (string) Str::uuid();

        DB::table('data_sources')->insert([
            'id' => $sourceId,
            'workspace_id' => $workspaceId,
            'code' => 'odoo-parallel',
            'type' => 'odoo',
            'name' => 'Odoo',
            'sort_order' => 0,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $ipcDir = sys_get_temp_dir().'/sr-upsert-'.uniqid('', true);
        if (! mkdir($ipcDir) && ! is_dir($ipcDir)) {
            $this->fail('Could not create IPC directory.');
        }

        $worker = base_path('tests/Support/SourceRecordUpsertConcurrencyWorker.php');
        $resultA = $ipcDir.'/a.json';
        $resultB = $ipcDir.'/b.json';

        $processA = new Process([PHP_BINARY, $worker, $workspaceId, $sourceId, $resultA], base_path());
        $processB = new Process([PHP_BINARY, $worker, $workspaceId, $sourceId, $resultB], base_path());
        $processA->setTimeout(120);
        $processB->setTimeout(120);

        $processA->start();
        $processB->start();

        $processA->wait();
        $processB->wait();

        $this->assertTrue($processA->isSuccessful(), $processA->getErrorOutput());
        $this->assertTrue($processB->isSuccessful(), $processB->getErrorOutput());

        $payloadA = json_decode((string) file_get_contents($resultA), true, flags: JSON_THROW_ON_ERROR);
        $payloadB = json_decode((string) file_get_contents($resultB), true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame(1, (int) ($payloadA['count'] ?? 0));
        $this->assertSame(1, (int) ($payloadB['count'] ?? 0));
        $this->assertSame($payloadA['record_id'], $payloadB['record_id']);
    }

    #[Test]
    public function parallel_cursor_acquire_from_empty_table_grants_single_token(): void
    {
        Artisan::call('migrate:fresh');
        $this->seed(WorkspaceSeeder::class);

        $workspaceId = (string) DB::table('workspaces')->where('is_default', true)->value('id');
        $sourceId = (string) Str::uuid();

        DB::table('data_sources')->insert([
            'id' => $sourceId,
            'workspace_id' => $workspaceId,
            'code' => 'odoo-cursor-parallel',
            'type' => 'odoo',
            'name' => 'Odoo',
            'sort_order' => 0,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $worker = base_path('tests/Support/SourceCursorAcquireConcurrencyWorker.php');

        for ($i = 0; $i < self::PARALLEL_CURSOR_ACQUIRE_ITERATIONS; $i++) {
            $scope = 'product.template.parallel.'.$i;
            $ipcDir = sys_get_temp_dir().'/sr-cursor-'.$i.'-'.uniqid('', true);
            if (! mkdir($ipcDir) && ! is_dir($ipcDir)) {
                $this->fail('Could not create IPC directory.');
            }

            $resultA = $ipcDir.'/a.json';
            $resultB = $ipcDir.'/b.json';

            $processA = new Process([PHP_BINARY, $worker, $workspaceId, $sourceId, $scope, $resultA], base_path());
            $processB = new Process([PHP_BINARY, $worker, $workspaceId, $sourceId, $scope, $resultB], base_path());
            $processA->setTimeout(120);
            $processB->setTimeout(120);

            $processA->start();
            $processB->start();

            $processA->wait();
            $processB->wait();

            $this->assertTrue($processA->isSuccessful(), $processA->getErrorOutput());
            $this->assertTrue($processB->isSuccessful(), $processB->getErrorOutput());

            $payloadA = json_decode((string) file_get_contents($resultA), true, flags: JSON_THROW_ON_ERROR);
            $payloadB = json_decode((string) file_get_contents($resultB), true, flags: JSON_THROW_ON_ERROR);

            $this->assertSame(1, (int) ($payloadA['count'] ?? 0), "iteration {$i}");
            $this->assertSame(1, (int) ($payloadB['count'] ?? 0), "iteration {$i}");

            $tokenA = $payloadA['token'] ?? null;
            $tokenB = $payloadB['token'] ?? null;
            $this->assertTrue(
                ($tokenA !== null && $tokenB === null) || ($tokenA === null && $tokenB !== null),
                "iteration {$i}: expected exactly one acquire token",
            );
        }
    }

    #[Test]
    public function parallel_cursor_acquire_on_existing_row_grants_single_token(): void
    {
        Artisan::call('migrate:fresh');
        $this->seed(WorkspaceSeeder::class);

        $workspaceId = (string) DB::table('workspaces')->where('is_default', true)->value('id');
        $sourceId = (string) Str::uuid();

        DB::table('data_sources')->insert([
            'id' => $sourceId,
            'workspace_id' => $workspaceId,
            'code' => 'odoo-cursor-existing',
            'type' => 'odoo',
            'name' => 'Odoo',
            'sort_order' => 0,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $worker = base_path('tests/Support/SourceCursorAcquireConcurrencyWorker.php');

        for ($i = 0; $i < self::PARALLEL_CURSOR_ACQUIRE_ITERATIONS; $i++) {
            $scope = 'product.template.existing.'.$i;

            DB::table('source_sync_cursors')->insert([
                'id' => (string) Str::uuid(),
                'workspace_id' => $workspaceId,
                'data_source_id' => $sourceId,
                'scope' => $scope,
                'state' => 'idle',
                'lock_token' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $ipcDir = sys_get_temp_dir().'/sr-cursor-existing-'.$i.'-'.uniqid('', true);
            if (! mkdir($ipcDir) && ! is_dir($ipcDir)) {
                $this->fail('Could not create IPC directory.');
            }

            $resultA = $ipcDir.'/a.json';
            $resultB = $ipcDir.'/b.json';

            $processA = new Process([PHP_BINARY, $worker, $workspaceId, $sourceId, $scope, $resultA], base_path());
            $processB = new Process([PHP_BINARY, $worker, $workspaceId, $sourceId, $scope, $resultB], base_path());
            $processA->setTimeout(120);
            $processB->setTimeout(120);

            $processA->start();
            $processB->start();

            $processA->wait();
            $processB->wait();

            $this->assertTrue($processA->isSuccessful(), $processA->getErrorOutput());
            $this->assertTrue($processB->isSuccessful(), $processB->getErrorOutput());

            $payloadA = json_decode((string) file_get_contents($resultA), true, flags: JSON_THROW_ON_ERROR);
            $payloadB = json_decode((string) file_get_contents($resultB), true, flags: JSON_THROW_ON_ERROR);

            $this->assertSame(1, (int) ($payloadA['count'] ?? 0), "iteration {$i}");
            $this->assertSame(1, (int) ($payloadB['count'] ?? 0), "iteration {$i}");

            $tokenA = $payloadA['token'] ?? null;
            $tokenB = $payloadB['token'] ?? null;
            $this->assertTrue(
                ($tokenA !== null && $tokenB === null) || ($tokenA === null && $tokenB !== null),
                "iteration {$i}: expected exactly one acquire token",
            );
        }
    }

    #[Test]
    public function cursor_advance_and_fail_lock_row_inside_transaction(): void
    {
        $workspaceId = (string) DB::table('workspaces')->where('is_default', true)->value('id');
        $sourceId = (string) Str::uuid();

        DB::table('data_sources')->insert([
            'id' => $sourceId,
            'workspace_id' => $workspaceId,
            'code' => 'odoo-cursor-lock-inspect',
            'type' => DataSourceType::Odoo->value,
            'name' => 'Odoo',
            'sort_order' => 0,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $dataSource = DataSource::withoutWorkspaceScope()->whereKey($sourceId)->firstOrFail();
        $store = app(SourceCursorStore::class);
        $scope = 'product.template.lock-inspect';

        $seenAdvanceLockInTransaction = false;
        $seenFailLockInTransaction = false;
        $watchAdvance = false;
        $watchFail = false;

        DB::listen(function ($query) use (
            &$seenAdvanceLockInTransaction,
            &$seenFailLockInTransaction,
            &$watchAdvance,
            &$watchFail,
        ): void {
            if ($query->connection->transactionLevel() <= 0) {
                return;
            }

            $sql = strtolower($query->sql);

            if (! str_contains($sql, 'for update') || ! str_contains($sql, 'source_sync_cursors')) {
                return;
            }

            if ($watchAdvance) {
                $seenAdvanceLockInTransaction = true;
            }

            if ($watchFail) {
                $seenFailLockInTransaction = true;
            }
        });

        $token = $store->acquire($dataSource, $scope, 120);
        $this->assertNotNull($token);

        $watchAdvance = true;
        $this->assertTrue($store->advance($dataSource, $scope, (string) $token, ['id' => 1, 'write_date' => '2026-12-19']));
        $watchAdvance = false;

        $token = $store->acquire($dataSource, $scope, 120);
        $this->assertNotNull($token);

        $watchFail = true;
        $this->assertTrue($store->fail($dataSource, $scope, (string) $token, 'network', 'timeout'));
        $watchFail = false;

        $this->assertTrue($seenAdvanceLockInTransaction);
        $this->assertTrue($seenFailLockInTransaction);
    }

    private function insertWorkspaceBProduct(string $workspaceB): int
    {
        $productTypeId = ProductStructureIdentity::basicProductTypeId($workspaceB);
        DB::table('product_types')->insert([
            'id' => $productTypeId,
            'workspace_id' => $workspaceB,
            'code' => 'basic_product',
            'localized_labels' => json_encode(['en' => 'Basic'], JSON_THROW_ON_ERROR),
            'status' => 'active',
            'is_default' => true,
            'structure_revision' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return (int) DB::table('products')->insertGetId([
            'workspace_id' => $workspaceB,
            'product_type_id' => $productTypeId,
            'onec_guid' => (string) Str::uuid(),
            'sku' => 'FK-PROD',
            'name' => 'Other WS product',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function createWorkspaceB(): string
    {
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

        return $workspaceB;
    }
}
