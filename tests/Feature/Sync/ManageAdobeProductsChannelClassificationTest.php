<?php

namespace Tests\Feature\Sync;

use App\Enums\ConnectorAccountConnectionStatus;
use App\Enums\SyncConfigurationOperationalState;
use App\Enums\SyncDataDomain;
use App\Enums\SyncSemanticOperation;
use App\Enums\UserRole;
use App\Filament\Pages\Sync\ManageAdobeProductsChannel;
use App\Models\AdobeProductAttributeSet;
use App\Models\AdobeProductCategory;
use App\Models\AdobeProductCategoryOverride;
use App\Models\AdobeProductTypeAttributeSetDefault;
use App\Models\Category;
use App\Models\ConnectorAccount;
use App\Models\ConnectorCategoryMapping;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\SyncConfiguration;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Connectors\AdobeRemoteCatalogProjectionService;
use App\Services\Connectors\ConnectorDiscoverySourceResolver;
use App\Services\Sync\AdobeProductClassificationMutationService;
use App\Services\Sync\AdobeProductClassificationReadService;
use App\Services\Sync\CreateSyncConfigurationInput;
use App\Services\Sync\ProductChannelSelectionService;
use App\Services\Sync\SyncConfigurationService;
use App\Support\Connectors\Transport\ConnectorTransportDeadline;
use App\Support\Connectors\Transport\Dns\DnsResolutionResult;
use App\Support\Connectors\Transport\Dns\DnsResolver;
use App\Support\Sync\SyncExternalContext;
use App\Support\Workspace\WorkspacePermissions;
use Database\Seeders\ConnectorFoundationSeeder;
use Database\Seeders\WorkspaceRbacPermissionSeeder;
use Database\Seeders\WorkspaceSeeder;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\ConfiguresSyncSupportProfiles;
use Tests\Concerns\CreatesBrandFixtures;
use Tests\Concerns\CreatesConnectorAccountFixtures;
use Tests\Concerns\InteractsWithWorkspaceRbac;
use Tests\Support\SpyAdobeProductClassificationReadService;
use Tests\TestCase;

class ManageAdobeProductsChannelClassificationTest extends TestCase
{
    use ConfiguresSyncSupportProfiles;
    use CreatesBrandFixtures;
    use CreatesConnectorAccountFixtures;
    use InteractsWithWorkspaceRbac;
    use RefreshDatabase;

    private Workspace $workspace;

    private User $actor;

    private ?AdobeProductClassificationReadService $classificationReadInner = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(WorkspaceSeeder::class);
        $this->seed(ConnectorFoundationSeeder::class);
        $this->seed(WorkspaceRbacPermissionSeeder::class);
        $this->configureAdobeProductsExportSyncSupportProfile([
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
            WorkspacePermissions::VIEW_CONNECTOR_ACCOUNTS,
            WorkspacePermissions::MANAGE_SYNC_CONFIGURATIONS,
            WorkspacePermissions::RUN_SYNC_PREVIEW,
        ]);

        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    #[Test]
    public function classification_columns_show_mapping_override_and_unresolved_and_batch_resolve_once(): void
    {
        app()->setLocale('uk');

        $spy = $this->bindClassificationReadSpy();

        [$account, $configuration, $mapped, $override, $unresolved] = $this->seedClassificationColumnFixtures();

        foreach ([$mapped, $override, $unresolved] as $product) {
            app(ProductChannelSelectionService::class)->add(
                $this->actor,
                $this->workspace,
                $configuration->id,
                [$product->id],
            );
        }

        session()->put('tables.'.md5(ManageAdobeProductsChannel::class).'_per_page', 20);

        $component = Livewire::actingAs($this->actor)
            ->test(ManageAdobeProductsChannel::class, ['account' => $account->id])
            ->assertCanSeeTableRecords([$mapped, $override, $unresolved]);

        $ensureLoaded = new \ReflectionMethod(ManageAdobeProductsChannel::class, 'ensurePageClassificationPresentationLoaded');
        $ensureLoaded->setAccessible(true);
        $ensureLoaded->invoke($component->instance());

        $resolved = $this->classificationReadInner->resolveForProductIds($account, [
            (int) $mapped->id,
            (int) $override->id,
            (int) $unresolved->id,
        ]);

        $this->assertSame('category_mapping', $resolved[(string) $mapped->id]->categorySource);
        $this->assertSame('product_override', $resolved[(string) $override->id]->categorySource);
        $this->assertContains('category_unresolved', $resolved[(string) $unresolved->id]->blockers);
        $this->assertSame(1, $spy->resolveForProductIdsCalls);
    }

