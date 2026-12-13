<?php

namespace Tests\Feature\Sync;

use App\Enums\SyncConfigurationOperationalState;
use App\Enums\SyncDataDomain;
use App\Enums\SyncSemanticOperation;
use App\Enums\UserRole;
use App\Filament\Pages\Sync\ManageSyncFieldMappings;
use App\Models\AdobeProductAttributeLineage;
use App\Models\AdobeProductAttributeSet;
use App\Models\AdobeProductAttributeSetMembership;
use App\Models\ConnectorAccount;
use App\Models\FieldBinding;
use App\Models\SyncConfiguration;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Connectors\ConnectorDiscoverySourceResolver;
use App\Services\Sync\FieldMappingMutationService;
use App\Support\Workspace\WorkspacePermissions;
use Database\Seeders\ConnectorFoundationSeeder;
use Database\Seeders\WorkspaceRbacPermissionSeeder;
use Database\Seeders\WorkspaceSeeder;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\ConfiguresSyncSupportProfiles;
use Tests\Concerns\CreatesConnectorAccountFixtures;
use Tests\Concerns\InteractsWithFieldMappingFixtures;
use Tests\Concerns\InteractsWithWorkspaceRbac;
use Tests\TestCase;

class ManageSyncFieldMappingsAddMappingModalTest extends TestCase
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
    public function add_mapping_modal_global_scope_filters_already_mapped_catalog_fields(): void
    {
        [$account, $configuration, $nameBinding, $colorBinding] = $this->modalFixture();
        $service = app(FieldMappingMutationService::class);
        $service->confirm($account, $configuration->id, $nameBinding->id, 'name');

        $component = Livewire::actingAs($this->actor)
            ->test(ManageSyncFieldMappings::class, [
                'account' => $account->id,
                'configuration' => $configuration->id,
            ]);

        $component->mountAction('addMapping');
        $component->setActionData(['adobe_product_attribute_set_id' => 'global']);

        $bindingOptions = $this->mountedActionSelectOptionKeys($component, 'field_binding_id');

        $this->assertNotContains($nameBinding->id, $bindingOptions);
        $this->assertContains($colorBinding->id, $bindingOptions);
    }

    #[Test]
    public function add_mapping_modal_set_scope_keeps_globally_mapped_field_but_hides_set_mapped_field(): void
    {
        [$account, $configuration, $nameBinding, $colorBinding, $set] = $this->modalFixtureWithSet();
        $service = app(FieldMappingMutationService::class);
        $service->confirm($account, $configuration->id, $nameBinding->id, 'name');
        $service->confirm($account, $configuration->id, $colorBinding->id, 'c_set_color', $set->id);

        $component = Livewire::actingAs($this->actor)
            ->test(ManageSyncFieldMappings::class, [
                'account' => $account->id,
                'configuration' => $configuration->id,
            ]);

        $component->mountAction('addMapping');
        $component->setActionData(['adobe_product_attribute_set_id' => $set->id]);

        $bindingOptions = $this->mountedActionSelectOptionKeys($component, 'field_binding_id');

        $this->assertContains($nameBinding->id, $bindingOptions);
        $this->assertNotContains($colorBinding->id, $bindingOptions);
    }

    #[Test]
    public function add_mapping_modal_set_scope_excludes_global_only_platform_fields(): void
    {
        [$account, $configuration,,, $set] = $this->modalFixtureWithSet();

        $component = Livewire::actingAs($this->actor)
            ->test(ManageSyncFieldMappings::class, [
                'account' => $account->id,
                'configuration' => $configuration->id,
            ]);

        $component->mountAction('addMapping');
        $component->setActionData(['adobe_product_attribute_set_id' => $set->id]);

        $platformOptions = $this->mountedActionSelectOptionKeys($component, 'external_field_key');

        $this->assertContains('c_set_color', $platformOptions);
        $this->assertNotContains('sku', $platformOptions);
        $this->assertNotContains('name', $platformOptions);
    }

    #[Test]
    public function add_mapping_modal_global_scope_lists_all_platform_fields(): void
    {
        [$account, $configuration] = $this->modalFixture();

        $component = Livewire::actingAs($this->actor)
            ->test(ManageSyncFieldMappings::class, [
                'account' => $account->id,
                'configuration' => $configuration->id,
            ]);

        $component->mountAction('addMapping');
        $component->setActionData(['adobe_product_attribute_set_id' => 'global']);

        $platformOptions = $this->mountedActionSelectOptionKeys($component, 'external_field_key');

        $this->assertContains('sku', $platformOptions);
        $this->assertContains('name', $platformOptions);
    }

    #[Test]
    public function add_mapping_modal_resets_field_and_platform_when_attribute_set_changes(): void
    {
        [$account, $configuration, $nameBinding,, $set] = $this->modalFixtureWithSet();

        $component = Livewire::actingAs($this->actor)
            ->test(ManageSyncFieldMappings::class, [
                'account' => $account->id,
                'configuration' => $configuration->id,
            ]);

        $component->mountAction('addMapping');
        $component->setActionData([
            'adobe_product_attribute_set_id' => $set->id,
            'field_binding_id' => $nameBinding->id,
            'external_field_key' => 'c_set_color',
        ]);

        $component->assertActionDataSet([
            'adobe_product_attribute_set_id' => $set->id,
            'field_binding_id' => $nameBinding->id,
            'external_field_key' => 'c_set_color',
        ]);

        $component->fillForm([
            'adobe_product_attribute_set_id' => 'global',
        ]);

        $component->assertActionDataSet([
            'adobe_product_attribute_set_id' => 'global',
            'field_binding_id' => null,
            'external_field_key' => null,
        ]);
    }

    /**
     * @return list<string|int>
     */
    private function mountedActionSelectOptionKeys(Testable $component, string $fieldName): array
    {
        $component->assertSchemaComponentExists($fieldName);

        $schemaName = $component->instance()->getMountedActionSchemaName();
        $select = $component->instance()->{$schemaName}->getFlatComponents(withHidden: true)[$fieldName] ?? null;

        $this->assertInstanceOf(Select::class, $select);

        return array_keys($select->getOptions());
    }

    /**
     * @return array{0: ConnectorAccount, 1: SyncConfiguration, 2: FieldBinding, 3: FieldBinding}
     */
    private function modalFixture(): array
    {
        $account = $this->createConnectorAccount();
        $configuration = $this->createProductsExportConfiguration($account->id);
        $this->publishAuthoritativeSnapshot($account, ['name', 'color', 'sku', 'c_set_color']);

        return [
            $account,
            $configuration,
            $this->productBinding('name'),
            $this->productVariantBinding('color'),
        ];
    }

    /**
     * @return array{0: ConnectorAccount, 1: SyncConfiguration, 2: FieldBinding, 3: FieldBinding, 4: AdobeProductAttributeSet}
     */
    private function modalFixtureWithSet(): array
    {
        [$account, $configuration, $nameBinding, $colorBinding] = $this->modalFixture();
        $set = $this->attributeSet($account, 10, 'Modal set');
        $this->membership($account, $set, 'c_set_color');

        return [$account, $configuration, $nameBinding, $colorBinding, $set];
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
            'configuration_revision' => 'seed-channel-revision-modal',
        ]);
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
