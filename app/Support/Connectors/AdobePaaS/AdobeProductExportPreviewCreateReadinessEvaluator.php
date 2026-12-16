<?php

namespace App\Support\Connectors\AdobePaaS;

use App\Enums\SyncPreviewFindingCode;
use App\Support\Connectors\AdobePaaS\Command\AdobeConfigurableDesiredStateCompiler;
use App\Support\Connectors\AdobePaaS\Command\AdobeProductCommandCompilationException;
use App\Support\Connectors\AdobePaaS\Command\AdobeProductCreateAttributeValidator;
use App\Support\Connectors\AdobePaaS\Command\AdobeProductDesiredStateCompiler;
use App\Support\Connectors\AdobePaaS\Command\AdobeProductExternalRecordLinkGuard;
use App\Support\Connectors\AdobePaaS\Command\AdobeSimpleProductCreateValidationResult;
use App\Support\Connectors\AdobePaaS\Semantic\AdobeProductExportSemanticResult;
use App\Support\Sync\Preview\ProductExecutionAggregate;
use App\Support\Sync\Preview\ProductExecutionImageStructuralState;
use App\Support\Sync\Preview\SyncPreviewFinding;

final class AdobeProductExportPreviewCreateReadinessEvaluator
{
    public function __construct(
        private readonly AdobeProductDesiredStateCompiler $simpleCompiler,
        private readonly AdobeConfigurableDesiredStateCompiler $configurableCompiler,
        private readonly AdobeProductCreateAttributeValidator $attributeValidator,
        private readonly AdobeProductExternalRecordLinkGuard $linkGuard,
    ) {}

    /**
     * @return list<SyncPreviewFinding>
     */
    public function evaluate(
        string $workspaceId,
        string $connectorAccountId,
        ProductExecutionAggregate $aggregate,
        AdobeProductExportExecutionMetadata $metadata,
        AdobeProductExportSemanticResult $semanticResult,
    ): array {
        if ($semanticResult->hasBlockingFindings()) {
            return [];
        }

        $findings = [];

        foreach ($this->evaluateCreateAttributeReadiness(
            $workspaceId,
            $connectorAccountId,
            $aggregate,
            $metadata,
            $semanticResult,
        ) as $finding) {
            $findings[] = $finding;
        }

        foreach ($this->evaluateImageWarnings($aggregate) as $finding) {
            $findings[] = $finding;
        }

        return $findings;
    }

    /**
     * @return list<SyncPreviewFinding>
     */
    private function evaluateCreateAttributeReadiness(
        string $workspaceId,
        string $connectorAccountId,
        ProductExecutionAggregate $aggregate,
        AdobeProductExportExecutionMetadata $metadata,
        AdobeProductExportSemanticResult $semanticResult,
    ): array {
        if ($this->isConfigurablePath($semanticResult)) {
            return $this->evaluateConfigurableCreateReadiness(
                $workspaceId,
                $connectorAccountId,
                $metadata,
                $semanticResult,
            );
        }

        $metadata = $metadata->forSemanticResult($semanticResult);

        if (! $this->isSimpleCreatePath($workspaceId, $connectorAccountId, $semanticResult)) {
            return [];
        }

        try {
            $desired = $this->simpleCompiler->compileFromSemanticResult($semanticResult);
        } catch (AdobeProductCommandCompilationException) {
            return [$this->compilationMetadataIncompleteFinding(
                $this->simpleCreateSubject($semanticResult, $aggregate),
            )];
        }

        $validation = $this->attributeValidator->validate(
            $workspaceId,
            $connectorAccountId,
            $desired,
            'simple',
        );

        $finding = $this->validationFinding($validation, $metadata, $desired->sku);
        if ($finding === null) {
            return [];
        }

        return [$finding];
    }