    #[Test]
    public function assign_magento_category_bulk_action_is_promoted_primary_toolbar_button(): void
    {
        [$account, $configuration, $mapped] = array_slice($this->seedClassificationColumnFixtures(), 0, 3);

        app(ProductChannelSelectionService::class)->add(
            $this->actor,
            $this->workspace,
            $configuration->id,
            [$mapped->id],
        );

        $table = Livewire::actingAs($this->actor)
            ->test(ManageAdobeProductsChannel::class, ['account' => $account->id])
            ->instance()
            ->getTable();

        $hasTopLevelAssign = false;
        foreach ($table->getToolbarActions() as $toolbarAction) {
            if ($toolbarAction instanceof BulkAction && $toolbarAction->getName() === 'assignMagentoCategoryBulk') {
                $hasTopLevelAssign = true;
                $this->assertSame('primary', $toolbarAction->getColor());
            }

            if ($toolbarAction instanceof BulkActionGroup) {
                $this->assertArrayNotHasKey(
                    'assignMagentoCategoryBulk',
                    $toolbarAction->getFlatActions(),
                    'Primary Magento category assign must not be nested inside BulkActionGroup.',
                );
            }
        }

        $this->assertTrue($hasTopLevelAssign);
    }

    #[Test]
    public function bulk_assign_category_writes_overrides_for_selected_products_only(): void
    {
        app()->setLocale('uk');

        [$account, $configuration, $mapped, $override, $unresolved] = $this->seedClassificationColumnFixtures();

        foreach ([$mapped, $override, $unresolved] as $product) {
            app(ProductChannelSelectionService::class)->add(
                $this->actor,
                $this->workspace,
                $configuration->id,
                [$product->id],
            );
        }

        $component = Livewire::actingAs($this->actor)
            ->test(ManageAdobeProductsChannel::class, ['account' => $account->id]);

        $this->invokeChannelBulkAssign($component, collect([$mapped, $unresolved]), ['external_category_ids' => ['21']]);

        $this->assertDatabaseHas('adobe_product_category_overrides', [
            'workspace_id' => $this->workspace->id,
            'connector_account_id' => $account->id,
            'product_id' => $mapped->id,
            'external_category_id' => '21',
        ]);
        $this->assertDatabaseHas('adobe_product_category_overrides', [
            'workspace_id' => $this->workspace->id,
            'connector_account_id' => $account->id,
            'product_id' => $unresolved->id,
            'external_category_id' => '21',
        ]);
        $this->assertDatabaseHas('adobe_product_category_overrides', [
            'workspace_id' => $this->workspace->id,
            'connector_account_id' => $account->id,
            'product_id' => $override->id,
            'external_category_id' => '22',
        ]);
        $this->assertDatabaseMissing('adobe_product_category_overrides', [
            'workspace_id' => $this->workspace->id,
            'connector_account_id' => $account->id,
            'product_id' => $override->id,
            'external_category_id' => '21',
        ]);
    }

    #[Test]
    public function bulk_assign_rejects_missing_since_category_without_writes(): void
    {
        [$account, $configuration, $mapped] = array_slice($this->seedClassificationColumnFixtures(), 0, 3);

        AdobeProductCategory::withoutWorkspaceScope()
            ->where('workspace_id', $this->workspace->id)
            ->where('connector_account_id', $account->id)
            ->where('external_category_id', '22')
            ->update(['missing_since' => now()]);

        app(ProductChannelSelectionService::class)->add(
            $this->actor,
            $this->workspace,
            $configuration->id,
            [$mapped->id],
        );

        $component = Livewire::actingAs($this->actor)
            ->test(ManageAdobeProductsChannel::class, ['account' => $account->id]);

        $this->invokeChannelBulkAssign($component, collect([$mapped]), ['external_category_ids' => ['22']]);

        $this->assertDatabaseMissing('adobe_product_category_overrides', [
            'workspace_id' => $this->workspace->id,
            'product_id' => $mapped->id,
        ]);
    }

