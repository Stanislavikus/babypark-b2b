<?php

namespace Tests\Feature\Connectors;

use App\Enums\ConnectorSchemaFieldDisposition;
use App\Enums\SyncConfigurationOperationalState;
use App\Enums\SyncDataDomain;
use App\Enums\SyncSemanticOperation;
use App\Enums\UserRole;
use App\Filament\Pages\Sync\ManageSyncFieldMappings;
use App\Models\AdobeProductAttributeLineage;
use App\Models\AdobeProductAttributeOptionLineage;
use App\Models\AdobeProductAttributeSet;
use App\Models\AdobeProductAttributeSetMembership;
use App\Models\ConnectorAccount;
use App\Models\ConnectorSchemaFieldClassification;
use App\Models\ConnectorSchemaSnapshot;
use App\Models\ConnectorSchemaSnapshotField;
use App\Models\FieldBinding;
use App\Models\FieldDefinition;
use App\Models\FieldMapping;
use App\Models\ProductType;
use App\Models\SyncConfiguration;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Connectors\AdobeProductAttributeSetFieldMaterializer;
use App\Services\Connectors\ConnectorDiscoverySourceResolver;
use App\Services\Sync\FieldMappingMutationService;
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
use Tests\Concerns\InteractsWithFieldMappingFixtures;
use Tests\Concerns\InteractsWithWorkspaceRbac;
use Tests\TestCase;

