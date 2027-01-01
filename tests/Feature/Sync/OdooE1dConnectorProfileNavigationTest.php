<?php

namespace Tests\Feature\Sync;

use App\Enums\ConnectorAccountConnectionStatus;
use App\Enums\ConnectorDefinitionStatus;
use App\Enums\ConnectorDirection;
use App\Enums\ConnectorProfileAvailability;
use App\Enums\SyncDataDomain;
use App\Enums\SyncSemanticOperation;
use App\Enums\UserRole;
use App\Filament\Pages\Sources\ManageOdooDataSource;
use App\Filament\Pages\Sources\OdooNewProductsQueue;
use App\Models\ConnectorAccount;
use App\Models\ConnectorDefinition;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Connectors\ConnectorAccountSettingsService;
use App\Services\Connectors\CreateConnectorAccountInput;
use App\Services\Sync\AdobeProductExportSetupAuthorizationService;
use App\Services\Sync\ConnectorAccountLayerBSetupProjectionQuery;
use App\Services\Sync\SyncDataSetupLandingService;
use App\Support\Connectors\AdobePaaS\AdobePaaSSettingsInput;
use App\Support\Connectors\ConnectorAccountUiState;
use App\Support\Connectors\CredentialMutation;
use App\Support\Connectors\Exceptions\ConnectorProfileNotFoundException;
use App\Support\Connectors\Transport\ConnectorTransportDeadline;
use App\Support\Connectors\Transport\Dns\DnsResolutionResult;
use App\Support\Connectors\Transport\Dns\DnsResolver;
use App\Support\Filament\AdminChannelsNavigation;
use App\Support\Workspace\WorkspacePermissions;
use Database\Seeders\ConnectorFoundationSeeder;
use Database\Seeders\WorkspacePermissionSeeder;
use Database\Seeders\WorkspaceRbacPermissionSeeder;
use Database\Seeders\WorkspaceSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\ConfiguresSyncSupportProfiles;
use Tests\Concerns\CreatesConnectorAccountFixtures;
use Tests\Concerns\InteractsWithWorkspaceRbac;
use Tests\Support\InteractsWithOdooTestFixtures;
use Tests\TestCase;

final class OdooE1dConnectorProfileNavigationTest extends TestCase
{
    use ConfiguresSyncSupportProfiles;
    use CreatesConnectorAccountFixtures;
    use InteractsWithOdooTestFixtures;
    use InteractsWithWorkspaceRbac;
    use RefreshDatabase;

    private Workspace $workspace;

    private User $actor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(WorkspaceSeeder::class);
        $this->seed(ConnectorFoundationSeeder::class);
        $this->seed(WorkspacePermissionSeeder::class);
        $this->seed(WorkspaceRbacPermissionSeeder::class);
        $this->configureAdobePaaSSyncSupportProfile([
            [SyncDataDomain::Products, SyncSemanticOperation::Export],
        ]);

        if (PHP_OS_FAMILY !== 'Linux') {
            app()->instance(DnsResolver::class, new class implements DnsResolver
            {
                public function resolve(string $absoluteHostname, ConnectorTransportDeadline $deadline): DnsResolutionResult
                {
                    return new DnsResolutionResult(
                        success: true,
                        requestedHostname: $absoluteHostname,
                        cnameChain: [],
                        terminalOwner: $absoluteHostname,
                        addresses: ['127.0.0.1'],
                        errorReason: null,
                        timedOut: false,
                        protocolFailed: false,
                        cleanupFailed: false,
                    );
                }
            });
        }