    /**
     * @return list<SyncPreviewFinding>
     */
    private function evaluateConfigurableCreateReadiness(
        string $workspaceId,
        string $connectorAccountId,
        AdobeProductExportExecutionMetadata $metadata,
        AdobeProductExportSemanticResult $semanticResult,
    ): array {
        $productId = $this->configurableProductId($semanticResult);
        if ($productId === null) {
            return [];
        }

        $attributeSetId = $this->resolveAttributeSetIdFromSemanticResult($semanticResult);
        if ($attributeSetId === null) {
            return [];
        }

        $metadata = $metadata->forAttributeSetId($attributeSetId);

        if (! $metadata->hasAttributeSet($attributeSetId)) {
            return [$this->attributeSetInvalidFinding($attributeSetId)];
        }

        $parentLookup = $this->linkGuard->resolveTrustedParentLinkBySubject(
            $workspaceId,
            $connectorAccountId,
            $productId,
        );

        try {
            $trustedParentSku = $parentLookup->isTrusted() ? $parentLookup->link?->external_identifier : null;
            $desiredState = $this->configurableCompiler->compile(
                $semanticResult,
                $workspaceId,
                $metadata,
                is_string($trustedParentSku) ? $trustedParentSku : null,
            );
        } catch (AdobeProductCommandCompilationException) {
            return [$this->compilationMetadataIncompleteFinding(
                $this->configurableParentSubject($semanticResult),
            )];
        }

        $findings = [];

        if (! $parentLookup->isTrusted() && ! $parentLookup->isAmbiguous()) {
            $createParent = $desiredState->createParent;
            $validation = $this->attributeValidator->validate(
                $workspaceId,
                $connectorAccountId,
                $createParent,
                'configurable',
            );
            $finding = $this->validationFinding($validation, $metadata, $createParent->sku);
            if ($finding !== null) {
                $findings[] = $finding;
            }
        }

        foreach ($desiredState->activeChildVariantIds as $variantId) {
            $lookup = $this->linkGuard->resolveTrustedVariantLinkBySubject(
                $workspaceId,
                $connectorAccountId,
                $variantId,
            );

            if ($lookup->isTrusted() || $lookup->isAmbiguous()) {
                continue;
            }

            try {
                $childDesired = $this->simpleCompiler->compileSimpleChildFromSemanticResult(
                    $semanticResult,
                    $variantId,
                );
            } catch (AdobeProductCommandCompilationException) {
                $findings[] = $this->compilationMetadataIncompleteFinding(
                    $this->configurableChildSubject($semanticResult, $variantId),
                );

                continue;
            }

            $validation = $this->attributeValidator->validate(
                $workspaceId,
                $connectorAccountId,
                $childDesired,
                'simple',
            );
            $finding = $this->validationFinding($validation, $metadata, $childDesired->sku);
            if ($finding !== null) {
                $findings[] = $finding;
            }
        }

        return $findings;
    }

    /**
     * @return list<SyncPreviewFinding>
     */
    private function evaluateImageWarnings(ProductExecutionAggregate $aggregate): array
    {
        if ($aggregate->imageInput->structuralState === ProductExecutionImageStructuralState::Malformed) {
            return [
                new SyncPreviewFinding(
                    code: SyncPreviewFindingCode::MalformedImageCollection,
                    subject: $aggregate->productId,
                ),
            ];
        }

        foreach ($aggregate->imageInput->entries as $entry) {
            if ($entry->isMalformed) {
                return [
                    new SyncPreviewFinding(
                        code: SyncPreviewFindingCode::MalformedImageDeclaration,
                        subject: $aggregate->productId,
                    ),
                ];
            }
        }

        return [];
    }

    private function compilationMetadataIncompleteFinding(string $subject): SyncPreviewFinding
    {
        return new SyncPreviewFinding(
            code: SyncPreviewFindingCode::AdobeCreateAttributeMetadataIncomplete,
            subject: $subject,
        );
    }

    private function attributeSetInvalidFinding(int $attributeSetId): SyncPreviewFinding
    {
        return new SyncPreviewFinding(
            code: SyncPreviewFindingCode::AttributeSetInvalid,
            subject: (string) $attributeSetId,
        );
    }

    private function resolveAttributeSetIdFromSemanticResult(
        AdobeProductExportSemanticResult $semanticResult,
    ): ?int {
        foreach ($semanticResult->operations as $operation) {
            if (! in_array($operation->operation, ['configurable_parent', 'simple_product', 'simple_child'], true)) {
                continue;
            }

            $attributeSetId = $operation->context['attribute_set_id'] ?? null;

            if (is_int($attributeSetId) && $attributeSetId > 0) {
                return $attributeSetId;
            }

            if (is_string($attributeSetId) && ctype_digit($attributeSetId) && (int) $attributeSetId > 0) {
                return (int) $attributeSetId;
            }
        }

        return null;
    }

    private function simpleCreateSubject(
        AdobeProductExportSemanticResult $semanticResult,
        ProductExecutionAggregate $aggregate,
    ): string {
        foreach ($semanticResult->operations as $operation) {
            if ($operation->operation !== 'simple_product') {
                continue;
            }

            $sku = $operation->context['sku'] ?? null;

            if (is_string($sku) && $sku !== '') {
                return $sku;
            }
        }

        return $aggregate->productId;
    }

