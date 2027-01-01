<?php

namespace Tests\Feature;

use App\Enums\ConnectorAccountConnectionStatus;
use App\Enums\SyncConfigurationOperationalState;
use App\Enums\SyncDataDomain;
use App\Enums\SyncSemanticOperation;
use App\Enums\UserRole;
use App\Filament\Pages\AdminChannelsNavigationRegistrar;
use App\Filament\Pages\Sync\ListSyncDataSetup;
use App\Filament\Pages\Sync\ManageAdobeProductsChannel;
use App\Filament\Pages\Sync\ManageAdobeStructure;
use App\Filament\Resources\CategoryResource;
use App\Filament\Resources\FieldDefinitionResource;
use App\Filament\Resources\ProductResource;
use App\Filament\Resources\ProductResource\Pages\ListB2bProducts;
use App\Filament\Resources\ProductResource\Pages\ListProducts;
use App\Filament\Resources\ProductResource\Pages\ViewProduct;
use App\Models\Product;
use App\Models\ProductType;
use App\Models\SyncConfiguration;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Filament\AdminChannelsNavigation;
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
use Tests\Concerns\CreatesConnectorAccountFixtures;
use Tests\Concerns\InteractsWithWorkspaceRbac;
use Tests\TestCase;

class ChannelsNavProductsListsTest extends TestCase
{
    use ConfiguresSyncSupportProfiles;
    use CreatesConnectorAccountFixtures;
    use InteractsWithWorkspaceRbac;
    use RefreshDatabase;

    private Workspace $workspace;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(WorkspaceSeeder::class);
        $this->seed(ConnectorFoundationSeeder::class);
        $this->seed(WorkspaceRbacPermissionSeeder::class);

