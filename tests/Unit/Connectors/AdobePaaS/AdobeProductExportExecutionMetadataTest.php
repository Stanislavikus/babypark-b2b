<?php

namespace Tests\Unit\Connectors\AdobePaaS;

use App\Support\Connectors\AdobePaaS\AdobeAttributeMetadata;
use App\Support\Connectors\AdobePaaS\AdobeProductExportExecutionMetadata;
use App\Support\Connectors\AdobePaaS\Semantic\AdobeProductExportSemanticOperation;
use App\Support\Connectors\AdobePaaS\Semantic\AdobeProductExportSemanticResult;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class AdobeProductExportExecutionMetadataTest extends TestCase
{
    #[Test]
    public function for_semantic_result_selects_attribute_set_from_product_operation(): void
    {
        $metadata = $this->twoSetMetadata();

        $semantic = new AdobeProductExportSemanticResult(
            findings: [],
            operations: [
                new AdobeProductExportSemanticOperation('configurable_parent', [
                    'product_id' => '10',
                    'attribute_set_id' => 9,
                ]),
            ],
        );

        $scoped = $metadata->forSemanticResult($semantic);

        $this->assertSame(9, $scoped->selectedAttributeSetId);
        $this->assertArrayHasKey('set_nine_only', $scoped->attributes);
        $this->assertNull($metadata->attributeByCode('set_nine_only'));
    }

    #[Test]
    public function for_semantic_result_keeps_default_when_operation_has_no_attribute_set(): void
    {
        $metadata = $this->twoSetMetadata();

        $scoped = $metadata->forSemanticResult(new AdobeProductExportSemanticResult(findings: [], operations: []));

        $this->assertSame(4, $scoped->selectedAttributeSetId);
    }

    private function twoSetMetadata(): AdobeProductExportExecutionMetadata
    {
        return new AdobeProductExportExecutionMetadata(
            selectedAttributeSetId: 4,
            attributeSets: [
                ['attribute_set_id' => 4, 'attribute_set_name' => 'Default'],
                ['attribute_set_id' => 9, 'attribute_set_name' => 'Category set'],
            ],
            attributes: [
                'name' => new AdobeAttributeMetadata(
                    attributeId: 71,
                    code: 'name',
                    frontendInput: 'text',
                    scope: 'global',
                    options: [],
                ),
            ],
            attributesByAttributeSetId: [
                9 => [
                    'set_nine_only' => new AdobeAttributeMetadata(
                        attributeId: 91,
                        code: 'set_nine_only',
                        frontendInput: 'text',
                        scope: 'global',
                        options: [],
                        isRequired: true,
                    ),
                ],
            ],
        );
    }
}
