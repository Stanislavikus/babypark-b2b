<?php

namespace App\Support\Connectors\AdobePaaS\Command;

use App\Support\Connectors\AdobePaaS\AdobePaaSAccessRejectionEvidence;
use App\Support\Connectors\AdobePaaS\AdobePaaSRequestContext;
use App\Support\Connectors\AdobePaaS\AdobePaaSRequestContextFactory;
use App\Support\Connectors\Transport\ConnectorHttpResult;

/**
 * Future stock/qty writes must consult {@see ProductExportFieldOwnershipResolver}
 * before sending stockItems or qty payloads to Magento.
 */
final class AdobeProductStockSimpleWriteExecutor
{
    public function __construct(
        private readonly AdobePaaSRequestContextFactory $contextFactory,
        private readonly AdobeProductRemoteStateClient $remoteStateClient,
        private readonly AdobeProductRemoteStateComparator $comparator,
    ) {}

    public function execute(
        string $workspaceId,
        string $connectorAccountId,
        int $trustedEntityId,
        AdobeProductDesiredState $desiredState,
    ): AdobeProductSimpleCommandResult {
        return $this->executeWithPolicy(
            $workspaceId,
            $connectorAccountId,
            $trustedEntityId,
            $desiredState,
            preserveObservedName: false,
            requireMediaRoleLabelMaterializationSafety: false,
        );
    }

    public function executeConfigurableChild(
        string $workspaceId,
        string $connectorAccountId,
        int $trustedEntityId,
        AdobeProductDesiredState $desiredState,
    ): AdobeProductSimpleCommandResult {
        return $this->executeWithPolicy(
            $workspaceId,
            $connectorAccountId,
            $trustedEntityId,
            $desiredState,
            preserveObservedName: true,
            requireMediaRoleLabelMaterializationSafety: true,
        );
    }

    public function preflightConfigurableChild(
        string $workspaceId,
        string $connectorAccountId,
        int $trustedEntityId,
        AdobeProductDesiredState $desiredState,
    ): ?AdobeProductSimpleCommandResult {
        $context = $this->contextFactory->create($workspaceId, $connectorAccountId);
        $read = $this->remoteStateClient->getProductWithContext($context, $desiredState->sku);

        if ($read->classification === AdobeProductRemoteGetClassification::TrustedKnownMissing) {
            return $this->knownNotApplied('linked_remote_product_missing', $desiredState->sku, $read->classification);
        }

        if ($read->classification !== AdobeProductRemoteGetClassification::Found || $read->observedState === null) {
            return $this->unknownOrAmbiguous('stock_pre_read_untrusted_or_failed', $desiredState->sku, $read->classification);
        }

        if ($read->observedState->entityId !== $trustedEntityId) {
            return $this->knownNotApplied('identity_mismatch', $desiredState->sku, $read->classification);
        }

        if ($read->observedState->typeId !== 'simple') {
            return $this->knownNotApplied('remote_product_type_mismatch', $desiredState->sku, $read->classification);
        }

        if ($read->mediaRoleLabelMaterializationSafe !== true) {
            return $this->knownNotApplied(
                'configurable_child_media_role_label_side_effect_not_safe',
                $desiredState->sku,
                $read->classification,
            );
        }

        return null;
    }