        $this->workspace = Workspace::query()->where('is_default', true)->sole();
        $this->admin = $this->createStaffUser(UserRole::Admin);
        $this->admin->forceFill(['is_platform_owner' => true])->save();
        $this->grantExactWorkspacePermissions($this->workspace, $this->admin, [
            WorkspacePermissions::MANAGE_PRODUCTS,
            WorkspacePermissions::MANAGE_SYNC_CONFIGURATIONS,
            WorkspacePermissions::RUN_SYNC_PREVIEW,
            WorkspacePermissions::VIEW_CONNECTOR_ACCOUNTS,
            WorkspacePermissions::MANAGE_WORKSPACE_ACCESS,
        ]);
        $this->configureAdobeProductsExportSyncSupportProfile([
            [SyncDataDomain::Products, SyncSemanticOperation::Export],
        ]);

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($this->admin);
    }

    #[Test]
    public function master_products_list_shows_catalog_columns_without_b2b_trade_columns(): void
    {
        $this->createProductRecord('MASTER-LIST-A');

        $component = Livewire::test(ListProducts::class);

        foreach ([
            'first_image',
            'name',
            'sku',
            'brand.name',
            'category.name',
            'product_type_display',
            'lifecycle_status',
            'data_state',
            'sync_channels',
            'updated_at',
        ] as $column) {
            $component->assertCanRenderTableColumn($column);
        }

        $masterColumnNames = collect($component->instance()->getTable()->getColumns())
            ->map(fn ($column) => $column->getName())
            ->all();

        foreach (['admin_sale_price', 'stock_status', 'rrp', 'cost_price_summary', 'margin'] as $column) {
            $this->assertNotContains($column, $masterColumnNames, "Master list must not define column [{$column}]");
        }

        $filters = collect($component->instance()->getTable()->getFilters())->map->getName()->all();

        $this->assertContains('product_type_id', $filters);
        $this->assertContains('sync_channel', $filters);
        // Products for the reviews of buyers are chosen by stock (ADR-115); the columns of trade stay in the B2B list.
        $this->assertContains('availability', $filters);
        $this->assertContains('buyer_voice', $filters);

        $component->assertSee(__('products.navigation.all_products'));
    }

    #[Test]
    public function b2b_products_list_shows_trade_columns_without_master_channel_columns(): void
    {
        $this->createProductRecord('B2B-LIST-A');

        $component = Livewire::test(ListB2bProducts::class)->assertOk();

        foreach ([
            'admin_sale_price',
            'stock_status',
            'lifecycle_status',
        ] as $column) {
            $component->assertCanRenderTableColumn($column);
        }

        $b2bColumnNames = collect($component->instance()->getTable()->getColumns())
            ->map(fn ($column) => $column->getName())
            ->all();

        foreach (['data_state', 'sync_channels'] as $column) {
            $this->assertNotContains($column, $b2bColumnNames, "B2B list must not define column [{$column}]");
        }

        $filters = collect($component->instance()->getTable()->getFilters())->map->getName()->all();
        $this->assertContains('availability', $filters);
        $this->assertNotContains('sync_channel', $filters);

        $table = $component->instance()->getTable();
        $bulkActionNames = collect($table->getBulkActions())
            ->flatMap(fn ($group) => method_exists($group, 'getActions') ? $group->getActions() : [$group])
            ->map(fn ($action) => $action->getName())
            ->all();

        $this->assertContains('add_tags', $bulkActionNames);
        $this->assertContains('assign_b2b_category', $bulkActionNames);
        $this->assertContains('remove_tags', $bulkActionNames);
        $this->assertNotContains('add_to_sync_channel', $bulkActionNames);
        $this->assertNotContains('remove_from_sync_channel', $bulkActionNames);
    }

    #[Test]
    public function b2b_route_is_registered_before_product_view_route(): void
    {
        $product = $this->createProductRecord('ROUTE-B2B-A');

        $this->get('/admin/products/b2b')->assertOk();
        $this->get('/admin/products/'.$product->id)->assertOk();

        Livewire::test(ViewProduct::class, ['record' => $product->getRouteKey()]);
    }

    #[Test]
    public function b2b_list_renders_workbench_tabs_in_html(): void
    {
        $this->createProductRecord('B2B-SHELL-A');

        $component = Livewire::test(ListB2bProducts::class)
            ->assertSee('b2b-workbench-tab-products', false);

        if ($component->instance()->b2bWorkbenchCanAccessCategories()) {
            $component->assertSee('b2b-workbench-tab-categories', false)
                ->assertSee(CategoryResource::getUrl('index'), false);
        } else {
            $component->assertDontSee('b2b-workbench-tab-categories', false);
        }

        if ($component->instance()->b2bWorkbenchCanAccessAttributes()) {
            $component->assertSee('b2b-workbench-tab-attributes', false)
                ->assertSee(FieldDefinitionResource::getUrl('index'), false);
        } else {
            $component->assertDontSee('b2b-workbench-tab-attributes', false);
        }
    }

    #[Test]
    public function magento_workbench_auxiliary_tabs_match_target_page_can_access(): void
    {
        $account = $this->createConnectorAccount(overrides: [
            'connection_status' => ConnectorAccountConnectionStatus::Connected,
        ]);
        SyncConfiguration::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'connector_account_id' => $account->id,
            'data_domain' => SyncDataDomain::Products,
            'external_context' => [],
            'enabled_operations' => [SyncSemanticOperation::Export->value],
            'operational_state' => SyncConfigurationOperationalState::Enabled,
            'configuration_revision' => 'workbench-tab-access-revision',
        ]);

        $accountId = (string) $account->id;

        $channelPage = Livewire::test(ManageAdobeProductsChannel::class, ['account' => $accountId]);

        $canSetup = (bool) $channelPage->get('canAccessWorkbenchSetup');
        $canStructure = (bool) $channelPage->get('canAccessWorkbenchStructure');

        $this->assertTrue($canSetup);
        $this->assertTrue($canStructure);

        $channelPage
            ->assertSee('product-workbench-tab-settings', false)
            ->assertDontSee('product-workbench-settings-sections', false);

        Livewire::test(ManageAdobeStructure::class, ['account' => $accountId])
            ->assertSeeInOrder([
                'product-workbench-section-setup',
                'product-workbench-section-categories',
                'product-workbench-section-attribute_sets',
                'product-workbench-section-refresh',
            ], false);

        $channelOnlyActor = $this->createStaffUser(UserRole::Manager);
        $this->grantExactWorkspacePermissions($this->workspace, $channelOnlyActor, [
            WorkspacePermissions::RUN_SYNC_PREVIEW,
        ]);

        Livewire::actingAs($channelOnlyActor)
            ->test(ManageAdobeProductsChannel::class, ['account' => $accountId])
            ->assertSet('canAccessWorkbenchSetup', false)
            ->assertSet('canAccessWorkbenchStructure', true)
            ->assertSee('product-workbench-tab-settings', false);

        Livewire::actingAs($channelOnlyActor)
            ->withQueryParams(['tab' => 'refresh'])
            ->test(ManageAdobeStructure::class, ['account' => $accountId])
            ->assertSet('activeTab', 'refresh')
            ->assertDontSee('product-workbench-section-setup', false)
            ->assertSee('product-workbench-section-categories', false);
    }

    #[Test]
    public function navigation_places_channels_group_immediately_after_catalog_without_dropping_groups(): void
    {
        app()->setLocale('uk');

        AdminChannelsNavigationRegistrar::registerNavigationItems();

        $groupLabels = collect(Filament::getNavigation())
            ->map(fn ($group) => $group->getLabel())
            ->values()
            ->all();

        $catalogLabel = 'Каталог';
        $channelsLabel = 'Канали';

        $catalogIndex = array_search($catalogLabel, $groupLabels, true);
        $channelsIndex = array_search($channelsLabel, $groupLabels, true);

        $this->assertNotFalse($catalogIndex, 'Groups: '.implode(', ', $groupLabels));
        $this->assertNotFalse($channelsIndex, 'Groups: '.implode(', ', $groupLabels));
        $this->assertSame($catalogIndex + 1, $channelsIndex);

        foreach ([
            'B2B',
            'Модель даних і коннектори',
            'Налаштування',
            'Система',
        ] as $expectedGroup) {
            $this->assertContains($expectedGroup, $groupLabels, 'Groups: '.implode(', ', $groupLabels));
        }

        $itemUrls = collect(Filament::getNavigation())
            ->flatMap(fn ($group) => $group->getItems())
            ->map(fn ($item) => $item->getUrl())
            ->all();

        $this->assertTrue(
            collect($itemUrls)->contains(fn (string $url): bool => str_ends_with($url, '/admin/integrations')),
            'Integrations hub must remain in navigation. URLs: '.implode(', ', $itemUrls),
        );
    }

    #[Test]
    public function channels_navigation_includes_b2b_and_magento_without_sync_setup_group(): void
    {
        $account = $this->createConnectorAccount(overrides: [
            'connection_status' => ConnectorAccountConnectionStatus::Connected,
        ]);
        SyncConfiguration::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'connector_account_id' => $account->id,
            'data_domain' => SyncDataDomain::Products,
            'external_context' => [],
            'enabled_operations' => [SyncSemanticOperation::Export->value],
            'operational_state' => SyncConfigurationOperationalState::Enabled,
            'configuration_revision' => 'channels-nav-test-revision',
        ]);

        $labels = collect(AdminChannelsNavigation::items())->map(fn ($item) => $item->getLabel())->all();

        $this->assertContains(__('channels.navigation.b2b'), $labels);
        $this->assertContains(__('channels.navigation.magento'), $labels, 'Labels: '.implode(', ', $labels));

        $groupLabels = collect(Filament::getNavigation())->map(fn ($group) => $group->getLabel())->all();
        $this->assertContains('Канали', $groupLabels);
        $this->assertNotContains(__('sync_data_setup.navigation.group'), $groupLabels);

        $this->assertFalse(ListSyncDataSetup::shouldRegisterNavigation());

        $magentoItem = collect(AdminChannelsNavigation::items())
            ->first(fn ($item) => $item->getUrl() === ManageAdobeProductsChannel::getUrl(['account' => $account->id]));
        $this->assertNotNull($magentoItem);
    }

    #[Test]
    public function publication_and_remote_catalog_use_distinct_link_labels(): void
    {
        $this->assertNotSame(
            __('product_channels.workbench.publication.columns.in_magento'),
            __('product_channels.workbench.overview.columns.platform_link'),
        );
    }

    #[Test]
    public function b2b_list_hides_foreign_workspace_products(): void
    {
        $foreignWorkspace = Workspace::query()->create([
            'name' => 'Foreign nav workspace',
            'is_default' => false,
        ]);

        $local = $this->createProductRecord('B2B-ISO-LOCAL');
        Product::withoutWorkspaceScope()->create([
            'workspace_id' => $foreignWorkspace->id,
            'onec_guid' => (string) Str::uuid(),
            'sku' => 'B2B-ISO-FOREIGN',
            'name' => 'Foreign only',
            'is_active' => true,
        ]);

        $component = Livewire::test(ListB2bProducts::class);

        $skus = collect($component->instance()->getTableRecords()->items())->pluck('sku')->all();
        $this->assertContains($local->sku, $skus);
        $this->assertNotContains('B2B-ISO-FOREIGN', $skus);
    }

    #[Test]
    public function b2b_list_returns_forbidden_without_manage_products_permission(): void
    {
        $viewer = $this->createStaffUser(UserRole::Manager);
        $this->grantExactWorkspacePermissions($this->workspace, $viewer, []);

        $this->actingAs($viewer);

        $this->assertFalse(ProductResource::getCreateAuthorizationResponse()->allowed());
    }

    private function createProductRecord(string $sku): Product
    {
        $type = ProductType::withoutWorkspaceScope()->firstOrFail();

        return Product::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'product_type_id' => $type->id,
            'onec_guid' => (string) Str::uuid(),
            'sku' => $sku,
            'name' => $sku.' name',
            'is_active' => true,
        ]);
    }
}
