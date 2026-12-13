<?php

namespace Tests\Feature\Sync;

use App\Enums\SyncConfigurationOperationalState;
use App\Enums\SyncDataDomain;
use App\Enums\SyncSemanticOperation;
use App\Enums\UserRole;
use App\Filament\Pages\Sync\ManageAdobeProductsChannel;
use App\Filament\Pages\Sync\ManageSyncFieldMappings;
use App\Filament\Resources\ConnectorAccountResource\Pages\ViewConnectorSchemaSnapshot;
use App\Models\AdobeProductAttributeLineage;
use App\Models\AdobeProductAttributeSet;
use App\Models\AdobeProductAttributeSetMembership;
use App\Models\ConnectorAccount;
use App\Models\SyncConfiguration;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Connectors\ConnectorDiscoverySourceResolver;
use App\Services\Sync\FieldMappingMutationService;
use App\Services\Sync\MagentoWorkbenchProductsSyncConfigurationResolver;
use App\Support\Workspace\WorkspacePermissions;
use Database\Seeders\ConnectorFoundationSeeder;
use Database\Seeders\WorkspaceRbacPermissionSeeder;
use Database\Seeders\WorkspaceSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\ConfiguresSyncSupportProfiles;
use Tests\Concerns\CreatesConnectorAccountFixtures;
use Tests\Concerns\InteractsWithFieldMappingFixtures;
use Tests\Concerns\InteractsWithWorkspaceRbac;
use Tests\TestCase;

class ManageSyncFieldMappingsAttributeSetsTest extends TestCase
{
    use ConfiguresSyncSupportProfiles;
    use CreatesConnectorAccountFixtures;
    use InteractsWithFieldMappingFixtures;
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
        $this->seedFieldDefinitions();
        $this->configureAdobeProductsExportSyncSupportProfile([
            [SyncDataDomain::Products, SyncSemanticOperation::Export],
        ]);

        $this->workspace = $this->defaultWorkspace();
        $this->actor = $this->createStaffUser(UserRole::Admin);
        $this->grantExactWorkspacePermissions($this->workspace, $this->actor, [
            WorkspacePermissions::VIEW_SYNC_MAPPINGS,
            WorkspacePermissions::MANAGE_SYNC_MAPPINGS,
            WorkspacePermissions::VIEW_CONNECTOR_ACCOUNTS,
            WorkspacePermissions::MANAGE_SYNC_CONFIGURATIONS,
        ]);

        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    #[Test]
    public function workbench_hides_attributes_tab_when_no_products_configuration(): void
    {
        $account = $this->createConnectorAccount();

        Livewire::actingAs($this->actor)
            ->test(ManageAdobeProductsChannel::class, ['account' => $account->id])
            ->assertSet('canAccessWorkbenchAttributes', false)
            ->assertDontSee('data-testid="product-workbench-tab-attributes"', false);
    }

    #[Test]
    public function workbench_shows_attributes_tab_when_exactly_one_products_configuration_exists(): void
    {
        $account = $this->createConnectorAccount();
        $configuration = $this->createProductsExportConfiguration($account->id);

        $url = ManageSyncFieldMappings::getUrl([
            'account' => $account->id,
            'configuration' => $configuration->id,
        ]);

        Livewire::actingAs($this->actor)
            ->test(ManageAdobeProductsChannel::class, ['account' => $account->id])
            ->assertSet('canAccessWorkbenchAttributes', true)
            ->assertSet('workbenchAttributesUrl', $url)
            ->assertSee('data-testid="product-workbench-tab-attributes"', false);
    }