    #[Test]
    public function bulk_assign_does_not_change_product_from_foreign_workspace(): void
    {
        [$account, $configuration, $mapped] = array_slice($this->seedClassificationColumnFixtures(), 0, 3);

        app(ProductChannelSelectionService::class)->add(
            $this->actor,
            $this->workspace,
            $configuration->id,
            [$mapped->id],
        );

        $foreignWorkspace = Workspace::query()->create([
            'name' => 'Foreign CLS WS',
            'slug' => 'foreign-cls-'.Str::random(6),
            'is_default' => false,
        ]);
        $foreignProduct = Product::withoutWorkspaceScope()->create([
            'workspace_id' => $foreignWorkspace->id,
            'onec_guid' => (string) Str::uuid(),
            'sku' => 'FOREIGN-CLS',
            'name' => 'Foreign',
            'is_active' => true,
        ]);

        $component = Livewire::actingAs($this->actor)
            ->test(ManageAdobeProductsChannel::class, ['account' => $account->id]);

        $this->invokeChannelBulkAssign($component, collect([$mapped, $foreignProduct]), ['external_category_ids' => ['22']]);

        $this->assertDatabaseHas('adobe_product_category_overrides', [
            'product_id' => $mapped->id,
            'external_category_id' => '22',
        ]);
        $this->assertDatabaseMissing('adobe_product_category_overrides', [
            'product_id' => $foreignProduct->id,
        ]);
    }

    #[Test]
    public function user_without_manage_sync_configurations_cannot_see_bulk_classification_actions(): void
    {
        $limited = $this->createStaffUser(UserRole::Manager);
        $this->makeWorkspaceMembership($this->workspace, $limited);
        $this->grantExactWorkspacePermissions($this->workspace, $limited, [
            WorkspacePermissions::VIEW_CONNECTOR_ACCOUNTS,
            WorkspacePermissions::RUN_SYNC_PREVIEW,
        ]);

        $account = $this->createConnectorAccount(overrides: [
            'connection_status' => ConnectorAccountConnectionStatus::Connected,
        ]);

        Livewire::actingAs($limited)
            ->test(ManageAdobeProductsChannel::class, ['account' => $account->id])
            ->assertTableBulkActionHidden('assignMagentoCategoryBulk')
            ->assertTableBulkActionHidden('assignMagentoAttributeSetBulk')
            ->assertTableBulkActionHidden('resetMagentoClassificationToRuleBulk');
    }

    #[Test]
    public function direct_mutation_call_without_permission_does_not_write_overrides(): void
    {
        [$account, , $mapped] = array_slice($this->seedClassificationColumnFixtures(), 0, 3);

        $limited = $this->createStaffUser(UserRole::Manager);
        $this->grantExactWorkspacePermissions($this->workspace, $limited, [
            WorkspacePermissions::VIEW_CONNECTOR_ACCOUNTS,
        ]);

        $this->expectException(AuthorizationException::class);

        app(AdobeProductClassificationMutationService::class)->replaceProductCategoryOverrides(
            $limited,
            $this->workspace,
            $account,
            $mapped,
            ['22'],
        );
    }

