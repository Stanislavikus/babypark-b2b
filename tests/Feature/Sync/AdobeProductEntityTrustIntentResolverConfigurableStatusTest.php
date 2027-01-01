<?php

namespace Tests\Feature\Sync;

use App\Services\Sync\EntityTrust\AdobeProductEntityTrustIntentResolver;
use App\Support\Connectors\AdobePaaS\AdobeAttributeMetadata;
use App\Support\Connectors\AdobePaaS\AdobeProductExportExecutionMetadata;
use App\Support\Connectors\AdobePaaS\Command\AdobeConfigurableDesiredState;
use App\Support\Connectors\AdobePaaS\Command\AdobeConfigurableDesiredStateCompiler;
use App\Support\Connectors\AdobePaaS\Command\AdobeConfigurableParentSkuGenerator;
use App\Support\Connectors\AdobePaaS\Semantic\AdobeProductExportSemanticOperation;
use App\Support\Connectors\AdobePaaS\Semantic\AdobeProductExportSemanticResult;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\Connectors\AdobePaaS\Command\AdobeConfigurableCommandTestFixtures;
use Tests\TestCase;

class AdobeProductEntityTrustIntentResolverConfigurableStatusTest extends TestCase
{
    #[Test]
    public function compile_configurable_with_parent_sku_preserves_source_owned_write_status_false(): void
    {
        $semantic = $this->semanticWithParentExportWriteStatus(false);

        $state = $this->compileWithParentSku($semantic);

        $this->assertFalse($state->parent->writeStatus);
    }

    #[Test]
    public function compile_configurable_with_parent_sku_preserves_platform_write_status_true(): void
    {
        $state = $this->compileWithParentSku(AdobeConfigurableCommandTestFixtures::configurableSemanticResult());

        $this->assertTrue($state->parent->writeStatus);
    }

    private function compileWithParentSku(AdobeProductExportSemanticResult $semantic): AdobeConfigurableDesiredState
    {
        $resolver = (new \ReflectionClass(AdobeProductEntityTrustIntentResolver::class))
            ->newInstanceWithoutConstructor();
        $compilerProperty = new \ReflectionProperty($resolver, 'configurableCompiler');
        $compilerProperty->setAccessible(true);
        $compilerProperty->setValue(
            $resolver,
            new AdobeConfigurableDesiredStateCompiler(new AdobeConfigurableParentSkuGenerator),
        );
        $method = new \ReflectionMethod($resolver, 'compileConfigurableWithParentSku');
        $method->setAccessible(true);

        return $method->invoke(
            $resolver,
            $semantic,
            'workspace-1',
            $this->metadataFixture(),
            'MERCHANT-PARENT-SKU',
        );
    }

    private function semanticWithParentExportWriteStatus(bool $exportWriteStatus): AdobeProductExportSemanticResult
    {
        $semantic = AdobeConfigurableCommandTestFixtures::configurableSemanticResult();
        $operations = $semantic->operations;

        foreach ($operations as $index => $operation) {
            if ($operation->operation !== 'configurable_parent') {
                continue;
            }

            $context = $operation->context;
            $context['export_write_status'] = $exportWriteStatus;
            $operations[$index] = new AdobeProductExportSemanticOperation('configurable_parent', $context);
        }

        return new AdobeProductExportSemanticResult($semantic->findings, $operations);
    }

    private function metadataFixture(): AdobeProductExportExecutionMetadata
    {
        return new AdobeProductExportExecutionMetadata(
            selectedAttributeSetId: 4,
            attributeSets: [['attribute_set_id' => 4, 'attribute_set_name' => 'Default']],
            attributes: [
                'color' => new AdobeAttributeMetadata(
                    attributeId: 100,
                    code: 'color',
                    frontendInput: 'select',
                    scope: 'global',
                    options: ['93' => 'Blue', '94' => 'Red'],
                    isRequired: true,
                    applyTo: ['configurable'],
                ),
            ],
        );
    }
}
