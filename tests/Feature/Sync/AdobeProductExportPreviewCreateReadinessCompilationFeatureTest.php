<?php

namespace Tests\Feature\Sync;

use App\Enums\SyncPreviewFindingCode;
use App\Models\ConnectorAccount;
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
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\CreatesConnectorAccountFixtures;
use Tests\Support\Connectors\AdobePaaS\Command\AdobeConfigurableCommandTestFixtures;
use Tests\TestCase;

final class AdobeProductExportPreviewCreateReadinessCompilationFeatureTest extends TestCase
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
    public function simple_create_compilation_failure_emits_metadata_incomplete_blocking_finding(): void
    {
        $account = $this->createConnectorAccount($this->defaultWorkspace());
        $semantic = new AdobeProductExportSemanticResult(
            findings: [],
            operations: [
                new AdobeProductExportSemanticOperation('simple_product', [
                    'variant_id' => '101',
                    'sku' => 'SIMPLE-SKU',
                    'attribute_set_id' => 4,
                ]),
                new AdobeProductExportSemanticOperation('simple_product', [
                    'variant_id' => '102',
                    'sku' => 'SIMPLE-SKU-2',
                    'attribute_set_id' => 4,
                ]),
            ],
        );

        $findings = $this->evaluate($account, $semantic);

        $this->assertCount(1, $findings);
        $this->assertSame(SyncPreviewFindingCode::AdobeCreateAttributeMetadataIncomplete, $findings[0]->code);
        $this->assertSame('SIMPLE-SKU', $findings[0]->subject);
    }

    #[Test]
    public function configurable_parent_compilation_failure_emits_metadata_incomplete_blocking_finding(): void
    {
        $account = $this->createConnectorAccount($this->defaultWorkspace());
        $semantic = new AdobeProductExportSemanticResult(
            findings: [],
            operations: [
                new AdobeProductExportSemanticOperation('configurable_parent', [
                    'product_id' => '10',
                    'sku' => 'CFG-PARENT',
                    'attribute_set_id' => 4,
                ]),
            ],
        );

        $findings = $this->evaluate($account, $semantic);

        $this->assertCount(1, $findings);
        $this->assertSame(SyncPreviewFindingCode::AdobeCreateAttributeMetadataIncomplete, $findings[0]->code);
        $this->assertSame('CFG-PARENT', $findings[0]->subject);
    }

    #[Test]
    public function configurable_child_compilation_failure_emits_metadata_incomplete_blocking_finding(): void
    {
        $account = $this->createConnectorAccount($this->defaultWorkspace());
        $semantic = AdobeConfigurableCommandTestFixtures::configurableSemanticResult(
            productId: 10,
            children: [
                ['variant_id' => '10', 'sku' => 'CHILD-SKU', 'color' => 'blue', 'color_index' => '93'],
            ],
        );

        $operations = [];
        foreach ($semantic->operations as $operation) {
            if ($operation->operation === 'configurable_parent') {
                $operations[] = new AdobeProductExportSemanticOperation('configurable_parent', array_merge(
                    $operation->context,
                    ['sku' => 'CFG-PARENT'],
                ));

                continue;
            }

            if ($operation->operation !== 'simple_child') {
                $operations[] = $operation;

                continue;
            }

            $context = $operation->context;
            unset($context['resolved_price']);
            $operations[] = new AdobeProductExportSemanticOperation('simple_child', $context);
        }

        $semantic = new AdobeProductExportSemanticResult($semantic->findings, $operations);

        $metadata = new AdobeProductExportExecutionMetadata(
            selectedAttributeSetId: 4,
            attributeSets: [['attribute_set_id' => 4, 'attribute_set_name' => 'Default']],
            attributes: [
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
        );

        $findings = $this->evaluate($account, $semantic, $metadata);

        $this->assertTrue(collect($findings)->contains(
            fn ($finding) => $finding->code === SyncPreviewFindingCode::AdobeCreateAttributeMetadataIncomplete
                && $finding->subject === 'CHILD-SKU',
        ));
    }

    /**
     * @return list<SyncPreviewFinding>
     */
    private function evaluate(
        ConnectorAccount $account,
        AdobeProductExportSemanticResult $semantic,
        ?AdobeProductExportExecutionMetadata $metadata = null,
    ): array {
        return app(AdobeProductExportPreviewCreateReadinessEvaluator::class)->evaluate(
            workspaceId: $account->workspace_id,
            connectorAccountId: $account->id,
            aggregate: $this->aggregate(),
            metadata: $metadata ?? new AdobeProductExportExecutionMetadata(4, [['attribute_set_id' => 4, 'attribute_set_name' => 'Default']]),
            semanticResult: $semantic,
        );
    }

    private function aggregate(): ProductExecutionAggregate
    {
        return new ProductExecutionAggregate(
            productId: '10',
            productValues: [],
            variants: [],
            sellableVariantCount: 0,
            imageInput: new ProductExecutionImageInput(ProductExecutionImageStructuralState::Valid, []),
            categoryId: null,
        );
    }
}
