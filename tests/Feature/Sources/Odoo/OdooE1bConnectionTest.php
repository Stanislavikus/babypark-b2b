<?php

namespace Tests\Feature\Sources\Odoo;

use App\Filament\Pages\Sources\ManageOdooDataSource;
use App\Models\ConnectorAccount;
use App\Models\User;
use App\Services\Sources\Odoo\OdooBaseUrlValidator;
use App\Services\Sources\Odoo\OdooConnectionSetupService;
use App\Support\Connectors\Transport\ConnectorDestinationKind;
use App\Support\Connectors\Transport\ConnectorDestinationResolver;
use App\Support\Connectors\Transport\ConnectorTransportDeadline;
use App\Support\Connectors\Transport\ValidatedConnectorDestination;
use App\Support\Workspace\WorkspacePermissions;
use Database\Seeders\ConnectorFoundationSeeder;
use Database\Seeders\WorkspacePermissionSeeder;
use Database\Seeders\WorkspaceRbacPermissionSeeder;
use Database\Seeders\WorkspaceSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\UriInterface;
use Tests\Concerns\InteractsWithWorkspaceRbac;
use Tests\Support\InteractsWithOdooTestFixtures;
use Tests\TestCase;

final class OdooE1bConnectionTest extends TestCase
{
    use InteractsWithOdooTestFixtures;
    use InteractsWithWorkspaceRbac;
    use RefreshDatabase;

    private const CANARY = 'SECRET-API-KEY-7F3A';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(WorkspaceSeeder::class);
        $this->seed(ConnectorFoundationSeeder::class);
        $this->seed(WorkspacePermissionSeeder::class);
        $this->seed(WorkspaceRbacPermissionSeeder::class);
        $this->bindFakeOdooTransport();
        $this->bindSsrfResolverStub();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    private function bindSsrfResolverStub(): void
    {
        $this->app->instance(ConnectorDestinationResolver::class, new class implements ConnectorDestinationResolver
        {
            public function resolveAndValidate(UriInterface $uri, ConnectorTransportDeadline $deadline): ValidatedConnectorDestination
            {
                return new ValidatedConnectorDestination(
                    ConnectorDestinationKind::DnsHostname,
                    'https',
                    (string) $uri->getHost(),
                    443,
                    null,
                );
            }
        });
    }

    #[Test]
    public function save_stores_encrypted_key_and_ui_does_not_echo_it(): void
    {
        $this->odooTransport->pushJson(200, ['result' => 12]);

        $workspace = $this->defaultWorkspace();
        $membership = $this->makeWorkspaceMembership($workspace);
        $role = $this->createRoleWithPermissions(
            $workspace->id,
            'Odoo admin',
            [WorkspacePermissions::MANAGE_CONNECTOR_ACCOUNTS],
        );
        $this->assignRoleToMembership($membership, $role);
        $user = $membership->user;

        $result = app(OdooConnectionSetupService::class)->saveAndVerify(
            $user,
            $workspace,
            'Odoo prod',
            'https://odoo.example.com',
            self::CANARY,
            '2027-03-01',
        );

        $account = ConnectorAccount::withoutWorkspaceScope()->find($result['account']->id);
        $this->assertNotNull($account);
        $this->assertSame(self::CANARY, $account->credentials['api_key'] ?? null);
        $this->assertNotSame(self::CANARY, $account->getAttributes()['credentials'] ?? null);
        $this->assertFalse($result['data_source']->is_active);

        Livewire::actingAs($user)
            ->test(ManageOdooDataSource::class)
            ->assertDontSee(self::CANARY);
    }

    #[Test]
    public function operator_without_manage_permission_cannot_access_connection_page(): void
    {
        $workspace = $this->defaultWorkspace();
        $membership = $this->makeWorkspaceMembership($workspace);
        $role = $this->createRoleWithPermissions(
            $workspace->id,
            'Read only connectors',
            [WorkspacePermissions::VIEW_CONNECTOR_ACCOUNTS],
        );
        $this->assignRoleToMembership($membership, $role);

        $this->actingAs($membership->user)
            ->get(ManageOdooDataSource::getUrl())
            ->assertForbidden();
    }

    #[Test]
    public function http_base_url_is_rejected(): void
    {
        $workspace = $this->defaultWorkspace();
        $user = User::factory()->create();

        $this->expectException(\InvalidArgumentException::class);
        app(OdooBaseUrlValidator::class)->assertAcceptable('http://insecure.example.com');
    }

    #[Test]
    public function save_rejects_http_through_setup_service(): void
    {
        $workspace = $this->defaultWorkspace();
        $membership = $this->makeWorkspaceMembership($workspace);
        $role = $this->createRoleWithPermissions(
            $workspace->id,
            'Odoo admin',
            [WorkspacePermissions::MANAGE_CONNECTOR_ACCOUNTS],
        );
        $this->assignRoleToMembership($membership, $role);
        $user = $membership->user;

        $this->expectException(\InvalidArgumentException::class);
        app(OdooConnectionSetupService::class)->saveAndVerify(
            $user,
            $workspace,
            'Odoo',
            'http://insecure.example.com',
            self::CANARY,
            '2027-03-01',
        );
    }
}
