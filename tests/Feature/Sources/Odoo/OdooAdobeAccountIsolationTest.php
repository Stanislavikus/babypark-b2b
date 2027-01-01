<?php

namespace Tests\Feature\Sources\Odoo;

use App\Console\Commands\AdobeMagentoStructureRefreshCoordinator;
use App\Enums\ConnectorAccountConnectionStatus;
use App\Enums\ConnectorDefinitionStatus;
use App\Enums\ConnectorDirection;
use App\Models\ConnectorAccount;
use App\Models\ConnectorDefinition;
use App\Models\Workspace;
use Database\Seeders\WorkspaceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class OdooAdobeAccountIsolationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(WorkspaceSeeder::class);
        Queue::fake();
    }

    #[Test]
    public function adobe_structure_refresh_ignores_odoo_accounts(): void
    {
        $odooDefinition = ConnectorDefinition::query()->firstOrCreate(
            ['code' => 'odoo'],
            [
                'name' => 'Odoo',
                'direction' => ConnectorDirection::Both,
                'status' => ConnectorDefinitionStatus::Draft,
            ],
        );

        ConnectorAccount::withoutWorkspaceScope()->create([
            'workspace_id' => Workspace::query()->where('is_default', true)->value('id'),
            'connector_definition_id' => $odooDefinition->id,
            'name' => 'Odoo test',
            'auth_profile' => 'api_key',
            'base_url' => 'https://odoo.example.com',
            'is_enabled' => true,
            'connection_status' => ConnectorAccountConnectionStatus::Connected,
            'credentials' => ['api_key' => 'secret-odoo-key-should-not-appear'],
        ]);

        $exit = Artisan::call('connectors:dispatch-adobe-magento-structure-refresh');

        $this->assertSame(AdobeMagentoStructureRefreshCoordinator::SUCCESS, $exit);
        Queue::assertNothingPushed();
    }
}