    #[Test]
    public function workbench_hides_attributes_tab_when_multiple_products_configurations_exist(): void
    {
        $account = $this->createConnectorAccount();
        $this->createProductsExportConfiguration($account->id);
        SyncConfiguration::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'connector_account_id' => $account->id,
            'data_domain' => SyncDataDomain::Products,
            'external_context' => ['channel' => 'second'],
            'enabled_operations' => [SyncSemanticOperation::Export->value],
            'operational_state' => SyncConfigurationOperationalState::Enabled,
            'configuration_revision' => 'seed-channel-revision-2',
        ]);

        $this->assertNull(app(MagentoWorkbenchProductsSyncConfigurationResolver::class)
            ->resolveOptionalConfigurationId($account->fresh()));

        Livewire::actingAs($this->actor)
            ->test(ManageAdobeProductsChannel::class, ['account' => $account->id])
            ->assertSet('canAccessWorkbenchAttributes', false);
    }

    #[Test]
    public function field_mappings_page_renders_scoped_rows_and_set_filter(): void
    {
        [$account, $configuration, $set] = $this->mappingFixture();

        Livewire::actingAs($this->actor)
            ->test(ManageSyncFieldMappings::class, [
                'account' => $account->id,
                'configuration' => $configuration->id,
            ])
            ->assertSet('showMagentoWorkbenchShell', true)
            ->assertSee('data-testid="product-workbench-tab-attributes"', false)
            ->assertSee('data-testid="sync-mappings-set-filter"', false)
            ->set('setFilter', $set->id)
            ->assertSee('data-testid="sync-mapping-row"', false);
    }

    #[Test]
    public function two_mappings_for_same_field_in_different_sets_render_as_two_rows(): void
    {
        $account = $this->createConnectorAccount();
        $configuration = $this->createProductsExportConfiguration($account->id);
        $setA = $this->attributeSet($account, 10, 'Strollers');
        $setB = $this->attributeSet($account, 4, 'Default');
        $this->membership($account, $setA, 'c_strollers_color');
        $this->membership($account, $setB, 'c_default_color');
        $this->publishAuthoritativeSnapshot($account, ['c_strollers_color', 'c_default_color', 'color']);
        $binding = $this->productVariantBinding('color');
        $service = app(FieldMappingMutationService::class);
        $service->confirm($account, $configuration->id, $binding->id, 'c_strollers_color', $setA->id);
        $service->confirm($account, $configuration->id, $binding->id, 'c_default_color', $setB->id);

        $component = Livewire::actingAs($this->actor)
            ->test(ManageSyncFieldMappings::class, [
                'account' => $account->id,
                'configuration' => $configuration->id,
            ]);

        $this->assertGreaterThanOrEqual(2, count($component->get('displayRows')));
        $component->assertSee('Strollers', false)->assertSee('Default', false);
    }

    #[Test]
    public function schema_snapshot_mapped_summary_counts_distinct_external_keys_across_sets(): void
    {
        $account = $this->createConnectorAccount();
        $configuration = $this->createProductsExportConfiguration($account->id);
        $setA = $this->attributeSet($account, 10, 'Strollers');
        $setB = $this->attributeSet($account, 11, 'Furniture');
        $this->membershipsForSameAttributeKey($account, [$setA, $setB], 'shared_color');
        $snapshot = $this->publishAuthoritativeSnapshot($account, ['shared_color', 'sku']);
        $binding = $this->productVariantBinding('color');
        $service = app(FieldMappingMutationService::class);
        $service->confirm($account, $configuration->id, $binding->id, 'shared_color', $setA->id);
        $service->confirm($account, $configuration->id, $binding->id, 'shared_color', $setB->id);

        $component = Livewire::actingAs($this->actor)
            ->withQueryParams(['configuration' => $configuration->id])
            ->test(ViewConnectorSchemaSnapshot::class, [
                'record' => $account->id,
                'snapshot' => $snapshot->id,
            ]);

        $mapped = collect($component->get('classificationSummary'))->firstWhere('code', 'mapped');

        $this->assertNotNull($mapped);
        $this->assertSame(1, $mapped['count']);
    }

    #[Test]
    public function add_mapping_action_creates_set_scoped_row(): void
    {
        [$account, $configuration, $set] = $this->mappingFixture();
        $binding = $this->productVariantBinding('color');

        Livewire::actingAs($this->actor)
            ->test(ManageSyncFieldMappings::class, [
                'account' => $account->id,
                'configuration' => $configuration->id,
            ])
            ->callAction('addMapping', data: [
                'field_binding_id' => $binding->id,
                'external_field_key' => 'c_strollers_color',
                'adobe_product_attribute_set_id' => $set->id,
            ]);

        $this->assertDatabaseHas('field_mappings', [
            'sync_configuration_id' => $configuration->id,
            'field_binding_id' => $binding->id,
            'external_field_key' => 'c_strollers_color',
            'adobe_product_attribute_set_id' => $set->id,
        ]);
    }

    /**
     * @return array{0: ConnectorAccount, 1: SyncConfiguration, 2: AdobeProductAttributeSet}
     */
    private function mappingFixture(): array
    {
        $account = $this->createConnectorAccount();
        $configuration = $this->createProductsExportConfiguration($account->id);
        $set = $this->attributeSet($account, 10, 'Strollers');
        $this->membership($account, $set, 'c_strollers_color');
        $this->publishAuthoritativeSnapshot($account, ['c_strollers_color', 'color', 'sku']);

        app(FieldMappingMutationService::class)->confirm(
            $account,
            $configuration->id,
            $this->productVariantBinding('color')->id,
            'c_strollers_color',
            $set->id,
        );

        return [$account, $configuration, $set];
    }

    private function attributeSet(ConnectorAccount $account, int $providerId, string $name): AdobeProductAttributeSet
    {
        $source = app(ConnectorDiscoverySourceResolver::class)->resolve($account);

        return AdobeProductAttributeSet::withoutWorkspaceScope()->create([
            'workspace_id' => $account->workspace_id,
            'connector_account_id' => $account->id,
            'connector_schema_source_id' => $source->id,
            'provider_attribute_set_id' => $providerId,
            'name' => $name,
            'first_seen_at' => now(),
            'last_seen_at' => now(),
        ]);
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

    /**
     * @param  list<AdobeProductAttributeSet>  $sets
     */
    private function membershipsForSameAttributeKey(
        ConnectorAccount $account,
        array $sets,
        string $externalKey,
    ): void {
        $source = app(ConnectorDiscoverySourceResolver::class)->resolve($account);
        $lineage = AdobeProductAttributeLineage::withoutWorkspaceScope()->create([
            'workspace_id' => $account->workspace_id,
            'connector_account_id' => $account->id,
            'connector_schema_source_id' => $source->id,
            'provider_attribute_id' => abs(crc32($externalKey)),
            'last_external_field_key' => $externalKey,
            'first_seen_at' => now(),
            'last_seen_at' => now(),
        ]);

        foreach ($sets as $set) {
            AdobeProductAttributeSetMembership::withoutWorkspaceScope()->create([
                'workspace_id' => $account->workspace_id,
                'connector_account_id' => $account->id,
                'connector_schema_source_id' => $source->id,
                'adobe_product_attribute_lineage_id' => $lineage->id,
                'adobe_product_attribute_set_id' => $set->id,
                'first_seen_at' => now(),
                'last_seen_at' => now(),
            ]);
        }
    }

    private function membership(
        ConnectorAccount $account,
        AdobeProductAttributeSet $set,
        string $externalKey,
    ): void {
        $source = app(ConnectorDiscoverySourceResolver::class)->resolve($account);
        $lineage = AdobeProductAttributeLineage::withoutWorkspaceScope()->create([
            'workspace_id' => $account->workspace_id,
            'connector_account_id' => $account->id,
            'connector_schema_source_id' => $source->id,
            'provider_attribute_id' => abs(crc32($externalKey)),
            'last_external_field_key' => $externalKey,
            'first_seen_at' => now(),
            'last_seen_at' => now(),
        ]);

        AdobeProductAttributeSetMembership::withoutWorkspaceScope()->create([
            'workspace_id' => $account->workspace_id,
            'connector_account_id' => $account->id,
            'connector_schema_source_id' => $source->id,
            'adobe_product_attribute_lineage_id' => $lineage->id,
            'adobe_product_attribute_set_id' => $set->id,
            'first_seen_at' => now(),
            'last_seen_at' => now(),
        ]);
    }
}
