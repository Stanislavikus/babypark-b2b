<?php

namespace Tests\Feature\Sync;

use App\Enums\SyncConfigurationOperationalState;
use App\Enums\SyncDataDomain;
use App\Enums\SyncPreviewOutcome;
use App\Enums\SyncRunMode;
use App\Enums\SyncRunStatus;
use App\Enums\SyncSemanticOperation;
use App\Enums\UserRole;
use App\Filament\Pages\Sync\ManageAdobeProductsChannel;
use App\Models\Product;
use App\Models\SyncConfiguration;
use App\Models\SyncRun;
use App\Models\SyncRunItem;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Sync\ProductChannelSelectionService;
use App\Services\Sync\ProductChannelWorkbenchReadService;
use App\Support\Workspace\WorkspacePermissions;
use Database\Seeders\ConnectorFoundationSeeder;
use Database\Seeders\WorkspaceRbacPermissionSeeder;
use Database\Seeders\WorkspaceSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\ConfiguresSyncSupportProfiles;
use Tests\Concerns\CreatesBrandFixtures;
use Tests\Concerns\CreatesConnectorAccountFixtures;
use Tests\Concerns\InteractsWithWorkspaceRbac;
use Tests\TestCase;

class ProductChannelReadinessWorkbenchTest extends TestCase
{
    use ConfiguresSyncSupportProfiles;
    use CreatesBrandFixtures;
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
    public function workbench_read_model_counts_only_channel_products_for_completed_preview_run(): void
    {
        $account = $this->createConnectorAccount();
        $configuration = $this->createProductsExportConfiguration($account->id);
        $inChannel = $this->createProduct('WB-READY');
        $extra = $this->createProduct('WB-EXTRA');

        app(ProductChannelSelectionService::class)->add(
            $this->actor,
            $this->workspace,
            $configuration->id,
            [$inChannel->id],
        );

        $run = SyncRun::withoutWorkspaceScope()->create([
            'id' => (string) Str::uuid(),
            'workspace_id' => $this->workspace->id,
            'sync_configuration_id' => $configuration->id,
            'configuration_revision' => $configuration->configuration_revision,
            'mode' => SyncRunMode::Preview,
            'semantic_operation' => SyncSemanticOperation::Export,
            'status' => SyncRunStatus::Completed,
            'initiated_by_user_id' => $this->actor->id,
            'configuration_snapshot' => [],
            'completed_at' => now(),
        ]);

        SyncRunItem::withoutWorkspaceScope()->create([
            'id' => (string) Str::uuid(),
            'workspace_id' => $this->workspace->id,
            'sync_run_id' => $run->id,
            'product_id' => $inChannel->id,
            'outcome' => SyncPreviewOutcome::Ready,
            'findings' => [],
        ]);

        SyncRunItem::withoutWorkspaceScope()->create([
            'id' => (string) Str::uuid(),
            'workspace_id' => $this->workspace->id,
            'sync_run_id' => $run->id,
            'product_id' => $extra->id,
            'outcome' => SyncPreviewOutcome::Blocked,
            'findings' => [],
        ]);

        $readModel = app(ProductChannelWorkbenchReadService::class)->project(
            $this->actor,
            $this->workspace,
            (string) $account->id,
        );

        $this->assertSame(1, $readModel->totalInChannel);
        $this->assertSame(1, $readModel->readyCount);
        $this->assertSame(0, $readModel->blockedCount);
        $this->assertSame(0, $readModel->notCheckedCount);
    }

    #[Test]
    public function blocked_readiness_card_filters_table_rows(): void
    {
        $account = $this->createConnectorAccount();
        $configuration = $this->createProductsExportConfiguration($account->id);
        $blocked = $this->createProduct('WB-BLOCKED');
        $ready = $this->createProduct('WB-READY-ROW');

        app(ProductChannelSelectionService::class)->add(
            $this->actor,
            $this->workspace,
            $configuration->id,
            [$blocked->id, $ready->id],
        );

        $run = SyncRun::withoutWorkspaceScope()->create([
            'id' => (string) Str::uuid(),
            'workspace_id' => $this->workspace->id,
            'sync_configuration_id' => $configuration->id,
            'configuration_revision' => $configuration->configuration_revision,
            'mode' => SyncRunMode::Preview,
            'semantic_operation' => SyncSemanticOperation::Export,
            'status' => SyncRunStatus::Completed,
            'initiated_by_user_id' => $this->actor->id,
            'configuration_snapshot' => [],
            'completed_at' => now(),
        ]);

        foreach ([$blocked, $ready] as $index => $product) {
            SyncRunItem::withoutWorkspaceScope()->create([
                'id' => (string) Str::uuid(),
                'workspace_id' => $this->workspace->id,
                'sync_run_id' => $run->id,
                'product_id' => $product->id,
                'outcome' => $index === 0 ? SyncPreviewOutcome::Blocked : SyncPreviewOutcome::Ready,
                'findings' => [],
            ]);
        }

        $configuration->refresh();

        Livewire::actingAs($this->actor)
            ->test(ManageAdobeProductsChannel::class, ['account' => $account->id])
            ->call('setReadinessFilter', 'blocked')
            ->assertSet('readinessFilter', 'blocked')
            ->assertSee($blocked->name)
            ->call('setReadinessFilter', 'blocked')
            ->assertSet('readinessFilter', null);
    }

    private function createProductsExportConfiguration(string $accountId): SyncConfiguration
    {
        return SyncConfiguration::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'connector_account_id' => $accountId,
            'data_domain' => SyncDataDomain::Products,
            'external_context' => [],
            'enabled_operations' => [SyncSemanticOperation::Export->value],
            'operational_state' => SyncConfigurationOperationalState::Enabled,
            'configuration_revision' => 'seed-channel-revision',
        ]);
    }

    /** @param array<string, mixed> $attributes */
    private function createProduct(string $sku, array $attributes = []): Product
    {
        if (array_key_exists('brand', $attributes)) {
            $brand = (string) $attributes['brand'];
            unset($attributes['brand']);
            $attributes['brand_id'] = $this->brandFixture($this->workspace, $brand)->id;
        }

        return Product::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'onec_guid' => (string) Str::uuid(),
            'sku' => $sku,
            'name' => 'Product '.$sku,
            'is_active' => true,
            ...$attributes,
        ]);
    }
}
