<?php

namespace Tests\Feature\Sources\Odoo;

use App\Enums\SourceSyncCursorState;
use App\Models\DataSource;
use App\Models\SourceSyncCursor;
use App\Services\Sources\Odoo\OdooImportLagCheck;
use App\Services\Sources\Odoo\OdooProductReader;
use App\Services\Sources\Odoo\OdooSourceHealth;
use Carbon\CarbonInterface;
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

    #[Test]
    public function a_successful_read_that_left_new_products_behind_is_an_error_after_the_second_finding(): void
    {
        $this->bindFakeOdooTransport();
        $source = $this->readSource(now());
        $left = [['id' => 7, 'write_date' => '2026-12-20 10:00:00']];

        $this->odooTransport->pushJson(200, $left);
        app(OdooImportLagCheck::class)->run($source);
        $this->assertFalse(app(OdooSourceHealth::class)->needsAttention($source));
        $this->assertStringContainsString('"allowed_company_ids":[3]', $this->odooTransport->allRequestBodies()[0]);

        $this->odooTransport->pushJson(200, $left);
        app(OdooImportLagCheck::class)->run($source);
        $health = app(OdooSourceHealth::class);
        $this->assertSame('error', $health->chipStatus($source, $health->for($source)));
        $this->assertTrue($health->for($source)->scopes[OdooImportLagCheck::SCOPE]['import_behind']);
        $this->assertTrue($health->needsAttention($source));

        $this->odooTransport->pushJson(200, []);
        app(OdooImportLagCheck::class)->run($source);
        $this->assertSame('ok', $health->chipStatus($source, $health->for($source)));
    }

    #[Test]
    public function a_source_nobody_reads_any_more_is_not_shown_as_working(): void
    {
        $source = $this->readSource(now()->subHours(5));
        $health = app(OdooSourceHealth::class);

        $this->assertSame('error', $health->chipStatus($source, $health->for($source)));
        $this->assertSame(5, $health->silentHours($source));
    }

    private function readSource(CarbonInterface $lastSuccess): DataSource
    {
        $source = $this->odooSource(['reading_verified' => true, 'account_settings' => ['company_ids' => [3]]]);
        SourceSyncCursor::withoutWorkspaceScope()->create([
            'workspace_id' => $source->workspace_id,
            'data_source_id' => $source->id,
            'scope' => OdooProductReader::SCOPE_TEMPLATE,
            'state' => SourceSyncCursorState::Idle,
            'cursor' => ['write_date' => '2026-12-18 10:00:00', 'id' => 5, 'resume' => false],
            'last_success_at' => $lastSuccess,
        ]);

        return $source;
    }
}
