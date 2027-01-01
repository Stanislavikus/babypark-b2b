<?php

namespace Tests\Feature\Sync;

use App\Enums\SyncPreviewFindingCode;
use App\Models\AdobeProductAttributeLineage;
use App\Models\AdobeProductAttributeSet;
use App\Models\AdobeProductAttributeSetMembership;
use App\Models\ConnectorDiscoveryRun;
use App\Models\ConnectorSchemaFieldClassification;
use App\Models\ConnectorSchemaSnapshot;
use App\Models\ConnectorSchemaSnapshotField;
use App\Models\ConnectorSchemaSource;
use App\Support\Connectors\AdobePaaS\AdobeProductExportExecutionMetadata;
use App\Support\Connectors\AdobePaaS\AdobeProductExportPersistedMetadataReader;
use App\Support\Connectors\AdobePaaS\AdobeProductExportPreviewCreateReadinessEvaluator;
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
use Tests\Support\Connectors\AdobePaaS\Command\AdobeProductCommandTestFixtures;
use Tests\TestCase;

final class AdobeProductExportPreviewCreateReadinessAttributeSetFeatureTest extends TestCase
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
    public function preview_blocks_when_required_attribute_missing_in_products_attribute_set(): void
    {
        [$account, $source, $snapshot, $defaultSet, $categorySet] = $this->twoSetStructure();
        $this->attribute(
            $account->workspace_id,
            $account->id,
            $source,
            $snapshot,
            $categorySet,
            601,
            'category_set_only_required',
            required: true,
            applyTo: ['simple'],
        );

        $metadata = app(AdobeProductExportPersistedMetadataReader::class)->readForAttributeSets(
            $account->workspace_id,
            $account->id,
            [4, 9],
            [],
            4,
        );

        $semantic = AdobeProductCommandTestFixtures::semanticResult([
            'variant_id' => '901',
            'sku' => 'SET-NINE-MISSING',
            'attribute_set_id' => 9,
        ]);

        $findings = $this->evaluate($account, $metadata, $semantic);

        $this->assertTrue(collect($findings)->contains(
            fn ($finding) => $finding->code === SyncPreviewFindingCode::AdobeCreateRequiredAttributesMissing
                && $finding->subject === 'SET-NINE-MISSING',
        ));
        $this->assertNull($metadata->attributeByCode('category_set_only_required'));
    }

    #[Test]
    public function preview_does_not_false_block_when_required_attribute_exists_only_in_products_set_but_is_mapped(): void
    {
        [$account, $source, $snapshot, $defaultSet, $categorySet] = $this->twoSetStructure();
        $this->attribute(
            $account->workspace_id,
            $account->id,
            $source,
            $snapshot,
            $categorySet,
            602,
            'category_set_only_required',
            required: true,
            applyTo: ['simple'],
        );

        $metadata = app(AdobeProductExportPersistedMetadataReader::class)->readForAttributeSets(
            $account->workspace_id,
            $account->id,
            [4, 9],
            [],
            4,
        );

        $semantic = AdobeProductCommandTestFixtures::semanticResult([
            'variant_id' => '902',
            'sku' => 'SET-NINE-OK',
            'attribute_set_id' => 9,
            'mapped_variant_values' => [
                'binding-category-only' => [
                    'internal_code' => 'category_set_only_required',
                    'internal_value' => 'filled',
                    'external_value' => 'filled',
                    'external_field_key' => 'category_set_only_required',
                ],
            ],
        ]);

        $findings = $this->evaluate($account, $metadata, $semantic);

        $blocking = collect($findings)->filter(
            fn ($finding) => AdobeProductExportPreviewCreateReadinessEvaluator::isBlockingCreateFinding($finding),
        );

        $this->assertTrue($blocking->isEmpty());
    }

    /**
     * @return list<SyncPreviewFinding>
     */
    private function evaluate(
        object $account,
        AdobeProductExportExecutionMetadata $metadata,
        AdobeProductExportSemanticResult $semantic,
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

    /**
     * @return array{0: object, 1: ConnectorSchemaSource, 2: ConnectorSchemaSnapshot, 3: AdobeProductAttributeSet, 4: AdobeProductAttributeSet}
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
            'normalized_data_type' => 'text',
            'is_required' => $required,
            'is_multi_value' => false,
            'is_localizable' => false,
            'external_scope' => 'global',
            'normalized_payload' => [
                'provider_metadata' => [
                    'frontend_input' => 'text',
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
                'frontend_input' => 'text',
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
