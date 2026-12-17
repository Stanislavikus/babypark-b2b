<?php

namespace Tests\Feature\Sync;

use App\Enums\ConnectorAccountConnectionStatus;
use App\Enums\SyncConfigurationOperationalState;
use App\Enums\SyncDataDomain;
use App\Enums\SyncRunMode;
use App\Enums\SyncSemanticOperation;
use App\Enums\UserRole;
use App\Models\ConnectorAccount;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\SyncConfiguration;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Catalog\ProductVariantIdentityMutationService;
use App\Services\Sync\CreateSyncConfigurationInput;
use App\Services\Sync\SyncConfigurationService;
use App\Support\Catalog\Exceptions\ProductVariantIdentityException;
use App\Support\Connectors\Transport\ConnectorTransportDeadline;
use App\Support\Connectors\Transport\Dns\DnsResolutionResult;
use App\Support\Connectors\Transport\Dns\DnsResolver;
use App\Support\Sync\SyncExternalContext;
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

class F2VariantSkuSelectedTransferTest extends TestCase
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
            [SyncDataDomain::Products, SyncSemanticOperation::Export, SyncRunMode::Live],
        ]);
        if (PHP_OS_FAMILY !== 'Linux') {
            app()->instance(DnsResolver::class, new class implements DnsResolver
            {
                public function resolve(string $absoluteHostname, ConnectorTransportDeadline $deadline): DnsResolutionResult
                {
                    return new DnsResolutionResult(true, $absoluteHostname, [], $absoluteHostname, ['127.0.0.1'], null, false, false, false);
                }
            });
        }
        $this->workspace = $this->defaultWorkspace();
        $this->actor = $this->createStaffUser(UserRole::Admin);
        $this->grantExactWorkspacePermissions($this->workspace, $this->actor, [
            WorkspacePermissions::MANAGE_PRODUCTS,
            WorkspacePermissions::MANAGE_SYNC_CONFIGURATIONS,
            WorkspacePermissions::RUN_SYNC_PREVIEW,
            WorkspacePermissions::RUN_SYNC_LIVE,
            WorkspacePermissions::VIEW_CONNECTOR_ACCOUNTS,
        ]);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    #[Test]
    public function variant_identity_update_enforces_workspace_sku_uniqueness(): void
    {
        $existing = $this->createProduct('B2BTEST-F2-COLLIDE');
        $product = $this->createProduct('B2BTEST-F2-PARENT');
        $variant = ProductVariant::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'product_id' => $product->id,
            'sku' => null,
            'is_active' => true,
        ]);
        $this->expectException(ProductVariantIdentityException::class);
        app(ProductVariantIdentityMutationService::class)->update($this->actor, $this->workspace, $product, $variant, $existing->sku, null);
    }

    private function channelAccount(): ConnectorAccount
    {
        return $this->createConnectorAccount(overrides: ['auth_profile' => 'test_adobe_products_export_sync_support', 'connection_status' => ConnectorAccountConnectionStatus::Connected]);
    }

    private function createProductsExportConfiguration(ConnectorAccount $account): SyncConfiguration
    {
        $configuration = app(SyncConfigurationService::class)->create($account, new CreateSyncConfigurationInput(SyncDataDomain::Products, SyncExternalContext::default(), [SyncSemanticOperation::Export], SyncConfigurationOperationalState::Enabled));
        SyncConfiguration::withoutWorkspaceScope()->where('id', $configuration->id)->update(['connector_execution_configuration' => json_encode(['attribute_set_id' => 4], JSON_THROW_ON_ERROR)]);

        return $configuration->refresh();
    }

    private function createProduct(string $sku, array $attributes = []): Product
    {
        return Product::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'onec_guid' => null,
            'sku' => $sku,
            'name' => 'Product '.$sku,
            'is_active' => true,
            ...$attributes,
        ]);
    }
}
