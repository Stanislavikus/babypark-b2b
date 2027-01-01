<?php

namespace Tests\Integration\MySql;

use App\Models\ConnectorDefinition;
use Database\Seeders\WorkspaceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class OdooIntakeStateMySqlTest extends TestCase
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
    public function e1a_migration_rolls_back_and_reapplies_on_mysql(): void
    {
        $this->assertTrue(Schema::hasColumn('source_records', 'intake_state'));

        Artisan::call('migrate:rollback', [
            '--path' => 'database/migrations/2026_12_19_100000_e1a_odoo_intake_state.php',
        ]);

        $this->assertFalse(Schema::hasColumn('source_records', 'intake_state'));

        Artisan::call('migrate', [
            '--path' => 'database/migrations/2026_12_19_100000_e1a_odoo_intake_state.php',
        ]);

        $this->assertTrue(Schema::hasColumn('source_records', 'intake_state'));
        $this->assertNotNull(ConnectorDefinition::query()->where('code', 'odoo')->first());
    }
}