    private function executeWithPolicy(
        string $workspaceId,
        string $connectorAccountId,
        int $trustedEntityId,
        AdobeProductDesiredState $desiredState,
        bool $preserveObservedName,
        bool $requireMediaRoleLabelMaterializationSafety,
    ): AdobeProductSimpleCommandResult {
        $context = $this->contextFactory->create($workspaceId, $connectorAccountId);
        $preRead = $this->remoteStateClient->getProductWithContext($context, $desiredState->sku);

        if ($preRead->classification === AdobeProductRemoteGetClassification::TrustedKnownMissing) {
            return $this->knownNotApplied(
                'linked_remote_product_missing',
                $desiredState->sku,
                $preRead->classification,
            );
        }

        $observed = $preRead->observedState;

        if ($preRead->classification !== AdobeProductRemoteGetClassification::Found || $observed === null) {
            return $this->unknownOrAmbiguous(
                'stock_pre_read_untrusted_or_failed',
                $desiredState->sku,
                $preRead->classification,
            );
        }

        if ($observed->entityId !== $trustedEntityId) {
            return $this->knownNotApplied(
                'identity_mismatch',
                $desiredState->sku,
                $preRead->classification,
            );
        }

        if ($desiredState->typeId !== 'simple' || $observed->typeId !== 'simple') {
            return $this->knownNotApplied(
                'remote_product_type_mismatch',
                $desiredState->sku,
                $preRead->classification,
            );
        }

        if ($requireMediaRoleLabelMaterializationSafety
            && $preRead->mediaRoleLabelMaterializationSafe !== true
        ) {
            return $this->knownNotApplied(
                'configurable_child_media_role_label_side_effect_not_safe',
                $desiredState->sku,
                $preRead->classification,
            );
        }

        if ($preserveObservedName && $desiredState->name !== $observed->name) {
            $desiredState = new AdobeProductDesiredState(
                productVariantId: $desiredState->productVariantId,
                sku: $desiredState->sku,
                name: $observed->name,
                attributeSetId: $desiredState->attributeSetId,
                typeId: $desiredState->typeId,
                status: $desiredState->status,
                visibility: $desiredState->visibility,
                price: $desiredState->price,
                priceCurrency: $desiredState->priceCurrency,
                weight: $desiredState->weight,
                customAttributes: $desiredState->customAttributes,
                clearedCustomAttributeKeys: $desiredState->clearedCustomAttributeKeys,
                customAttributeClearIntents: $desiredState->customAttributeClearIntents,
                writeStatus: $desiredState->writeStatus,
            );
        }

        $certifiedClearPayloads = $this->certifiedCustomAttributeClearPayloads($desiredState, $observed);

        if ($certifiedClearPayloads === null) {
            return $this->knownNotApplied(
                'stock_custom_attribute_clear_not_certified',
                $desiredState->sku,
                $preRead->classification,
            );
        }

        if ($this->comparator->controlledStateMatchesForProductUpdate($desiredState, $observed)
            && $this->clearPostconditionsSatisfied($desiredState, $observed)
        ) {
            return $this->knownApplied(
                'stock_state_already_matches',
                $desiredState->sku,
                $preRead->classification,
            );
        }

        $writeState = $this->withCertifiedClearPayloads($desiredState, $certifiedClearPayloads);

        [$writeHttp, $writeTransportException] = $this->remoteStateClient->putProduct(
            $context,
            $writeState,
        );

        if ($writeTransportException !== null || $writeHttp === null) {
            return $this->reconcileAfterAttempt(
                $context,
                $trustedEntityId,
                $desiredState,
                'stock_write_transport_ambiguous',
            );
        }

        $accessClassification = $this->writeAccessClassification($writeHttp);

        if ($accessClassification === AdobeProductWriteAccessClassification::PermissionDenied) {
            return $this->knownNotApplied(
                'stock_write_permission_denied',
                $desiredState->sku,
                $preRead->classification,
                consequentialWriteAttempts: 1,
                writeAccessClassification: $accessClassification,
            );
        }

        if ($writeHttp->statusCode >= 200 && $writeHttp->statusCode < 300) {
            return $this->reconcileAfterAttempt(
                $context,
                $trustedEntityId,
                $desiredState,
                'stock_write_postcondition_unverified',
                writeAccessClassification: $accessClassification,
            );
        }

        return $this->reconcileAfterAttempt(
            $context,
            $trustedEntityId,
            $desiredState,
            'stock_write_http_rejected_or_failed',
            writeAccessClassification: $accessClassification,
        );
    }

