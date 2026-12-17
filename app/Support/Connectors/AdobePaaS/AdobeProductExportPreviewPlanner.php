<?php

namespace App\Support\Connectors\AdobePaaS;

use App\Enums\SyncPreviewOutcome;
use App\Support\Connectors\AdobePaaS\Semantic\AdobeProductExportSemanticFinding;
use App\Support\Connectors\AdobePaaS\Semantic\AdobeProductExportSemanticOperation;
use App\Support\Connectors\AdobePaaS\Semantic\AdobeProductExportSemanticPlanner;
use App\Support\Connectors\AdobePaaS\Semantic\AdobeProductExportSemanticResult;
use App\Support\Sync\Preview\ProductExecutionAggregate;
use App\Support\Sync\Preview\SyncPreviewFinding;
use App\Support\Sync\Preview\SyncPreviewPlanResult;

final class AdobeProductExportPreviewPlanner
{
    public function __construct(
        private readonly AdobeProductExportSemanticPlanner $semanticPlanner = new AdobeProductExportSemanticPlanner,
        private readonly AdobeProductExportSemanticFindingTranslator $findingTranslator = new AdobeProductExportSemanticFindingTranslator,
        private readonly ?AdobeProductExportPreviewCreateReadinessEvaluator $createReadinessEvaluator = null,
    ) {}

    /**
     * @param  array<string, mixed>  $configurationSnapshot
     */
    public function plan(
        ProductExecutionAggregate $aggregate,
        array $configurationSnapshot,
        AdobeProductExportExecutionMetadata|AdobeProductExportPreviewRunContext|null $metadata = null,
    ): SyncPreviewPlanResult {
        $metadataInstance = $metadata instanceof AdobeProductExportPreviewRunContext
            ? $metadata->metadata
            : $metadata;

        $storeCommerceConfig = $metadata instanceof AdobeProductExportPreviewRunContext
            ? $metadata->storeCommerceConfig
            : null;

        $semanticResult = $this->semanticPlanner->evaluate(
            $aggregate,
            $configurationSnapshot,
            $metadataInstance,
            $storeCommerceConfig,
        );

        /** @var list<SyncPreviewFinding> $findings */
        $findings = array_map(
            fn (AdobeProductExportSemanticFinding $finding): SyncPreviewFinding => $this->findingTranslator->translate($finding),
            $semanticResult->findings,
        );

        if ($metadata instanceof AdobeProductExportPreviewRunContext) {
            $evaluator = $this->createReadinessEvaluator ?? app(AdobeProductExportPreviewCreateReadinessEvaluator::class);
            foreach ($evaluator->evaluate(
                $metadata->workspaceId,
                $metadata->connectorAccountId,
                $aggregate,
                $metadata->metadata,
                $semanticResult,
            ) as $readinessFinding) {
                $findings[] = $readinessFinding;
            }
        }

        $connectorPlan = $semanticResult->operations !== []
            ? $this->mapToPreviewPlan($semanticResult)
            : null;

        return new SyncPreviewPlanResult(
            outcome: $this->resolveOutcome($semanticResult->findings, $findings),
            findings: $findings,
            connectorPlan: $connectorPlan,
        );
    }

    private function mapToPreviewPlan(AdobeProductExportSemanticResult $semanticResult): AdobeProductExportPreviewPlan
    {
        $operations = array_map(
            static fn (AdobeProductExportSemanticOperation $operation): AdobeProductExportPreviewPlanOperation => new AdobeProductExportPreviewPlanOperation(
                operation: $operation->operation,
                context: $operation->context,
            ),
            $semanticResult->operations,
        );

        return new AdobeProductExportPreviewPlan($operations);
    }

    /**
     * @param  list<AdobeProductExportSemanticFinding>  $semanticFindings
     * @param  list<SyncPreviewFinding>  $findings
     */
    private function resolveOutcome(array $semanticFindings, array $findings): SyncPreviewOutcome
    {
        foreach ($semanticFindings as $finding) {
            if ($finding->isBlocking) {
                return SyncPreviewOutcome::Blocked;
            }
        }

        foreach ($findings as $finding) {
            if (AdobeProductExportPreviewCreateReadinessEvaluator::isBlockingCreateFinding($finding)) {
                return SyncPreviewOutcome::Blocked;
            }
        }

        foreach ($findings as $finding) {
            if (AdobeProductExportPreviewCreateReadinessEvaluator::isWarningCreateFinding($finding)) {
                return SyncPreviewOutcome::Warning;
            }
        }

        if ($semanticFindings !== []) {
            return SyncPreviewOutcome::Warning;
        }

        return SyncPreviewOutcome::Ready;
    }
}
