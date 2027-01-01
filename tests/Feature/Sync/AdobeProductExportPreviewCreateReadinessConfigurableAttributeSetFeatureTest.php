<?php

namespace Tests\Feature\Sync;

use App\Enums\SyncPreviewFindingCode;
use App\Models\AdobeProductAttributeLineage;
use App\Models\AdobeProductAttributeSet;
use App\Models\AdobeProductAttributeSetMembership;
use App\Models\ConnectorAccount;
use App\Models\ConnectorDiscoveryRun;
use App\Models\ConnectorSchemaFieldClassification;
use App\Models\ConnectorSchemaSnapshot;
use App\Models\ConnectorSchemaSnapshotField;
use App\Models\ConnectorSchemaSource;
use App\Support\Connectors\AdobePaaS\AdobeAttributeMetadata;
use App\Support\Connectors\AdobePaaS\AdobeProductExportExecutionMetadata;
use App\Support\Connectors\AdobePaaS\AdobeProductExportPreviewCreateReadinessEvaluator;
use App\Support\Connectors\AdobePaaS\Semantic\AdobeProductExportSemanticOperation;
use App\Support\Connectors\AdobePaaS\Semantic\AdobeProductExportSemanticResult;
use App\Support\Sync\Preview\ProductExecutionAggregate;
use App\Support\Sync\Preview\ProductExecutionImageInput;
use App\Support\Sync\Preview\ProductExecutionImageStructuralState;
use App\Support\Sync\Preview\SyncPreviewFinding;
use Database\Seeders\ConnectorFoundationSeeder;
use Database\Seeders\WorkspaceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\CreatesConnectorAccountFixtures;
use Tests\Support\Connectors\AdobePaaS\Command\AdobeConfigurableCommandTestFixtures;
use Tests\TestCase;

