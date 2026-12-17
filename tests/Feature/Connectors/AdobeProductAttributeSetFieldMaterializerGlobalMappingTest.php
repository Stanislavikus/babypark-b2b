<?php

namespace Tests\Feature\Connectors;

use App\Enums\AttributeDataType;
use App\Enums\AttributeScope;
use App\Enums\AttributeStatus;
use App\Enums\AttributeStorageType;
use App\Enums\ConnectorSchemaFieldDisposition;
use App\Enums\FieldObjectType;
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

final class AdobeProductAttributeSetFieldMaterializerGlobalMappingTest extends TestCase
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
    public function materialization_succeeds_with_global_mappings_without_set_scoped_canonical_duplicates(): void
    {
        [$account, $configuration, $set] = $this->standLikeFixture();

        $result = app(AdobeProductAttributeSetFieldMaterializer::class)->materialize($account, $configuration, $set->id);

        $this->assertSame(3, $result->definitionsCreated);
        $this->assertSame(1, $result->skipReasonCounts['global_mapping_exists'] ?? 0);
        $this->assertSame(3, $result->skipReasonCounts['system_or_reserved'] ?? 0);

        foreach (['name', 'description', 'sku', 'status'] as $externalKey) {
            $this->assertDatabaseMissing('field_mappings', [
                'sync_configuration_id' => $configuration->id,
                'external_field_key' => $externalKey,
                'adobe_product_attribute_set_id' => $set->id,
            ]);
        }

        $this->assertSame(4, FieldMapping::withoutWorkspaceScope()
            ->where('sync_configuration_id', $configuration->id)
            ->whereNull('adobe_product_attribute_set_id')
            ->count());

        $this->assertDatabaseHas('field_definitions', [
            'workspace_id' => $account->workspace_id,
            'code' => 'mg_c_custom_text',
        ]);
    }

    #[Test]
    public function dry_run_counters_match_persisted_materialization(): void
    {
        [$account, $configuration, $set] = $this->standLikeFixture();
        $materializer = app(AdobeProductAttributeSetFieldMaterializer::class);

        $dry = $materializer->materialize($account, $configuration, $set->id, dryRun: true);
        $persisted = $materializer->materialize($account, $configuration, $set->id, dryRun: false);

        $this->assertSame($dry->definitionsCreated, $persisted->definitionsCreated);
        $this->assertSame($dry->bindingsCreated, $persisted->bindingsCreated);
        $this->assertSame($dry->mappingsCreated, $persisted->mappingsCreated);
        $this->assertSame($dry->optionMappingsCreated, $persisted->optionMappingsCreated);
        $this->assertSame($dry->skipped, $persisted->skipped);
        $this->assertSame($dry->skipReasonCounts, $persisted->skipReasonCounts);
    }

    #[Test]
    public function repeated_materialization_is_idempotent(): void
    {
        [$account, $configuration, $set] = $this->standLikeFixture();
        $materializer = app(AdobeProductAttributeSetFieldMaterializer::class);

        $materializer->materialize($account, $configuration, $set->id);
        $second = $materializer->materialize($account, $configuration, $set->id);

        $this->assertSame(0, $second->definitionsCreated);
        $this->assertSame(0, $second->mappingsCreated);
    }

    #[Test]
    public function mapping_conflict_on_one_attribute_does_not_block_other_mappings(): void
    {
        [$account, $configuration, $set] = $this->standLikeFixture();

        $stealerBinding = $this->createStealerBinding($account);
        app(FieldMappingMutationService::class)->confirm(
            $account,
            $configuration->id,
            $stealerBinding->id,
            'c_custom_text',
            $set->id,
        );

        $result = app(AdobeProductAttributeSetFieldMaterializer::class)->materialize($account, $configuration, $set->id);

        $this->assertSame(1, $result->skipReasonCounts['mapping_conflict'] ?? 0);

        $this->assertDatabaseHas('field_mappings', [
            'sync_configuration_id' => $configuration->id,
            'external_field_key' => 'c_custom_decimal',
            'adobe_product_attribute_set_id' => $set->id,
        ]);

        $this->assertSame(
            1,
            FieldMapping::withoutWorkspaceScope()
                ->where('sync_configuration_id', $configuration->id)
                ->where('external_field_key', 'c_custom_text')
                ->where('adobe_product_attribute_set_id', $set->id)
                ->count(),
        );
    }

    #[Test]
    public function livewire_materialize_action_succeeds_with_global_mappings_fixture(): void
    {
        [$account, $configuration, $set] = $this->standLikeFixture();

        Livewire::actingAs($this->actor)
            ->test(ManageSyncFieldMappings::class, [
                'account' => $account->id,
                'configuration' => $configuration->id,
            ])
            ->callAction('materializeSetFields', arguments: ['setId' => $set->id])
            ->assertNotified();

        $this->assertDatabaseHas('field_definitions', [
            'workspace_id' => $account->workspace_id,
            'code' => 'mg_c_custom_text',
        ]);
    }

    /**
     * @return array{0:ConnectorAccount,1:SyncConfiguration,2:AdobeProductAttributeSet}
     */
    private function standLikeFixture(): array
    {
        $account = $this->createConnectorAccount();
        $configuration = SyncConfiguration::withoutWorkspaceScope()->create([
            'workspace_id' => $account->workspace_id,
            'connector_account_id' => $account->id,
            'data_domain' => SyncDataDomain::Products,
            'external_context' => [],
            'enabled_operations' => [SyncSemanticOperation::Export->value],
            'operational_state' => SyncConfigurationOperationalState::Enabled,
            'configuration_revision' => 'global-mapping-fixture-'.Str::random(4),
        ]);

        $source = app(ConnectorDiscoverySourceResolver::class)->resolve($account);
        $set = AdobeProductAttributeSet::withoutWorkspaceScope()->create([
            'workspace_id' => $account->workspace_id,
            'connector_account_id' => $account->id,
            'connector_schema_source_id' => $source->id,
            'provider_attribute_set_id' => 77,
            'name' => 'Attribute Set - Strollers',
            'first_seen_at' => now(),
            'last_seen_at' => now(),
        ]);

        $externalKeys = [
            'name',
            'description',
            'sku',
            'status',
            'c_custom_text',
            'c_custom_select',
            'c_custom_decimal',
            'c_bad_widget',
        ];

        $snapshot = $this->publishAuthoritativeSnapshot($account, $externalKeys);

        foreach ($externalKeys as $externalKey) {
            $this->membership($account, $set, $externalKey, providerId: abs(crc32($externalKey)));
            $this->classifyAttribute($account, $snapshot, $externalKey, match ($externalKey) {
                'c_custom_select' => ['frontend_input' => 'select', 'backend_type' => 'int'],
                'c_custom_decimal' => ['frontend_input' => 'weight', 'backend_type' => 'decimal'],
                'c_bad_widget' => ['frontend_input' => 'media_image', 'backend_type' => 'varchar'],
                default => ['frontend_input' => 'text', 'backend_type' => 'varchar'],
            });
        }

        $lineage = AdobeProductAttributeLineage::withoutWorkspaceScope()
            ->where('last_external_field_key', 'c_custom_select')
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

        $mapper = app(FieldMappingMutationService::class);
        $mapper->confirm($account, $configuration->id, $this->productBinding('name')->id, 'name');
        $mapper->confirm($account, $configuration->id, $this->productBinding('description')->id, 'description');
        $mapper->confirm($account, $configuration->id, $this->productBinding('status')->id, 'status');
        $mapper->confirm($account, $configuration->id, $this->productVariantBinding('sku')->id, 'sku');

        return [$account, $configuration, $set];
    }

    private function createStealerBinding(ConnectorAccount $account): FieldBinding
    {
        $definition = FieldDefinition::withoutWorkspaceScope()->create([
            'workspace_id' => $account->workspace_id,
            'code' => 'mg_conflict_stealer',
            'data_type' => AttributeDataType::Text,
            'scope' => AttributeScope::WorkspaceCustom,
            'localized_labels' => ['uk' => 'Stealer'],
            'description' => null,
            'validation_rules' => [],
            'is_localizable' => false,
            'is_multi_value' => false,
            'status' => AttributeStatus::Active,
        ]);

        return FieldBinding::withoutWorkspaceScope()->create([
            'workspace_id' => $account->workspace_id,
            'field_definition_id' => $definition->id,
            'object_type' => FieldObjectType::Product,
            'storage_type' => AttributeStorageType::Dynamic,
            'storage_path' => null,
            'field_group' => 'characteristics',
            'is_required' => false,
            'is_filterable' => false,
            'is_sortable' => false,
            'visibility_settings' => ['admin' => true, 'b2b' => true, 'channels' => []],
            'sort_order' => 1000,
            'status' => AttributeStatus::Active,
        ]);
    }

    private function membership(
        ConnectorAccount $account,
        AdobeProductAttributeSet $set,
        string $externalKey,
        int $providerId,
    ): void {
        $source = app(ConnectorDiscoverySourceResolver::class)->resolve($account);
        $lineage = AdobeProductAttributeLineage::withoutWorkspaceScope()->create([
            'workspace_id' => $account->workspace_id,
            'connector_account_id' => $account->id,
            'connector_schema_source_id' => $source->id,
            'provider_attribute_id' => $providerId,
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
     * @param  array{frontend_input:string,backend_type:string}  $meta
     */
    private function classifyAttribute(
        ConnectorAccount $account,
        ConnectorSchemaSnapshot $snapshot,
        string $externalKey,
        array $meta,
    ): void {
        $field = ConnectorSchemaSnapshotField::withoutWorkspaceScope()
            ->where('snapshot_id', $snapshot->id)
            ->where('external_field_key', $externalKey)
            ->firstOrFail();

        $field->forceFill([
            'is_required' => false,
            'normalized_payload' => (object) [
                'provider_metadata' => (object) [
                    'frontend_input' => $meta['frontend_input'],
                    'backend_type' => $meta['backend_type'],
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
    }
}
