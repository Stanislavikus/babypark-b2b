<?php

namespace Tests\Unit\Sources\Odoo;

use App\Models\DataSource;
use App\Models\Workspace;
use App\Services\Sources\Odoo\OdooSourceSettings;
use Database\Seeders\WorkspaceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class OdooSourceSettingsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(WorkspaceSeeder::class);
    }

    #[Test]
    public function defaults_include_overlap_3600_and_list_price_hash_exclude(): void
    {
        $workspace = Workspace::query()->where('is_default', true)->firstOrFail();

        $source = DataSource::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'code' => 'odoo-test-settings',
            'type' => 'odoo',
            'name' => 'Odoo',
            'settings' => ['connector_account_id' => (string) Str::uuid()],
            'sort_order' => 0,
            'is_active' => true,
        ]);

        $settings = OdooSourceSettings::from($source);

        $this->assertSame(3600, $settings->overlapSeconds);
        $this->assertContains('list_price', $settings->hashExclude);
        $this->assertSame(200, $settings->pageSize);
    }
}