        $this->workspace = $this->defaultWorkspace();
        $this->actor = $this->createStaffUser(UserRole::Admin);
        $this->grantExactWorkspacePermissions($this->workspace, $this->actor, [
            WorkspacePermissions::MANAGE_CONNECTOR_ACCOUNTS,
            WorkspacePermissions::MANAGE_SYNC_CONFIGURATIONS,
            WorkspacePermissions::RUN_SYNC_PREVIEW,
            WorkspacePermissions::RUN_SYNC_LIVE,
            WorkspacePermissions::VIEW_CONNECTOR_ACCOUNTS,
        ]);

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($this->actor);
    }

    #[Test]
    public function list_landing_targets_skips_odoo_api_key_account_and_returns_adobe_only(): void
    {
        $adobe = $this->createConnectorAccount($this->workspace, [
            'connection_status' => ConnectorAccountConnectionStatus::Connected,
        ]);
        $this->createOdooApiKeyAccount();

        $targets = app(SyncDataSetupLandingService::class)->listLandingTargets($this->actor, $this->workspace);

        $accountIds = array_map(fn ($target) => $target->accountId, $targets);

        $this->assertContains($adobe->id, $accountIds);
        $this->assertSame(1, count($targets));
    }

    #[Test]
    public function list_eligibility_for_workspace_excludes_api_key_auth_profile(): void
    {
        $adobe = $this->createConnectorAccount($this->workspace, [
            'connection_status' => ConnectorAccountConnectionStatus::Connected,
        ]);
        $odoo = $this->createOdooApiKeyAccount();

        $projections = app(ConnectorAccountLayerBSetupProjectionQuery::class)
            ->listEligibilityForWorkspace($this->workspace->id);

        $ids = array_map(fn ($projection) => $projection->id, $projections);

        $this->assertContains($adobe->id, $ids);
        $this->assertNotContains($odoo->id, $ids);
    }

    #[Test]
    public function list_eligible_setup_targets_excludes_odoo_api_key_account(): void
    {
        $adobe = $this->createConnectorAccount($this->workspace, [
            'connection_status' => ConnectorAccountConnectionStatus::Connected,
        ]);
        $this->createOdooApiKeyAccount();

        $targets = app(AdobeProductExportSetupAuthorizationService::class)
            ->listEligibleSetupTargets($this->actor, $this->workspace);

        $accountIds = array_map(fn ($target) => $target->accountId, $targets);

        $this->assertContains($adobe->id, $accountIds);
        $this->assertCount(1, $targets);
    }

    #[Test]
    public function admin_home_and_odoo_pages_respond_ok_when_odoo_connector_account_exists(): void
    {
        $this->odooSource();

        $this->actingAs($this->actor)
            ->get('/admin')
            ->assertOk();

        $this->actingAs($this->actor)
            ->get(ManageOdooDataSource::getUrl())
            ->assertOk();

        $this->actingAs($this->actor)
            ->get(OdooNewProductsQueue::getUrl())
            ->assertOk();
    }

    #[Test]
    public function admin_channels_navigation_builds_without_exception_when_odoo_account_exists(): void
    {
        $adobe = $this->createConnectorAccount($this->workspace, [
            'connection_status' => ConnectorAccountConnectionStatus::Connected,
        ]);
        $this->createOdooApiKeyAccount();

        $items = AdminChannelsNavigation::items();

        $this->assertNotEmpty($items);
        $urls = collect($items)->map(fn ($item) => $item->getUrl())->all();
        $this->assertTrue(
            collect($urls)->contains(fn (string $url): bool => str_contains($url, (string) $adobe->id)),
        );
    }

    #[Test]
    public function connector_account_ui_state_treats_unregistered_api_key_profile_as_not_found(): void
    {
        $odoo = $this->createOdooApiKeyAccount();

        $state = app(ConnectorAccountUiState::class)->profileAvailabilityState($odoo->fresh());

        $this->assertSame(
            ConnectorProfileAvailability::ProfileNotFound,
            $state,
        );
    }

    #[Test]
    public function connector_account_settings_service_still_rejects_unregistered_auth_profile(): void
    {
        $this->expectException(ConnectorProfileNotFoundException::class);

        app(ConnectorAccountSettingsService::class)->create(
            $this->actor,
            $this->workspace,
            new CreateConnectorAccountInput(
                connectorDefinitionId: $this->adobeConnectorDefinition()->id,
                name: 'Unknown Profile',
                authProfile: 'api_key',
                settings: new AdobePaaSSettingsInput(
                    'https://shop.example.com',
                    'default',
                    null,
                ),
                credentialMutation: CredentialMutation::keep(),
            ),
        );
    }

    private function createOdooApiKeyAccount(): ConnectorAccount
    {
        $definition = ConnectorDefinition::query()->firstOrCreate(
            ['code' => 'odoo'],
            [
                'name' => 'Odoo',
                'direction' => ConnectorDirection::Both,
                'status' => ConnectorDefinitionStatus::Draft,
            ],
        );

        return ConnectorAccount::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'connector_definition_id' => $definition->id,
            'name' => 'Odoo isolation '.uniqid(),
            'auth_profile' => 'api_key',
            'base_url' => 'https://odoo.example.com',
            'is_enabled' => true,
            'credentials' => ['api_key' => 'fixture-key'],
        ]);
    }
}
