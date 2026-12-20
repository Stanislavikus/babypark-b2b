<?php

namespace Tests\Feature\Sources\Odoo;

use App\Services\Sources\Odoo\OdooSourceHealth;
use Database\Seeders\WorkspaceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\InteractsWithOdooTestFixtures;
use Tests\TestCase;

final class OdooE1bHealthTest extends TestCase
{
    use InteractsWithOdooTestFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(WorkspaceSeeder::class);
    }

    #[Test]
    public function chip_is_never_started_before_successful_connection_verification(): void
    {
        $source = $this->odooSource(['reading_verified' => false]);
        $settings = is_array($source->settings) ? $source->settings : [];
        $settings['reading_verified'] = false;
        $source->settings = $settings;
        $source->save();

        $health = app(OdooSourceHealth::class);
        $report = $health->for($source);

        $this->assertSame('never_started', $health->chipStatus($source->fresh(), $report));
    }

    #[Test]
    public function key_warnings_surface_at_fourteen_days_threshold(): void
    {
        $source = $this->odooSource();
        $account = $this->connectorAccountFor($source);
        $settings = is_array($account->settings) ? $account->settings : [];
        $settings['key_expires_at'] = now()->addDays(10)->toDateString();
        $account->settings = $settings;
        $account->save();

        $report = app(OdooSourceHealth::class)->for($source->fresh());

        $this->assertContains('14', $report->keyWarnings);
    }
}
