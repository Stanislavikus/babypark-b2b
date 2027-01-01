<?php

namespace Tests\Feature\Sync;

use App\Enums\SyncDataDomain;
use App\Enums\SyncSemanticOperation;
use App\Enums\UserRole;
use App\Filament\Pages\Sync\ManageAdobeProductsChannel;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Workspace\WorkspacePermissions;
use Database\Seeders\ConnectorFoundationSeeder;
use Database\Seeders\WorkspaceRbacPermissionSeeder;
use Database\Seeders\WorkspaceSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\ConfiguresSyncSupportProfiles;
use Tests\Concerns\CreatesConnectorAccountFixtures;
use Tests\Concerns\InteractsWithWorkspaceRbac;
use Tests\TestCase;

class ManageAdobeProductsChannelRedirectTest extends TestCase
{
    use ConfiguresSyncSupportProfiles;
    use CreatesConnectorAccountFixtures;
    use InteractsWithWorkspaceRbac;
    use RefreshDatabase;

    private Workspace $workspace;

    private User $actor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(WorkspaceSeeder::class);
        $this->seed(ConnectorFoundationSeeder::class);
        $this->seed(WorkspaceRbacPermissionSeeder::class);
        $this->configureAdobeProductsExportSyncSupportProfile([
            [SyncDataDomain::Products, SyncSemanticOperation::Export],
        ]);

        $this->workspace = $this->defaultWorkspace();
        $this->actor = $this->createStaffUser(UserRole::Admin);
        $this->grantExactWorkspacePermissions($this->workspace, $this->actor, [
            WorkspacePermissions::VIEW_CONNECTOR_ACCOUNTS,
            WorkspacePermissions::MANAGE_SYNC_CONFIGURATIONS,
            WorkspacePermissions::RUN_SYNC_PREVIEW,
        ]);

        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    #[Test]
    public function guest_products_short_path_redirects_toward_channel_tab_and_requires_login(): void
    {
        $account = $this->createConnectorAccount($this->workspace);

        $response = $this->get('/admin/sync-data-setup/'.$account->id.'/products');

        $channelUrl = ManageAdobeProductsChannel::getUrl(['account' => $account->id]);

        $response->assertRedirect($channelUrl);

        $this->get($channelUrl)
            ->assertRedirect(route('filament.admin.auth.login'));
    }

    #[Test]
    public function authenticated_user_products_short_path_redirects_to_channel_tab(): void
    {
        $account = $this->createConnectorAccount($this->workspace);

        $response = $this->actingAs($this->actor)
            ->get('/admin/sync-data-setup/'.$account->id.'/products');

        $response->assertRedirect(ManageAdobeProductsChannel::getUrl(['account' => $account->id]));

        $this->actingAs($this->actor)
            ->get(ManageAdobeProductsChannel::getUrl(['account' => $account->id]))
            ->assertOk();
    }

    #[Test]
    public function sibling_products_routes_remain_reachable(): void
    {
        $account = $this->createConnectorAccount($this->workspace);

        $this->actingAs($this->actor)
            ->get('/admin/sync-data-setup/'.$account->id.'/products/channel')
            ->assertOk();
    }
}