final class AdobeProductAttributeSetFieldMaterializerTest extends TestCase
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
        $this->configureAdobeProductsExportSyncSupportProfile([[SyncDataDomain::Products, SyncSemanticOperation::Export]]);

        $this->workspace = $this->defaultWorkspace();
        $this->actor = $this->createStaffUser(UserRole::Admin);
        $this->grantExactWorkspacePermissions($this->workspace, $this->actor, [
            WorkspacePermissions::VIEW_SYNC_MAPPINGS,
            WorkspacePermissions::MANAGE_SYNC_MAPPINGS,
            WorkspacePermissions::VIEW_CONNECTOR_ACCOUNTS,
        ]);

        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    #[Test]
    public function materializes_set_fields_mappings_product_type_and_idempotent_second_run(): void
    {
        [$account, $configuration, $set] = $this->fixtureSetWithCustomAttribute(
            externalKey: 'c_strollers_weight',
            required: true,
            frontendInput: 'weight',
        );

        $materializer = app(AdobeProductAttributeSetFieldMaterializer::class);
        $first = $materializer->materialize($account, $configuration, $set->id);
        $second = $materializer->materialize($account, $configuration, $set->id);

        $this->assertSame(1, $first->definitionsCreated);
        $this->assertSame(0, $second->definitionsCreated);
        $this->assertDatabaseHas('field_definitions', [
            'workspace_id' => $account->workspace_id,
            'code' => 'mg_c_strollers_weight',
        ]);

        $this->assertDatabaseHas('field_mappings', [
            'sync_configuration_id' => $configuration->id,
            'external_field_key' => 'c_strollers_weight',
            'adobe_product_attribute_set_id' => $set->id,
        ]);

        $productType = ProductType::withoutWorkspaceScope()
            ->where('workspace_id', $account->workspace_id)
            ->where('code', 'mg_type_strollers')
            ->first();
        $this->assertNotNull($productType);

        $binding = FieldBinding::withoutWorkspaceScope()
            ->whereHas('fieldDefinition', fn ($query) => $query->where('code', 'mg_c_strollers_weight'))
            ->firstOrFail();

        $this->assertDatabaseHas('product_type_field_placements', [
            'product_type_id' => $productType->id,
            'field_binding_id' => $binding->id,
            'required_for_completeness' => true,
        ]);
    }

    #[Test]
    public function the_shipping_weight_gets_no_second_field(): void
    {
        [$account, $configuration, $set] = $this->fixtureSetWithCustomAttribute(externalKey: 'weight', required: false, frontendInput: 'weight');

        $result = app(AdobeProductAttributeSetFieldMaterializer::class)->materialize($account, $configuration, $set->id);

        $this->assertSame(0, $result->definitionsCreated);
        $this->assertDatabaseMissing('field_mappings', ['external_field_key' => 'weight']);
    }

    #[Test]
    public function skipped_system_attributes_and_preserved_manual_label(): void
    {
        [$account, $configuration, $set] = $this->fixtureSetWithCustomAttribute(
            externalKey: 'c_strollers_weight',
            required: false,
            frontendInput: 'weight',
        );
        $this->membership($account, $set, 'visibility');

        $materializer = app(AdobeProductAttributeSetFieldMaterializer::class);
        $materializer->materialize($account, $configuration, $set->id);

        $definition = FieldDefinition::withoutWorkspaceScope()
            ->where('workspace_id', $account->workspace_id)
            ->where('code', 'mg_c_strollers_weight')
            ->firstOrFail();
        $definition->localized_labels = ['uk' => 'Ручна назва'];
        $definition->save();

        $materializer->materialize($account, $configuration, $set->id);

        $this->assertSame('Ручна назва', $definition->fresh()->localized_labels['uk']);
        $this->assertDatabaseMissing('field_definitions', [
            'workspace_id' => $account->workspace_id,
            'code' => 'mg_visibility',
        ]);
    }

    #[Test]
    public function two_sets_can_map_same_color_binding_without_conflict(): void
    {
        $account = $this->createConnectorAccount();
        $configuration = $this->exportConfiguration($account);
        $setA = $this->attributeSet($account, 10, 'Strollers');
        $setB = $this->attributeSet($account, 11, 'Furniture');
        $this->membershipsForSameAttributeKey($account, [$setA, $setB], 'c_color');
        $this->snapshotWithClassification($account, 'c_color', frontendInput: 'select', required: false);

        app(FieldMappingMutationService::class)->confirm(
            $account,
            $configuration->id,
            $this->productVariantBinding('color')->id,
            'c_color',
            $setA->id,
        );

        $materializer = app(AdobeProductAttributeSetFieldMaterializer::class);
        $result = $materializer->materialize($account, $configuration, $setB->id);
        $this->assertSame(1, $result->mappingsCreated);

        $this->assertSame(2, FieldMapping::withoutWorkspaceScope()
            ->where('sync_configuration_id', $configuration->id)
            ->where('field_binding_id', $this->productVariantBinding('color')->id)
            ->count());
    }

    #[Test]
    public function attributes_page_exposes_materialize_action_for_magento_set(): void
    {
        [$account, $configuration, $set] = $this->fixtureSetWithCustomAttribute('c_strollers_brake', true, 'select');

        Livewire::actingAs($this->actor)
            ->test(ManageSyncFieldMappings::class, [
                'account' => $account->id,
                'configuration' => $configuration->id,
            ])
            ->assertSee('data-testid="sync-mappings-magento-set-materialize"', false)
            ->callAction('materializeSetFields', arguments: ['setId' => $set->id])
            ->assertNotified();

        $this->assertDatabaseHas('field_definitions', [
            'workspace_id' => $account->workspace_id,
            'code' => 'mg_c_strollers_brake',
        ]);
    }

    /**
     * @return array{0:ConnectorAccount,1:SyncConfiguration,2:AdobeProductAttributeSet}
     */
    private function fixtureSetWithCustomAttribute(string $externalKey, bool $required, string $frontendInput): array
    {
        $account = $this->createConnectorAccount();
        $configuration = $this->exportConfiguration($account);
        $set = $this->attributeSet($account, 10, 'Strollers');
        $this->membership($account, $set, $externalKey);
        $this->snapshotWithClassification($account, $externalKey, $frontendInput, $required);

        return [$account, $configuration, $set];
    }

    private function exportConfiguration(ConnectorAccount $account): SyncConfiguration
    {
        return SyncConfiguration::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'connector_account_id' => $account->id,
            'data_domain' => SyncDataDomain::Products,
            'external_context' => [],
            'enabled_operations' => [SyncSemanticOperation::Export->value],
            'operational_state' => SyncConfigurationOperationalState::Enabled,
            'configuration_revision' => 'materializer-revision-'.Str::random(4),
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

    private function membership(ConnectorAccount $account, AdobeProductAttributeSet $set, string $externalKey): void
    {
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

    /**
     * @param  list<AdobeProductAttributeSet>  $sets
     */
    private function membershipsForSameAttributeKey(ConnectorAccount $account, array $sets, string $externalKey): void
    {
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

    private function snapshotWithClassification(
        ConnectorAccount $account,
        string $externalKey,
        string $frontendInput,
        bool $required,
    ): ConnectorSchemaSnapshot {
        $snapshot = $this->publishAuthoritativeSnapshot($account, [$externalKey, 'name', 'sku', 'visibility']);
        $field = ConnectorSchemaSnapshotField::withoutWorkspaceScope()
            ->where('snapshot_id', $snapshot->id)
            ->where('external_field_key', $externalKey)
            ->firstOrFail();

        $field->forceFill([
            'external_label' => 'Тестовий атрибут',
            'normalized_data_type' => $frontendInput === 'select' ? 'select' : 'decimal',
            'is_required' => $required,
            'normalized_payload' => (object) [
                'provider_metadata' => (object) [
                    'frontend_input' => $frontendInput,
                    'backend_type' => $frontendInput === 'weight' ? 'decimal' : 'varchar',
                    'frontend_labels' => [['store_id' => 0, 'label' => 'Українська підпись']],
                ],
            ],
        ])->save();

        $source = app(ConnectorDiscoverySourceResolver::class)->resolve($account);
        ConnectorSchemaFieldClassification::withoutWorkspaceScope()->create([
            'id' => (string) Str::uuid(),
            'workspace_id' => $account->workspace_id,
            'connector_account_id' => $account->id,
            'connector_schema_source_id' => $source->id,
            'external_field_key' => $externalKey,
            'latest_snapshot_field_id' => $field->id,
            'disposition' => ConnectorSchemaFieldDisposition::WorkspaceCustom,
            'behavior_class' => 'test.attribute',
            'behavior_signature' => ['provider' => 'adobe_commerce'],
            'mapping_strategy' => 'stage2_set_materialization',
            'classifier_version' => 'test.v1',
            'reason_code' => 'test_fixture',
            'classified_canonical_hash' => $field->canonical_hash,
            'computed_at' => now(),
        ]);

        if ($frontendInput === 'select') {
            $lineage = AdobeProductAttributeLineage::withoutWorkspaceScope()
                ->where('last_external_field_key', $externalKey)
                ->firstOrFail();
            AdobeProductAttributeOptionLineage::withoutWorkspaceScope()->create([
                'workspace_id' => $account->workspace_id,
                'connector_account_id' => $account->id,
                'connector_schema_source_id' => $source->id,
                'adobe_product_attribute_lineage_id' => $lineage->id,
                'provider_option_id' => '10',
                'default_label' => 'Опція',
                'labels_by_store' => [],
                'first_seen_at' => now(),
                'last_seen_at' => now(),
            ]);
        }

        return $snapshot;
    }
}