    private function configurableParentSubject(AdobeProductExportSemanticResult $semanticResult): string
    {
        foreach ($semanticResult->operations as $operation) {
            if ($operation->operation !== 'configurable_parent') {
                continue;
            }

            $sku = $operation->context['sku'] ?? null;

            if (is_string($sku) && $sku !== '') {
                return $sku;
            }

            $productId = $operation->context['product_id'] ?? null;

            if (is_int($productId) || (is_string($productId) && $productId !== '')) {
                return (string) $productId;
            }
        }

        return 'configurable_parent';
    }

    private function configurableChildSubject(
        AdobeProductExportSemanticResult $semanticResult,
        string $variantId,
    ): string {
        foreach ($semanticResult->operations as $operation) {
            if (! in_array($operation->operation, ['simple_product', 'simple_child'], true)) {
                continue;
            }

            $operationVariantId = $operation->context['variant_id'] ?? null;

            if ((string) $operationVariantId !== $variantId) {
                continue;
            }

            $sku = $operation->context['sku'] ?? null;

            if (is_string($sku) && $sku !== '') {
                return $sku;
            }
        }

        return $variantId;
    }

    private function validationFinding(
        AdobeSimpleProductCreateValidationResult $validation,
        AdobeProductExportExecutionMetadata $metadata,
        string $subjectSku,
    ): ?SyncPreviewFinding {
        if ($validation->ready) {
            return null;
        }

        $code = SyncPreviewFindingCode::tryFrom($validation->reasonCode);
        if ($code === null) {
            throw new \LogicException(
                "Adobe create validation reason [{$validation->reasonCode}] has no SyncPreviewFindingCode counterpart.",
            );
        }

        $labels = [];
        foreach ($validation->attributeCodes as $attributeCode) {
            $label = $metadata->attributes[$attributeCode]->defaultFrontendLabel ?? null;
            $labels[] = is_string($label) && $label !== '' ? $label : $attributeCode;
        }

        return new SyncPreviewFinding(
            code: $code,
            subject: $subjectSku,
            context: [
                'attribute_codes' => implode(',', $validation->attributeCodes),
                'attribute_labels' => implode(', ', $labels),
            ],
        );
    }

    private function isConfigurablePath(AdobeProductExportSemanticResult $semanticResult): bool
    {
        foreach ($semanticResult->operations as $operation) {
            if ($operation->operation === 'configurable_parent') {
                return true;
            }
        }

        return false;
    }

    private function isSimpleCreatePath(
        string $workspaceId,
        string $connectorAccountId,
        AdobeProductExportSemanticResult $semanticResult,
    ): bool {
        $variantId = $this->simpleVariantId($semanticResult);

        if ($variantId === null) {
            return false;
        }

        $lookup = $this->linkGuard->resolveTrustedVariantLinkBySubject(
            $workspaceId,
            $connectorAccountId,
            $variantId,
        );

        return ! $lookup->isTrusted() && ! $lookup->isAmbiguous();
    }

    private function simpleVariantId(AdobeProductExportSemanticResult $semanticResult): ?string
    {
        foreach ($semanticResult->operations as $operation) {
            if ($operation->operation !== 'simple_product') {
                continue;
            }

            $variantId = $operation->context['variant_id'] ?? null;

            if (is_int($variantId) && $variantId > 0) {
                return (string) $variantId;
            }

            if (is_string($variantId) && ctype_digit($variantId)) {
                return $variantId;
            }
        }

        return null;
    }

    private function configurableProductId(AdobeProductExportSemanticResult $semanticResult): ?int
    {
        foreach ($semanticResult->operations as $operation) {
            if ($operation->operation !== 'configurable_parent') {
                continue;
            }

            $productId = $operation->context['product_id'] ?? null;

            if (is_int($productId) && $productId > 0) {
                return $productId;
            }

            if (is_string($productId) && ctype_digit($productId)) {
                return (int) $productId;
            }
        }

        return null;
    }

    public static function isBlockingCreateFinding(SyncPreviewFinding $finding): bool
    {
        return match ($finding->code) {
            SyncPreviewFindingCode::AdobeCreateRequiredAttributesMissing,
            SyncPreviewFindingCode::AdobeCreateAttributeOptionInvalid,
            SyncPreviewFindingCode::AdobeCreateAttributeSetUnavailable,
            SyncPreviewFindingCode::AdobeCreateAttributeMetadataIncomplete,
            SyncPreviewFindingCode::AttributeSetInvalid => true,
            SyncPreviewFindingCode::MalformedImageCollection,
            SyncPreviewFindingCode::MalformedImageDeclaration => false,
            default => false,
        };
    }

    public static function isWarningCreateFinding(SyncPreviewFinding $finding): bool
    {
        return match ($finding->code) {
            SyncPreviewFindingCode::MalformedImageCollection,
            SyncPreviewFindingCode::MalformedImageDeclaration => true,
            default => false,
        };
    }
}