final class AdobeProductExportPreviewCreateReadinessConfigurableAttributeSetFeatureTest extends TestCase
{
    use CreatesConnectorAccountFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(WorkspaceSeeder::class);
        $this->seed(ConnectorFoundationSeeder::class);
    }

    #[Test]
    public function configurable_preview_compiles_when_configurable_attribute_exists_only_in_products_attribute_set(): void
    {
        [$account, $source, $snapshot, $defaultSet, $categorySet] = $this->twoSetStructure();
        $this->attribute(
            $account->workspace_id,
            $account->id,
            $source,
            $snapshot,
            $categorySet,
            701,
            'set_nine_parent_required',
            required: true,
            applyTo: ['configurable'],
        );

        $metadata = $this->twoSetMetadataWithColorOnlyOnSetNine();

        $this->assertNull($metadata->attributeByCode('color'));
        $this->assertArrayHasKey('color', $metadata->forAttributeSetId(9)->attributes);

        $semantic = $this->configurableSemanticForAttributeSetNine();
        $findings = $this->evaluate($account, $semantic, $metadata);

        $this->assertFalse(collect($findings)->contains(
            fn ($finding) => $finding->code === SyncPreviewFindingCode::AdobeCreateAttributeMetadataIncomplete,
        ));
        $this->assertTrue(collect($findings)->contains(
            fn ($finding) => $finding->code === SyncPreviewFindingCode::AdobeCreateRequiredAttributesMissing,
        ));
    }

    #[Test]
    public function configurable_preview_reports_attribute_set_invalid_when_products_set_missing_from_metadata(): void
    {
        $account = $this->createConnectorAccount($this->defaultWorkspace());
        $semantic = $this->configurableSemanticForAttributeSetNine();
        $metadata = new AdobeProductExportExecutionMetadata(
            selectedAttributeSetId: 4,
            attributeSets: [['attribute_set_id' => 4, 'attribute_set_name' => 'Default']],
            attributes: [],
        );

        $findings = $this->evaluate($account, $semantic, $metadata);

        $this->assertCount(1, $findings);
        $this->assertSame(SyncPreviewFindingCode::AttributeSetInvalid, $findings[0]->code);
        $this->assertSame('9', $findings[0]->subject);
    }

    /**
     * @return list<SyncPreviewFinding>
     */
    private function evaluate(
        ConnectorAccount $account,
        AdobeProductExportSemanticResult $semantic,
        AdobeProductExportExecutionMetadata $metadata,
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

    private function configurableSemanticForAttributeSetNine(): AdobeProductExportSemanticResult
    {
        $semantic = AdobeConfigurableCommandTestFixtures::configurableSemanticResult(
            productId: 10,
            children: [
                ['variant_id' => '10', 'sku' => 'CHILD-NINE', 'color' => 'blue', 'color_index' => '93'],
            ],
        );

        $operations = [];
        foreach ($semantic->operations as $operation) {
            $context = array_merge($operation->context, ['attribute_set_id' => 9]);

            if ($operation->operation === 'configurable_parent') {
                $context['sku'] = 'CFG-PARENT-NINE';
            }

            $operations[] = new AdobeProductExportSemanticOperation($operation->operation, $context);
        }

        return new AdobeProductExportSemanticResult($semantic->findings, $operations);
    }

    private function twoSetMetadataWithColorOnlyOnSetNine(): AdobeProductExportExecutionMetadata
    {
        return new AdobeProductExportExecutionMetadata(
            selectedAttributeSetId: 4,
            attributeSets: [
                ['attribute_set_id' => 4, 'attribute_set_name' => 'Default'],
                ['attribute_set_id' => 9, 'attribute_set_name' => 'Category set'],
            ],
            attributes: [],
            attributesByAttributeSetId: [
                9 => [
                    'color' => new AdobeAttributeMetadata(
                        attributeId: 100,
                        code: 'color',
                        frontendInput: 'select',
                        scope: 'global',
                        options: [
                            '93' => 'Blue',
                            '94' => 'Red',
                        ],
                    ),
                ],
            ],
        );
    }

    /**
     * @return array{0: ConnectorAccount, 1: ConnectorSchemaSource, 2: ConnectorSchemaSnapshot, 3: AdobeProductAttributeSet, 4: AdobeProductAttributeSet}
     */
    private function twoSetStructure(): array
    {
        $account = $this->createConnectorAccount();
        $source = ConnectorSchemaSource::query()
            ->where('connector_definition_id', $account->connector_definition_id)
            ->where('code', 'live_account_attributes')
            ->firstOrFail();

        $run = ConnectorDiscoveryRun::withoutWorkspaceScope()->create([
            'workspace_id' => $account->workspace_id,
            'connector_account_id' => $account->id,
            'connector_schema_source_id' => $source->id,
            'trigger' => 'manual',
            'status' => 'succeeded',
            'execution_attempts' => 1,
            'started_at' => now(),
            'finished_at' => now(),
            'fields_received' => 10,
            'fields_identified' => 10,
            'fields_normalized' => 10,
            'fields_unclassified' => 0,
        ]);

        $snapshot = ConnectorSchemaSnapshot::withoutWorkspaceScope()->create([
            'workspace_id' => $account->workspace_id,
            'connector_account_id' => $account->id,
            'connector_schema_source_id' => $source->id,
            'discovery_run_id' => $run->id,
            'previous_snapshot_id' => null,
            'schema_version' => $source->schema_version,
            'field_count' => 10,
            'canonical_hash' => hash('sha256', (string) Str::uuid()),
            'canonical_hash_version' => 'v2',
            'captured_at' => now(),
        ]);

        $defaultSet = AdobeProductAttributeSet::withoutWorkspaceScope()->create([
            'id' => (string) Str::uuid(),
            'workspace_id' => $account->workspace_id,
            'connector_account_id' => $account->id,
            'connector_schema_source_id' => $source->id,
            'provider_attribute_set_id' => 4,
            'name' => 'Default',
            'first_seen_at' => now(),
            'last_seen_at' => now(),
            'missing_since' => null,
        ]);

        $categorySet = AdobeProductAttributeSet::withoutWorkspaceScope()->create([
            'id' => (string) Str::uuid(),
            'workspace_id' => $account->workspace_id,
            'connector_account_id' => $account->id,
            'connector_schema_source_id' => $source->id,
            'provider_attribute_set_id' => 9,
            'name' => 'Category set',
            'first_seen_at' => now(),
            'last_seen_at' => now(),
            'missing_since' => null,
        ]);

        return [$account, $source, $snapshot, $defaultSet, $categorySet];
    }

    private function attribute(
        string $workspaceId,
        string $connectorAccountId,
        ConnectorSchemaSource $source,
        ConnectorSchemaSnapshot $snapshot,
        AdobeProductAttributeSet $set,
        int $providerId,
        string $code,
        bool $required,
        string $frontendInput = 'text',
        array $applyTo = [],
    ): AdobeProductAttributeLineage {
        $field = ConnectorSchemaSnapshotField::withoutWorkspaceScope()->create([
            'id' => (string) Str::uuid(),
            'workspace_id' => $workspaceId,
            'snapshot_id' => $snapshot->id,
            'external_field_key' => $code,
            'external_label' => $code,
            'normalization_status' => 'normalized',
            'normalization_failure_reason' => null,
            'normalized_data_type' => $frontendInput === 'select' ? 'select' : 'text',
            'is_required' => $required,
            'is_multi_value' => false,
            'is_localizable' => false,
            'external_scope' => 'global',
            'normalized_payload' => [
                'provider_metadata' => [
                    'frontend_input' => $frontendInput,
                    'scope' => 'global',
                    'default_value' => null,
                    'apply_to' => $applyTo,
                ],
                'provider_metadata_version' => 'adobe.product_attribute.v1',
            ],
            'canonical_hash' => hash('sha256', $snapshot->id.':'.$code),
            'sort_order' => $providerId,
        ]);

        ConnectorSchemaFieldClassification::withoutWorkspaceScope()->create([
            'id' => (string) Str::uuid(),
            'workspace_id' => $workspaceId,
            'connector_account_id' => $connectorAccountId,
            'connector_schema_source_id' => $source->id,
            'external_field_key' => $code,
            'latest_snapshot_field_id' => $field->id,
            'disposition' => 'provider_standard',
            'behavior_class' => 'adobe.product_attribute.test',
            'behavior_signature' => [
                'provider' => 'adobe_commerce',
                'frontend_input' => $frontendInput,
                'scope' => 'global',
            ],
            'runtime_owner_hint' => null,
            'canonical_code' => null,
            'mapping_strategy' => 'test',
            'classifier_version' => 'test.v1',
            'reason_code' => 'test',
            'classified_canonical_hash' => $field->canonical_hash,
            'computed_at' => now(),
        ]);

        $lineage = AdobeProductAttributeLineage::withoutWorkspaceScope()->create([
            'id' => (string) Str::uuid(),
            'workspace_id' => $workspaceId,
            'connector_account_id' => $connectorAccountId,
            'connector_schema_source_id' => $source->id,
            'provider_attribute_id' => $providerId,
            'last_external_field_key' => $code,
            'first_seen_at' => now(),
            'last_seen_at' => now(),
            'missing_since' => null,
        ]);

        AdobeProductAttributeSetMembership::withoutWorkspaceScope()->create([
            'id' => (string) Str::uuid(),
            'workspace_id' => $workspaceId,
            'connector_account_id' => $connectorAccountId,
            'connector_schema_source_id' => $source->id,
            'adobe_product_attribute_lineage_id' => $lineage->id,
            'adobe_product_attribute_set_id' => $set->id,
            'first_seen_at' => now(),
            'last_seen_at' => now(),
            'missing_since' => null,
        ]);

        return $lineage;
    }
}
