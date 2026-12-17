<?php

namespace Tests\Feature\Connectors;

use App\Enums\ConnectorSchemaFieldDisposition;
use App\Enums\SyncConfigurationOperationalState;
use App\Enums\SyncDataDomain;
use App\Enums\SyncPreviewFindingCode;
use App\Enums\SyncSemanticOperation;
use App\Models\AdobeProductAttributeLineage;
use App\Models\AdobeProductAttributeSet;
use App\Models\AdobeProductAttributeSetMembership;
use App\Models\AdobeProductAttributeSetOverride;
use App\Models\Category;
use App\Models\ConnectorAccount;
use App\Models\ConnectorCategoryMapping;
use App\Models\ConnectorSchemaFieldClassification;
use App\Models\ConnectorSchemaSnapshotField;
use App\Models\FieldMapping;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\SyncConfiguration;
use App\Services\Catalog\MagentoTestAttributeFillService;
use App\Services\Connectors\AdobeProductAttributeSetFieldMaterializer;
use App\Services\Connectors\ConnectorDiscoverySourceResolver;
use App\Support\Connectors\AdobePaaS\AdobeProductExportPersistedMetadataReader;
use App\Support\Connectors\AdobePaaS\AdobeProductExportPreviewCreateReadinessEvaluator;
use App\Support\Sync\Preview\ProductExecutionAggregate;
use App\Support\Sync\Preview\ProductExecutionImageInput;
use App\Support\Sync\Preview\ProductExecutionImageStructuralState;
use Database\Seeders\ConnectorFoundationSeeder;
use Database\Seeders\WorkspaceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\ConfiguresSyncSupportProfiles;
use Tests\Concerns\CreatesConnectorAccountFixtures;
use Tests\Concerns\InteractsWithFieldMappingFixtures;
use Tests\Support\Connectors\AdobePaaS\Command\AdobeProductCommandTestFixtures;
use Tests\TestCase;

