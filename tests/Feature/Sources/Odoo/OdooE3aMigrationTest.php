<?php

namespace Tests\Feature\Sources\Odoo;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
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

        Artisan::call('migrate:rollback', [
            '--step' => 1,
            '--force' => true,
        ]);

        $this->assertFalse(Schema::hasTable('source_write_operations'));

        Artisan::call('migrate', ['--force' => true]);

        $this->assertTrue(Schema::hasTable('source_write_operations'));
    }
}
