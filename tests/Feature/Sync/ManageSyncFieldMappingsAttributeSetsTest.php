<?php

namespace Tests\Feature\Sync;

use App\Enums\SyncConfigurationOperationalState;
use App\Enums\SyncDataDomain;
use App\Enums\SyncSemanticOperation;
use App\Enums\UserRole;
use App\Filament\Pages\Sync\ManageAdobeProductsChannel;
use App\Filament\Pages\Sync\ManageAdobeStructure;
use App\Filament\Pages\Sync\ManageSyncFieldMappings;
use App\Filament\Resources\ConnectorAccountResource\Pages\ViewConnectorSchemaSnapshot;
use App\Models\AdobeProductAttributeLineage;
use App\Models\AdobeProductAttributeSet;
use App\Models\AdobeProductAttributeSetMembership;
use App\Models\ConnectorAccount;
use App\Models\FieldMapping;
use App\Models\FieldOptionMapping;
use App\Models\SyncConfiguration;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Connectors\ConnectorDiscoverySourceResolver;
use App\Services\Sync\FieldMappingMutationService;
use App\Services\Sync\MagentoWorkbenchProductsSyncConfigurationResolver;
use App\Support\Filament\AdminChannelsNavigation;
use App\Support\Workspace\WorkspacePermissions;
use Database\Seeders\ConnectorFoundationSeeder;
use Database\Seeders\WorkspaceRbacPermissionSeeder;
use Database\Seeders\WorkspaceSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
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
            ->assertDontSee('data-testid="product-workbench-section-attributes"', false);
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
            ->assertSee('data-testid="product-workbench-tab-settings"', false);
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
    public function attribute_set_effective_summary_updates_when_set_filter_changes(): void
    {
        [$account, $configuration, $set] = $this->mappingFixture();

        $component = Livewire::actingAs($this->actor)
            ->test(ManageSyncFieldMappings::class, [
                'account' => $account->id,
                'configuration' => $configuration->id,
            ]);

        $component->assertSet('attributeSetEffectiveSummary', null);

        $component->set('setFilter', $set->id);

        $summary = $component->get('attributeSetEffectiveSummary');
        $this->assertNotNull($summary);
        $this->assertSame(__('sync_mappings.attribute_set_effective_summary', [
            'set' => 'Strollers',
            'count' => 1,
        ]), $summary);
    }

    #[Test]
    public function attribute_set_effective_summary_reflects_newly_selected_set_not_initial_query(): void
    {
        $account = $this->createConnectorAccount();
        $configuration = $this->createProductsExportConfiguration($account->id);
        $setA = $this->attributeSet($account, 10, 'Strollers');
        $setB = $this->attributeSet($account, 4, 'Default');
        $this->membership($account, $setA, 'c_strollers_color');
        $this->membership($account, $setB, 'c_default_color');
        $this->publishAuthoritativeSnapshot($account, ['c_strollers_color', 'c_default_color', 'color', 'sku']);
        $binding = $this->productVariantBinding('color');
        $service = app(FieldMappingMutationService::class);
        $service->confirm($account, $configuration->id, $binding->id, 'c_strollers_color', $setA->id);
        $service->confirm($account, $configuration->id, $binding->id, 'c_default_color', $setB->id);

        $component = Livewire::actingAs($this->actor)
            ->withQueryParams(['set' => $setA->id])
            ->test(ManageSyncFieldMappings::class, [
                'account' => $account->id,
                'configuration' => $configuration->id,
            ]);

        $component->assertSet('setFilter', $setA->id);
        $summaryForSetA = $component->get('attributeSetEffectiveSummary');
        $this->assertNotNull($summaryForSetA);

        $component->set('setFilter', $setB->id);

        $summaryForSetB = $component->get('attributeSetEffectiveSummary');
        $this->assertNotNull($summaryForSetB);
        $this->assertStringContainsString('Strollers', (string) $summaryForSetA);
        $this->assertStringContainsString('Default', (string) $summaryForSetB);
        $this->assertStringNotContainsString('Strollers', (string) $summaryForSetB);
    }

    #[Test]
    public function attribute_set_effective_summary_updates_when_card_filter_applied(): void
    {
        [$account, $configuration, $set] = $this->mappingFixture();

        $component = Livewire::actingAs($this->actor)
            ->test(ManageSyncFieldMappings::class, [
                'account' => $account->id,
                'configuration' => $configuration->id,
            ]);

        $component->assertSet('attributeSetEffectiveSummary', null);
        $component->call('applyAttributeSetCardFilter', $set->id);

        $this->assertSame($set->id, $component->get('setFilter'));
        $this->assertStringContainsString('Strollers', (string) $component->get('attributeSetEffectiveSummary'));
    }

    #[Test]
    public function attribute_set_effective_summary_hidden_for_all_and_global_filters(): void
    {
        [$account, $configuration, $set] = $this->mappingFixture();

        $component = Livewire::actingAs($this->actor)
            ->test(ManageSyncFieldMappings::class, [
                'account' => $account->id,
                'configuration' => $configuration->id,
            ])
            ->set('setFilter', $set->id);

        $component->set('setFilter', 'global')->assertSet('attributeSetEffectiveSummary', null);
        $component->set('setFilter', 'all')->assertSet('attributeSetEffectiveSummary', null);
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
            ->assertSee('data-testid="product-workbench-section-attributes"', false)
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

        $colorRows = collect($component->get('displayRows'))
            ->where('field_binding_id', $binding->id)
            ->values();

        $this->assertCount(2, $colorRows);
        $this->assertNotSame($colorRows[0]['scope_label'], $colorRows[1]['scope_label']);
        $component->assertSee('Strollers', false)->assertSee('Default', false);
    }

    #[Test]
    public function workbench_hides_attributes_tab_without_sync_mapping_read_permission(): void
    {
        $account = $this->createConnectorAccount();
        $this->createProductsExportConfiguration($account->id);

        $viewer = $this->createStaffUser(UserRole::Admin);
        $this->grantExactWorkspacePermissions($this->workspace, $viewer, [
            WorkspacePermissions::VIEW_CONNECTOR_ACCOUNTS,
        ]);

        Livewire::actingAs($viewer)
            ->test(ManageAdobeProductsChannel::class, ['account' => $account->id])
            ->assertSet('canAccessWorkbenchAttributes', false);

        Livewire::actingAs($viewer)
            ->test(ManageAdobeStructure::class, ['account' => $account->id])
            ->assertSet('canAccessWorkbenchAttributes', false);
    }

    #[Test]
    public function set_filter_limits_display_rows(): void
    {
        [$account, $configuration, $set] = $this->mappingFixture();
        $setB = $this->attributeSet($account, 4, 'Default');
        $this->membership($account, $setB, 'c_default_color');
        $this->publishAuthoritativeSnapshot($account, ['c_strollers_color', 'c_default_color', 'color', 'sku']);
        $binding = $this->productVariantBinding('color');
        app(FieldMappingMutationService::class)->confirm(
            $account,
            $configuration->id,
            $binding->id,
            'c_default_color',
            $setB->id,
        );

        $component = Livewire::actingAs($this->actor)
            ->test(ManageSyncFieldMappings::class, [
                'account' => $account->id,
                'configuration' => $configuration->id,
            ]);

        $component->set('setFilter', $set->id);
        $scopedRows = $component->get('displayRows');
        $this->assertNotEmpty($scopedRows);
        foreach ($scopedRows as $row) {
            $this->assertSame($set->id, $row['adobe_product_attribute_set_id']);
        }
    }

    #[Test]
    public function change_set_action_moves_row_between_set_and_global(): void
    {
        [$account, $configuration, $set] = $this->mappingFixture();
        $mapping = FieldMapping::withoutWorkspaceScope()
            ->where('sync_configuration_id', $configuration->id)
            ->where('adobe_product_attribute_set_id', $set->id)
            ->firstOrFail();
        $mappingId = $mapping->id;

        Livewire::actingAs($this->actor)
            ->test(ManageSyncFieldMappings::class, [
                'account' => $account->id,
                'configuration' => $configuration->id,
            ])
            ->callAction('changeSet', [
                'to_adobe_product_attribute_set_id' => 'global',
            ], arguments: [
                'fieldBindingId' => $mapping->field_binding_id,
                'externalFieldKey' => $mapping->external_field_key,
                'adobeProductAttributeSetId' => $set->id,
                'optionMappingCount' => 0,
            ]);

        $this->assertDatabaseHas('field_mappings', [
            'id' => $mappingId,
            'adobe_product_attribute_set_id' => null,
        ]);

        Livewire::actingAs($this->actor)
            ->test(ManageSyncFieldMappings::class, [
                'account' => $account->id,
                'configuration' => $configuration->id,
            ])
            ->callAction('changeSet', [
                'to_adobe_product_attribute_set_id' => $set->id,
            ], arguments: [
                'fieldBindingId' => $mapping->field_binding_id,
                'externalFieldKey' => $mapping->external_field_key,
                'adobeProductAttributeSetId' => null,
                'optionMappingCount' => 0,
            ]);

        $this->assertDatabaseHas('field_mappings', [
            'id' => $mappingId,
            'adobe_product_attribute_set_id' => $set->id,
        ]);
    }

    #[Test]
    public function add_mapping_rejects_global_only_key_in_attribute_set_scope(): void
    {
        [$account, $configuration, $set] = $this->mappingFixture();
        $skuBinding = $this->productVariantBinding();
        $this->publishAuthoritativeSnapshot($account, ['c_strollers_color', 'color', 'sku', 'name']);

        Livewire::actingAs($this->actor)
            ->test(ManageSyncFieldMappings::class, [
                'account' => $account->id,
                'configuration' => $configuration->id,
            ])
            ->callAction('addMapping', data: [
                'adobe_product_attribute_set_id' => $set->id,
                'field_binding_id' => $skuBinding->id,
                'external_field_key' => 'sku',
            ]);

        $this->assertDatabaseMissing('field_mappings', [
            'sync_configuration_id' => $configuration->id,
            'field_binding_id' => $skuBinding->id,
            'external_field_key' => 'sku',
            'adobe_product_attribute_set_id' => $set->id,
        ]);
    }

    #[Test]
    public function remove_mapping_action_deletes_row_and_option_values_after_confirmation(): void
    {
        [$account, $configuration, $set] = $this->mappingFixture();
        $mapping = FieldMapping::withoutWorkspaceScope()->where('sync_configuration_id', $configuration->id)->firstOrFail();
        FieldOptionMapping::withoutWorkspaceScope()->create([
            'id' => (string) Str::uuid(),
            'workspace_id' => $account->workspace_id,
            'field_mapping_id' => $mapping->id,
            'internal_option_key' => 'blue',
            'external_option_value' => 'Blue',
        ]);

        Livewire::actingAs($this->actor)
            ->test(ManageSyncFieldMappings::class, [
                'account' => $account->id,
                'configuration' => $configuration->id,
            ])
            ->callAction('removeMapping', arguments: [
                'fieldBindingId' => $mapping->field_binding_id,
                'externalFieldKey' => $mapping->external_field_key,
                'adobeProductAttributeSetId' => $set->id,
                'internalLabel' => 'Color',
                'scopeLabel' => $set->name,
                'optionMappingCount' => 1,
            ]);

        $this->assertDatabaseMissing('field_mappings', ['id' => $mapping->id]);
        $this->assertDatabaseMissing('field_option_mappings', ['field_mapping_id' => $mapping->id]);
    }

    #[Test]
    public function display_row_refresh_query_count_does_not_scale_linearly_with_row_count(): void
    {
        DB::enableQueryLog();

        [$account, $configuration] = $this->manyRowFixture(3);
        $component = Livewire::actingAs($this->actor)
            ->test(ManageSyncFieldMappings::class, [
                'account' => $account->id,
                'configuration' => $configuration->id,
            ]);
        DB::flushQueryLog();
        $component->set('search', 'color');
        $queriesSmall = count(DB::getQueryLog());

        [$accountLarge, $configurationLarge] = $this->manyRowFixture(12);
        $large = Livewire::actingAs($this->actor)
            ->test(ManageSyncFieldMappings::class, [
                'account' => $accountLarge->id,
                'configuration' => $configurationLarge->id,
            ]);
        DB::flushQueryLog();
        $large->set('search', 'color');
        $queriesLarge = count(DB::getQueryLog());

        $this->assertLessThanOrEqual($queriesSmall + 2, $queriesLarge);
    }

    #[Test]
    public function magento_channels_navigation_is_active_on_mappings_route(): void
    {
        $account = $this->createConnectorAccount();
        $configuration = $this->createProductsExportConfiguration($account->id);

        $this->actingAs($this->actor)
            ->get(ManageSyncFieldMappings::getUrl([
                'account' => $account->id,
                'configuration' => $configuration->id,
            ]))
            ->assertOk();

        $item = collect(AdminChannelsNavigation::items())
            ->first(fn ($navigationItem): bool => str_contains((string) $navigationItem->getUrl(), (string) $account->id));

        $this->assertNotNull($item);
        $this->assertTrue($item->isActive());
    }

    /**
     * @return array{0: ConnectorAccount, 1: SyncConfiguration}
     */
    private function manyRowFixture(int $mappingCount): array
    {
        $account = $this->createConnectorAccount();
        $configuration = $this->createProductsExportConfiguration($account->id);
        $binding = $this->productVariantBinding('color');
        $keys = [];

        for ($i = 0; $i < $mappingCount; $i++) {
            $externalKey = 'c_color_'.$i;
            $keys[] = $externalKey;
        }

        $this->publishAuthoritativeSnapshot($account, $keys);

        for ($i = 0; $i < $mappingCount; $i++) {
            $set = $this->attributeSet($account, 100 + $i, 'Set '.$i);
            $externalKey = 'c_color_'.$i;
            $this->membership($account, $set, $externalKey);
            app(FieldMappingMutationService::class)->confirm(
                $account,
                $configuration->id,
                $binding->id,
                $externalKey,
                $set->id,
            );
        }

        return [$account, $configuration];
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