    #[Test]
    public function reset_to_rule_bulk_restores_category_mapping_source(): void
    {
        [$account, $configuration, $mapped, $override] = array_slice($this->seedClassificationColumnFixtures(), 0, 4);

        app(ProductChannelSelectionService::class)->add(
            $this->actor,
            $this->workspace,
            $configuration->id,
            [$override->id],
        );

        $component = Livewire::actingAs($this->actor)
            ->test(ManageAdobeProductsChannel::class, ['account' => $account->id]);

        $this->invokeChannelBulkReset($component, collect([$override]));

        $this->assertFalse(AdobeProductCategoryOverride::withoutWorkspaceScope()
            ->where('workspace_id', $this->workspace->id)
            ->where('connector_account_id', $account->id)
            ->where('product_id', $override->id)
            ->exists());

        $classification = app(AdobeProductClassificationReadService::class)->resolve($account, $override->fresh());
        $this->assertSame('category_mapping', $classification->categorySource);
        $this->assertSame(['21'], $classification->externalCategoryIds);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function invokeChannelBulkAssign(Testable $component, Collection $records, array $data): void
    {
        $method = new \ReflectionMethod(ManageAdobeProductsChannel::class, 'bulkAssignMagentoCategories');
        $method->setAccessible(true);
        $method->invoke($component->instance(), $records, $data);
    }

    private function invokeChannelBulkReset(Testable $component, Collection $records): void
    {
        $method = new \ReflectionMethod(ManageAdobeProductsChannel::class, 'bulkResetMagentoClassificationToRule');
        $method->setAccessible(true);
        $method->invoke($component->instance(), $records);
    }

    private function bindClassificationReadSpy(): SpyAdobeProductClassificationReadService
    {
        $this->classificationReadInner = new AdobeProductClassificationReadService(
            app(AdobeRemoteCatalogProjectionService::class),
        );
        $spy = new SpyAdobeProductClassificationReadService($this->classificationReadInner);
        $this->app->instance(AdobeProductClassificationReadService::class, $spy);

        return $spy;
    }

    /**
     * @return array{0: ConnectorAccount, 1: SyncConfiguration, 2: Product, 3: Product, 4: Product}
     */
    private function seedClassificationColumnFixtures(): array
    {
        $account = $this->createConnectorAccount(overrides: [
            'connection_status' => ConnectorAccountConnectionStatus::Connected,
        ]);
        $configuration = $this->createProductsExportConfiguration($account);
        $source = app(ConnectorDiscoverySourceResolver::class)->resolve($account);

        $masterMapped = Category::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'name' => 'Mapped master',
        ]);
        $masterOverride = Category::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'name' => 'Override master',
        ]);

        foreach ([
            ['id' => '21', 'name' => 'Mapped toys', 'breadcrumb' => 'Baby > Mapped toys'],
            ['id' => '22', 'name' => 'Manual toys', 'breadcrumb' => 'Baby > Manual toys'],
        ] as $category) {
            AdobeProductCategory::withoutWorkspaceScope()->create([
                'workspace_id' => $this->workspace->id,
                'connector_account_id' => $account->id,
                'external_category_id' => $category['id'],
                'parent_external_category_id' => '2',
                'name' => $category['name'],
                'provider_path' => '1/2/'.$category['id'],
                'breadcrumb' => $category['breadcrumb'],
                'level' => 2,
                'position' => 1,
                'is_active' => true,
                'first_seen_at' => now(),
                'last_seen_at' => now(),
                'missing_since' => null,
            ]);
        }

        ConnectorCategoryMapping::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'connector_account_id' => $account->id,
            'category_id' => $masterMapped->id,
            'external_category_id' => '21',
        ]);
        ConnectorCategoryMapping::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'connector_account_id' => $account->id,
            'category_id' => $masterOverride->id,
            'external_category_id' => '21',
        ]);

        $set = AdobeProductAttributeSet::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'connector_account_id' => $account->id,
            'connector_schema_source_id' => $source->id,
            'provider_attribute_set_id' => 4,
            'name' => 'Default',
            'first_seen_at' => now(),
            'last_seen_at' => now(),
            'missing_since' => null,
        ]);

        $mapped = $this->createProductWithVariant('CLS-MAPPED', ['category_id' => $masterMapped->id]);
        $override = $this->createProductWithVariant('CLS-OVERRIDE', ['category_id' => $masterOverride->id]);
        $unresolved = $this->createProductWithVariant('CLS-UNRESOLVED');

        AdobeProductTypeAttributeSetDefault::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'connector_account_id' => $account->id,
            'product_type_id' => $mapped->product_type_id,
            'adobe_product_attribute_set_id' => $set->id,
        ]);

        AdobeProductCategoryOverride::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'connector_account_id' => $account->id,
            'product_id' => $override->id,
            'external_category_id' => '22',
        ]);

        return [$account, $configuration, $mapped, $override, $unresolved];
    }

    private function createProductsExportConfiguration(ConnectorAccount $account): SyncConfiguration
    {
        $configuration = app(SyncConfigurationService::class)->create($account, new CreateSyncConfigurationInput(
            dataDomain: SyncDataDomain::Products,
            externalContext: SyncExternalContext::default(),
            enabledOperations: [SyncSemanticOperation::Export],
            operationalState: SyncConfigurationOperationalState::Enabled,
        ));

        SyncConfiguration::withoutWorkspaceScope()
            ->where('id', $configuration->id)
            ->update([
                'connector_execution_configuration' => json_encode(['attribute_set_id' => 4], JSON_THROW_ON_ERROR),
            ]);

        return $configuration->refresh();
    }

    /** @param  array<string, mixed>  $attributes */
    private function createProductWithVariant(string $sku, array $attributes = []): Product
    {
        $product = Product::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'onec_guid' => (string) Str::uuid(),
            'sku' => $sku,
            'name' => 'Product '.$sku,
            'is_active' => true,
            ...$attributes,
        ]);

        ProductVariant::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'product_id' => $product->id,
            'onec_guid' => null,
            'sku' => $sku,
            'attributes' => [],
            'is_active' => true,
        ]);

        return $product;
    }
}
