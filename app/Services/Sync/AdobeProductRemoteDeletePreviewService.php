<?php

namespace App\Services\Sync;

use App\Models\Product;
use App\Support\Connectors\AdobePaaS\AdobePaaSRequestContext;
use App\Support\Connectors\AdobePaaS\AdobePaaSRequestContextFactory;
use App\Support\Connectors\AdobePaaS\Command\AdobeConfigurableRemoteOptionStateReader;
use App\Support\Connectors\AdobePaaS\Command\AdobeProductRemoteDeleteSubjectResolver;
use App\Support\Connectors\AdobePaaS\Command\AdobeProductRemoteGetClassification;
use App\Support\Connectors\AdobePaaS\Command\AdobeProductRemoteStateClient;

final class AdobeProductRemoteDeletePreviewService
{
    public function __construct(
        private readonly AdobeProductRemoteDeleteSubjectResolver $subjectResolver,
        private readonly AdobePaaSRequestContextFactory $contextFactory,
        private readonly AdobeProductRemoteStateClient $remoteStateClient,
        private readonly AdobeConfigurableRemoteOptionStateReader $childReader,
    ) {}

    public function preview(
        string $workspaceId,
        string $connectorAccountId,
        Product $product,
    ): AdobeProductRemoteDeletePreview {
        $resolution = $this->subjectResolver->resolve($workspaceId, $connectorAccountId, $product);

        if ($resolution->ambiguous) {
            return $this->blockedPreview($resolution->reasonCode ?? 'ambiguous_subject');
        }

        if (! $resolution->isResolved() || $resolution->subject === null) {
            return $this->blockedPreview($resolution->reasonCode ?? 'trusted_link_required');
        }

        $subject = $resolution->subject;
        $context = $this->contextFactory->create($workspaceId, $connectorAccountId);
        $read = $this->remoteStateClient->getProductWithContext($context, $subject->sku);

        if ($read->classification === AdobeProductRemoteGetClassification::TrustedKnownMissing) {
            return new AdobeProductRemoteDeletePreview(
                sku: $subject->sku,
                name: null,
                entityId: $this->parseEntityId((string) $subject->link->external_record_discriminator),
                status: null,
                typeId: null,
                configurableChildCount: null,
                warningKeys: ['product_channels.workbench.remote_delete.warnings.already_absent'],
            );
        }

        if ($read->classification !== AdobeProductRemoteGetClassification::Found || $read->observedState === null) {
            return $this->blockedPreview('remote_delete_preflight_get_untrusted', $subject->sku);
        }

        $trustedEntityId = $this->parseEntityId((string) $subject->link->external_record_discriminator);

        if ($trustedEntityId === null || $read->observedState->entityId !== $trustedEntityId) {
            return $this->blockedPreview('remote_delete_entity_id_mismatch', $subject->sku);
        }

        $warnings = [];

        if ($subject->isConfigurableParent || $read->observedState->typeId === 'configurable') {
            $warnings[] = 'product_channels.workbench.remote_delete.warnings.configurable_children_remain';
            $childCount = $this->countConfigurableChildren($context, $subject->sku);

            return new AdobeProductRemoteDeletePreview(
                sku: $subject->sku,
                name: $read->observedState->name,
                entityId: $read->observedState->entityId,
                status: $read->observedState->status,
                typeId: $read->observedState->typeId,
                configurableChildCount: $childCount,
                warningKeys: $warnings,
            );
        }

        if ($subject->isConfigurableChild) {
            $warnings[] = 'product_channels.workbench.remote_delete.warnings.child_removed_from_family';
        }

        return new AdobeProductRemoteDeletePreview(
            sku: $subject->sku,
            name: $read->observedState->name,
            entityId: $read->observedState->entityId,
            status: $read->observedState->status,
            typeId: $read->observedState->typeId,
            configurableChildCount: null,
            warningKeys: $warnings,
        );
    }

    private function countConfigurableChildren(AdobePaaSRequestContext $context, string $parentSku): ?int
    {
        [$childrenResult] = $this->remoteStateClient->getConfigurableChildren($context, $parentSku);
        $skus = $this->childReader->readChildSkus($childrenResult);

        return $skus === null ? null : count($skus);
    }

    private function blockedPreview(string $reasonCode, ?string $sku = null): AdobeProductRemoteDeletePreview
    {
        return new AdobeProductRemoteDeletePreview(
            sku: $sku ?? '—',
            name: null,
            entityId: null,
            status: null,
            typeId: null,
            configurableChildCount: null,
            warningKeys: [],
            blockingReasonCode: $reasonCode,
        );
    }

    private function parseEntityId(string $discriminator): ?int
    {
        if (preg_match('/^[1-9][0-9]*$/', $discriminator) !== 1) {
            return null;
        }

        $entityId = (int) $discriminator;

        return (string) $entityId === $discriminator ? $entityId : null;
    }
}