    private function reconcileAfterAttempt(
        AdobePaaSRequestContext $context,
        int $trustedEntityId,
        AdobeProductDesiredState $desiredState,
        string $fallbackReasonCode,
        ?AdobeProductWriteAccessClassification $writeAccessClassification = null,
    ): AdobeProductSimpleCommandResult {
        $reconciled = $this->remoteStateClient->getProductWithContext($context, $desiredState->sku);
        $observed = $reconciled->observedState;

        if ($reconciled->classification === AdobeProductRemoteGetClassification::Found && $observed !== null) {
            if ($observed->entityId !== $trustedEntityId || $observed->typeId !== 'simple') {
                return $this->unknownOrAmbiguous(
                    'stock_post_write_identity_mismatch',
                    $desiredState->sku,
                    $reconciled->classification,
                    consequentialWriteAttempts: 1,
                    reconciliationGetAttempts: 1,
                    writeAccessClassification: $writeAccessClassification,
                );
            }

            if ($this->comparator->controlledStateMatchesForProductUpdate($desiredState, $observed)
                && $this->clearPostconditionsSatisfied($desiredState, $observed)
            ) {
                return $this->knownApplied(
                    'stock_write_verified',
                    $desiredState->sku,
                    $reconciled->classification,
                    consequentialWriteAttempts: 1,
                    reconciliationGetAttempts: 1,
                    writeAccessClassification: $writeAccessClassification,
                );
            }
        }

        return $this->unknownOrAmbiguous(
            $fallbackReasonCode,
            $desiredState->sku,
            $reconciled->classification,
            consequentialWriteAttempts: 1,
            reconciliationGetAttempts: 1,
            writeAccessClassification: $writeAccessClassification,
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    private function certifiedCustomAttributeClearPayloads(
        AdobeProductDesiredState $desiredState,
        AdobeProductObservedState $observedState,
    ): ?array {
        $intentsByCode = [];

        foreach ($desiredState->customAttributeClearIntents as $intent) {
            $intentsByCode[$intent->attributeCode] = $intent;
        }

        $payloads = [];

        foreach ($desiredState->clearedCustomAttributeKeys as $attributeCode) {
            if (! array_key_exists($attributeCode, $observedState->customAttributes)) {
                continue;
            }

            $intent = $intentsByCode[$attributeCode] ?? null;

            if (! $intent instanceof AdobeProductCustomAttributeClearIntent
                || $intent->isRequired !== false
            ) {
                return null;
            }

            if ($intent->scope === 'store'
                && in_array($intent->frontendInput, ['text', 'textarea', 'date'], true)
            ) {
                $payloads[$attributeCode] = '';

                continue;
            }

            if ($intent->scope === 'global' && $intent->frontendInput === 'select') {
                $payloads[$attributeCode] = null;

                continue;
            }

            return null;
        }

        return $payloads;
    }

    /**
     * @param  array<string, mixed>  $clearPayloads
     */
    private function withCertifiedClearPayloads(
        AdobeProductDesiredState $desiredState,
        array $clearPayloads,
    ): AdobeProductDesiredState {
        if ($clearPayloads === []) {
            return $desiredState;
        }

        return new AdobeProductDesiredState(
            productVariantId: $desiredState->productVariantId,
            sku: $desiredState->sku,
            name: $desiredState->name,
            attributeSetId: $desiredState->attributeSetId,
            typeId: $desiredState->typeId,
            status: $desiredState->status,
            visibility: $desiredState->visibility,
            price: $desiredState->price,
            priceCurrency: $desiredState->priceCurrency,
            weight: $desiredState->weight,
            customAttributes: array_merge($desiredState->customAttributes, $clearPayloads),
            clearedCustomAttributeKeys: $desiredState->clearedCustomAttributeKeys,
            customAttributeClearIntents: $desiredState->customAttributeClearIntents,
            writeStatus: $desiredState->writeStatus,
        );
    }

    private function clearPostconditionsSatisfied(
        AdobeProductDesiredState $desiredState,
        AdobeProductObservedState $observedState,
    ): bool {
        foreach ($desiredState->clearedCustomAttributeKeys as $attributeCode) {
            if (array_key_exists($attributeCode, $observedState->customAttributes)) {
                return false;
            }
        }

        return true;
    }

    private function writeAccessClassification(ConnectorHttpResult $httpResult): ?AdobeProductWriteAccessClassification
    {
        if (! in_array($httpResult->statusCode, [401, 403], true)) {
            return null;
        }

        if (AdobePaaSAccessRejectionEvidence::hasStructuredResourceDenial($httpResult->body)) {
            return AdobeProductWriteAccessClassification::PermissionDenied;
        }

        return AdobeProductWriteAccessClassification::AccessRejectedUndetermined;
    }

    private function knownApplied(
        string $reasonCode,
        string $subjectSku,
        ?AdobeProductRemoteGetClassification $remoteGetClassification,
        int $consequentialWriteAttempts = 0,
        int $reconciliationGetAttempts = 0,
        ?AdobeProductWriteAccessClassification $writeAccessClassification = null,
    ): AdobeProductSimpleCommandResult {
        return $this->result(
            AdobeProductAppliedStateKnowledge::KnownApplied,
            $reasonCode,
            $subjectSku,
            $remoteGetClassification,
            $consequentialWriteAttempts,
            $reconciliationGetAttempts,
            $writeAccessClassification,
        );
    }

    private function knownNotApplied(
        string $reasonCode,
        string $subjectSku,
        ?AdobeProductRemoteGetClassification $remoteGetClassification,
        int $consequentialWriteAttempts = 0,
        int $reconciliationGetAttempts = 0,
        ?AdobeProductWriteAccessClassification $writeAccessClassification = null,
    ): AdobeProductSimpleCommandResult {
        return $this->result(
            AdobeProductAppliedStateKnowledge::KnownNotApplied,
            $reasonCode,
            $subjectSku,
            $remoteGetClassification,
            $consequentialWriteAttempts,
            $reconciliationGetAttempts,
            $writeAccessClassification,
        );
    }

    private function unknownOrAmbiguous(
        string $reasonCode,
        string $subjectSku,
        ?AdobeProductRemoteGetClassification $remoteGetClassification,
        int $consequentialWriteAttempts = 0,
        int $reconciliationGetAttempts = 0,
        ?AdobeProductWriteAccessClassification $writeAccessClassification = null,
    ): AdobeProductSimpleCommandResult {
        return $this->result(
            AdobeProductAppliedStateKnowledge::UnknownOrAmbiguous,
            $reasonCode,
            $subjectSku,
            $remoteGetClassification,
            $consequentialWriteAttempts,
            $reconciliationGetAttempts,
            $writeAccessClassification,
        );
    }

    private function result(
        AdobeProductAppliedStateKnowledge $appliedStateKnowledge,
        string $reasonCode,
        string $subjectSku,
        ?AdobeProductRemoteGetClassification $remoteGetClassification,
        int $consequentialWriteAttempts,
        int $reconciliationGetAttempts,
        ?AdobeProductWriteAccessClassification $writeAccessClassification,
    ): AdobeProductSimpleCommandResult {
        return new AdobeProductSimpleCommandResult(
            $appliedStateKnowledge,
            new AdobeProductCommandSafeEvidence(
                reasonCode: $reasonCode,
                subjectSku: $subjectSku,
                remoteGetClassification: $remoteGetClassification,
                consequentialWriteAttempts: $consequentialWriteAttempts,
                reconciliationGetAttempts: $reconciliationGetAttempts,
                externalRecordLinkPersisted: false,
                ownershipTrustSatisfied: true,
                writeAccessClassification: $writeAccessClassification,
            ),
        );
    }
}