final class AdobeProductAttributeSetMaterializationReadinessTest extends TestCase
{
    use ConfiguresSyncSupportProfiles;
    use CreatesConnectorAccountFixtures;
    use InteractsWithFieldMappingFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(WorkspaceSeeder::class);
        $this->seed(ConnectorFoundationSeeder::class);
        $this->seedFieldDefinitions();
        $this->configureAdobeProductsExportSyncSupportProfile([[SyncDataDomain::Products, SyncSemanticOperation::Export]]);
    }

    #[Test]
    public function create_readiness_missing_before_fill_and_clear_after_materialize_and_fill(): void
    {
        $externalKey = 'c_readiness_required_text';
        [$account, $configuration, $set, $variant] = $this->readinessFixture($externalKey);

        app(AdobeProductAttributeSetFieldMaterializer::class)->materialize($account, $configuration, $set->id);

        $mapping = FieldMapping::withoutWorkspaceScope()
            ->where('sync_configuration_id', $configuration->id)
            ->where('external_field_key', $externalKey)
            ->where('adobe_product_attribute_set_id', $set->id)
            ->firstOrFail();

        $metadata = app(AdobeProductExportPersistedMetadataReader::class)->readForAttributeSets(
            $account->workspace_id,
            $account->id,
            [(int) $set->provider_attribute_set_id],
            [],
            (int) $set->provider_attribute_set_id,
        );

        $semanticBefore = AdobeProductCommandTestFixtures::semanticResult([
            'variant_id' => (string) $variant->id,
            'sku' => (string) $variant->sku,
            'attribute_set_id' => (int) $set->provider_attribute_set_id,
            'mapped_product_values' => [],
        ]);

        $findingsBefore = $this->evaluateReadiness($account, $metadata, $semanticBefore);

        $this->assertTrue(collect($findingsBefore)->contains(
            fn ($finding) => $finding->code === SyncPreviewFindingCode::AdobeCreateRequiredAttributesMissing,
        ));

        app(MagentoTestAttributeFillService::class)->run('ReadinessSet', 'B2BREADY-', apply: true);

        $semanticAfter = AdobeProductCommandTestFixtures::semanticResult([
            'variant_id' => (string) $variant->id,
            'sku' => (string) $variant->sku,
            'attribute_set_id' => (int) $set->provider_attribute_set_id,
            'mapped_product_values' => [
                $mapping->field_binding_id => [
                    'internal_code' => 'mg_'.$externalKey,
                    'internal_value' => 'Тест',
                    'external_value' => 'Тест',
                    'external_field_key' => $externalKey,
                ],
            ],
        ]);

        $findingsAfter = $this->evaluateReadiness($account, $metadata, $semanticAfter);

        $this->assertFalse(collect($findingsAfter)->contains(
            fn ($finding) => $finding->code === SyncPreviewFindingCode::AdobeCreateRequiredAttributesMissing,
        ));
    }

    /**
     * @return array{0:ConnectorAccount,1:SyncConfiguration,2:AdobeProductAttributeSet,3:ProductVariant}
     */
    private function readinessFixture(string $externalKey): array
    {
        $account = $this->createConnectorAccount();
        $configuration = SyncConfiguration::withoutWorkspaceScope()->create([
            'workspace_id' => $account->workspace_id,
            'connector_account_id' => $account->id,
            'data_domain' => SyncDataDomain::Products,
            'external_context' => [],
            'enabled_operations' => [SyncSemanticOperation::Export->value],
            'operational_state' => SyncConfigurationOperationalState::Enabled,
            'configuration_revision' => 'readiness-revision-'.Str::random(4),
        ]);

        $source = app(ConnectorDiscoverySourceResolver::class)->resolve($account);
        $set = AdobeProductAttributeSet::withoutWorkspaceScope()->create([
            'workspace_id' => $account->workspace_id,
            'connector_account_id' => $account->id,
            'connector_schema_source_id' => $source->id,
            'provider_attribute_set_id' => 44,
            'name' => 'ReadinessSet',
            'first_seen_at' => now(),
            'last_seen_at' => now(),
        ]);

        $lineage = AdobeProductAttributeLineage::withoutWorkspaceScope()->create([
            'workspace_id' => $account->workspace_id,
            'connector_account_id' => $account->id,
            'connector_schema_source_id' => $source->id,
            'provider_attribute_id' => 4401,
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

        $snapshot = $this->publishAuthoritativeSnapshot($account, [$externalKey]);
        $field = ConnectorSchemaSnapshotField::withoutWorkspaceScope()
            ->where('snapshot_id', $snapshot->id)
            ->where('external_field_key', $externalKey)
            ->firstOrFail();

        $field->forceFill([
            'external_label' => 'Обов\'язковий для готовності',
            'normalized_data_type' => 'string',
            'is_required' => true,
            'normalized_payload' => [
                'provider_metadata' => [
                    'frontend_input' => 'text',
                    'backend_type' => 'varchar',
                    'apply_to' => ['simple'],
                ],
                'provider_metadata_version' => 'adobe.product_attribute.v1',
            ],
        ])->save();

        ConnectorSchemaFieldClassification::withoutWorkspaceScope()->create([
            'id' => (string) Str::uuid(),
            'workspace_id' => $account->workspace_id,
            'connector_account_id' => $account->id,
            'connector_schema_source_id' => $source->id,
            'external_field_key' => $externalKey,
            'latest_snapshot_field_id' => $field->id,
            'disposition' => ConnectorSchemaFieldDisposition::WorkspaceCustom,
            'behavior_class' => 'test.attribute',
            'behavior_signature' => ['provider' => 'adobe_commerce', 'frontend_input' => 'text'],
            'mapping_strategy' => 'stage2_set_materialization',
            'classifier_version' => 'test.v1',
            'reason_code' => 'test_fixture',
            'classified_canonical_hash' => $field->canonical_hash,
            'computed_at' => now(),
        ]);

        $category = Category::withoutWorkspaceScope()->create([
            'workspace_id' => $account->workspace_id,
            'name' => 'Readiness category',
            'slug' => 'readiness-cat-'.Str::random(4),
            'is_active' => true,
        ]);

        $product = Product::withoutWorkspaceScope()->create([
            'workspace_id' => $account->workspace_id,
            'onec_guid' => (string) Str::uuid(),
            'sku' => 'B2BREADY-parent',
            'name' => 'Readiness product',
            'category_id' => $category->id,
            'is_active' => true,
        ]);

        $variant = ProductVariant::withoutWorkspaceScope()->create([
            'workspace_id' => $account->workspace_id,
            'product_id' => $product->id,
            'sku' => 'B2BREADY-001',
            'is_active' => true,
        ]);

        ConnectorCategoryMapping::withoutWorkspaceScope()->create([
            'workspace_id' => $account->workspace_id,
            'connector_account_id' => $account->id,
            'category_id' => $category->id,
            'external_category_id' => '44',
            'adobe_product_attribute_set_id' => $set->id,
        ]);

        AdobeProductAttributeSetOverride::withoutWorkspaceScope()->create([
            'workspace_id' => $account->workspace_id,
            'connector_account_id' => $account->id,
            'product_id' => $product->id,
            'adobe_product_attribute_set_id' => $set->id,
        ]);

        return [$account, $configuration, $set, $variant];
    }

    private function evaluateReadiness(
        ConnectorAccount $account,
        object $metadata,
        object $semantic,
    ): array {
        return app(AdobeProductExportPreviewCreateReadinessEvaluator::class)->evaluate(
            workspaceId: $account->workspace_id,
            connectorAccountId: $account->id,
            aggregate: new ProductExecutionAggregate(
                productId: '10',
                productValues: [],
                variants: [],
                sellableVariantCount: 0,
                imageInput: new ProductExecutionImageInput(ProductExecutionImageStructuralState::Valid, []),
                categoryId: null,
            ),
            metadata: $metadata,
            semanticResult: $semantic,
        );
    }
}
