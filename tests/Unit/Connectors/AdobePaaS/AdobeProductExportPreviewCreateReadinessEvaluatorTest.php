<?php

namespace Tests\Unit\Connectors\AdobePaaS;

use App\Enums\SyncPreviewFindingCode;
use App\Support\Connectors\AdobePaaS\AdobeProductExportExecutionMetadata;
use App\Support\Connectors\AdobePaaS\AdobeProductExportPreviewCreateReadinessEvaluator;
use App\Support\Connectors\AdobePaaS\Semantic\AdobeProductExportSemanticResult;
use App\Support\Sync\Preview\ProductExecutionAggregate;
use App\Support\Sync\Preview\ProductExecutionImageInput;
use App\Support\Sync\Preview\ProductExecutionImageStructuralState;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class AdobeProductExportPreviewCreateReadinessEvaluatorTest extends TestCase
{
    #[Test]
    public function malformed_image_input_produces_warning_finding(): void
    {
        $evaluator = app(AdobeProductExportPreviewCreateReadinessEvaluator::class);
        $aggregate = new ProductExecutionAggregate(
            productId: '1',
            productValues: [],
            variants: [],
            sellableVariantCount: 0,
            imageInput: new ProductExecutionImageInput(ProductExecutionImageStructuralState::Malformed, []),
            categoryId: null,
        );

        $findings = $evaluator->evaluate(
            workspaceId: 'ws',
            connectorAccountId: 'acc',
            aggregate: $aggregate,
            metadata: new AdobeProductExportExecutionMetadata(4, []),
            semanticResult: new AdobeProductExportSemanticResult(findings: [], operations: []),
        );

        $this->assertTrue(collect($findings)->contains(
            fn ($finding) => $finding->code === SyncPreviewFindingCode::MalformedImageCollection,
        ));
        $this->assertTrue(AdobeProductExportPreviewCreateReadinessEvaluator::isWarningCreateFinding($findings[0]));
    }
}
