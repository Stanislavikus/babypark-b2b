<?php

namespace Tests\Feature\Sources\Odoo;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class OdooE3aMigrationTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function source_write_operations_migration_up_and_down(): void
    {
        $this->assertTrue(Schema::hasTable('source_write_operations'));

        $laterMigrations = DB::table('migrations')
            ->where('migration', '>', '2026_12_21_190000_create_source_write_operations_table')
            ->count();

        Artisan::call('migrate:rollback', [
            '--step' => $laterMigrations + 1,
            '--force' => true,
        ]);

        $this->assertFalse(Schema::hasTable('source_write_operations'));

        Artisan::call('migrate', ['--force' => true]);

        $this->assertTrue(Schema::hasTable('source_write_operations'));
    }
}
