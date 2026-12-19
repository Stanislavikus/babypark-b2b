<?php

namespace App\Support\Connectors\AdobePaaS\RemoteCatalog;

use App\Enums\SyncDataDomain;
use App\Models\ConnectorAccount;
use App\Models\RemoteCatalogSnapshot;
use App\Services\Connectors\AdobeProductCategoryCatalogueReconciler;
use App\Services\Connectors\RemoteCatalogScanService;
use App\Services\Sync\AdobeRemoteCatalogDeletedLinkCandidateVerifier;
use App\Support\Connectors\AdobePaaS\AdobePaaSRequestContextFactory;
use App\Support\Connectors\AdobePaaS\EntityTrust\AdobeConnectorAccountTargetSnapshot;
use App\Support\Connectors\AdobePaaS\EntityTrust\AdobeConnectorAccountTargetSnapshotResolver;
use App\Support\Connectors\RemoteCatalog\RemoteCatalogItemCandidate;
use App\Support\Connectors\RemoteCatalog\RemoteCatalogItemCategoryCandidate;
use Throwable;

final class AdobeRemoteCatalogScanner
{
    public function __construct(
        private readonly AdobePaaSRequestContextFactory $contextFactory,
        private readonly AdobeConnectorAccountTargetSnapshotResolver $targetResolver,
        private readonly AdobeRemoteCatalogEnumerator $enumerator,
        private readonly AdobeRemoteCatalogCategoryCatalogueReader $categoryCatalogueReader,
        private readonly AdobeProductCategoryCatalogueReconciler $categoryCatalogueReconciler,
        private readonly AdobeRemoteCatalogBrandProjectionResolver $brandProjectionResolver,
        private readonly RemoteCatalogScanService $scanService,
        private readonly AdobeRemoteCatalogDeletedLinkCandidateVerifier $deletedLinkCandidateVerifier,
    ) {}

    public function scan(ConnectorAccount $account, ?string $executionToken = null): RemoteCatalogSnapshot
    {
        $account = $this->freshAccount($account);
        $context = $this->contextFactory->create((string) $account->workspace_id, (string) $account->id);
        $target = $this->targetResolver->resolve($account);
        $boundary = $this->enumerator->captureBoundary($context);
        $scan = $this->scanService->begin(
            $account,
            SyncDataDomain::Products,
            $target->toEnvelopeArray(),
            $boundary->totalCount,
            $executionToken,
        );

        try {
            $categoryPaths = [];
            $brandProjection = null;

            try {
                $categoryCatalogue = $this->categoryCatalogueReader->readCatalogue($context);
                $this->categoryCatalogueReconciler->reconcile($account, $target, $categoryCatalogue);
                $categoryPaths = $categoryCatalogue->paths();
            } catch (AdobeRemoteCatalogReadException) {
                // Category catalogue is independently fail-soft for Product scan projection.
                // The last successful persisted catalogue remains authoritative for merchant selection.
                $categoryPaths = [];
            }

            if ($boundary->totalCount > 0) {
                $brandProjection = $this->brandProjectionResolver->resolve($account);
            }

            $received = $this->enumerator->enumerateWithinBoundary(
                $context,
                $boundary,
                function (array $items) use ($scan, $categoryPaths, $brandProjection): void {
                    $this->scanService->append(
                        $scan,
                        array_map(
                            static function (AdobeRemoteCatalogItem $item) use ($categoryPaths, $brandProjection): RemoteCatalogItemCandidate {
                                $brand = $brandProjection?->project($item->customAttributes);

                                return new RemoteCatalogItemCandidate(
                                    remoteIdentifier: (string) $item->entityId,
                                    sku: $item->sku,
                                    name: $item->name,
                                    remoteType: $item->typeId,
                                    remoteStatus: $item->status,
                                    externalAttributeSetId: $item->attributeSetId,
                                    remoteUpdatedAt: $item->updatedAt,
                                    thumbnailLocator: $item->thumbnailLocator,
                                    providerBrandFieldKey: $brand['field_key'] ?? null,
                                    providerBrandValue: $brand['value'] ?? null,
                                    providerBrandLabel: $brand['label'] ?? null,
                                    categories: array_map(
                                        static fn (AdobeRemoteCatalogCategoryLink $link): RemoteCatalogItemCategoryCandidate => new RemoteCatalogItemCategoryCandidate(
                                            externalCategoryId: $link->categoryId,
                                            categoryPath: $categoryPaths[$link->categoryId] ?? null,
                                            position: $link->position,
                                        ),
                                        $item->categoryLinks,
                                    ),
                                );
                            },
                            $items,
                        ),
                    );
                },
            );

            if ($received !== $boundary->totalCount) {
                throw new AdobeRemoteCatalogReadException('Adobe remote catalogue received count does not match the captured boundary.');
            }

            $this->assertTargetUnchanged($account, $target);

            $snapshot = $this->scanService->publish($scan);
            $this->deletedLinkCandidateVerifier->verifyAfterSuccessfulPublish($account, $snapshot);

            return $snapshot;
        } catch (Throwable $exception) {
            $failureCode = $exception instanceof AdobeRemoteCatalogTargetChangedException
                ? 'target_changed_during_scan'
                : 'remote_catalog_enumeration_failed';

            $this->scanService->fail($scan, $failureCode, $exception->getMessage());

            throw $exception;
        }
    }

    private function freshAccount(ConnectorAccount $account): ConnectorAccount
    {
        return ConnectorAccount::withoutWorkspaceScope()
            ->where('workspace_id', $account->workspace_id)
            ->whereKey($account->id)
            ->firstOrFail();
    }

    private function assertTargetUnchanged(
        ConnectorAccount $account,
        AdobeConnectorAccountTargetSnapshot $capturedTarget,
    ): void {
        $fresh = $this->freshAccount($account);
        $currentTarget = $this->targetResolver->resolve($fresh);

        if (! $capturedTarget->equals($currentTarget)) {
            throw new AdobeRemoteCatalogTargetChangedException(
                'Adobe remote catalogue target changed while the scan was running.',
            );
        }
    }
}
