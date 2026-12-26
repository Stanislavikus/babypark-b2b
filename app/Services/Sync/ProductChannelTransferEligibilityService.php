<?php

namespace App\Services\Sync;

use App\Enums\EntityTrust\EntityTrustReadinessStatus;
use App\Enums\SyncPreviewOutcome;
use App\Models\ConnectorAccount;
use App\Models\Product;
use App\Models\SyncRun;
use App\Models\SyncRunItem;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Connectors\ProductExportFieldOwnershipResolver;
use App\Services\Sync\EntityTrust\AdobeProductEntityTrustLinkReadinessProjector;
use App\Support\Sync\ProductChannel\ProductChannelTransferEligibilitySummary;

final class ProductChannelTransferEligibilityService
{
    public function __construct(
        private readonly AdobeProductEntityTrustLinkReadinessProjector $entityTrustProjector,
        private readonly ProductExportFieldOwnershipResolver $fieldOwnershipResolver,
    ) {}

    /**
     * @param  list<int|string>  $productIds
     */
    public function summarize(
        User $actor,
        Workspace $workspace,
        ConnectorAccount $account,
        string $syncConfigurationId,
        ?string $displayedPreviewRunId,
        array $productIds,
    ): ProductChannelTransferEligibilitySummary {
        $normalizedIds = array_values(array_unique(array_filter(
            array_map(static fn ($id): string => (string) $id, $productIds),
            static fn (string $id): bool => $id !== '',
        )));

        if ($normalizedIds === [] || $displayedPreviewRunId === null) {
            return new ProductChannelTransferEligibilitySummary(
                selected: count($normalizedIds),
                transferable: 0,
                skippedNotReady: count($normalizedIds),
                skippedNeedsTrust: 0,
                skippedInactive: 0,
            );
        }

        $previewRun = SyncRun::withoutWorkspaceScope()
            ->where('workspace_id', $workspace->id)
            ->where('id', $displayedPreviewRunId)
            ->first();

        if ($previewRun === null) {
            return new ProductChannelTransferEligibilitySummary(
                selected: count($normalizedIds),
                transferable: 0,
                skippedNotReady: count($normalizedIds),
                skippedNeedsTrust: 0,
                skippedInactive: 0,
            );
        }

        $itemsByProduct = SyncRunItem::withoutWorkspaceScope()
            ->where('workspace_id', $workspace->id)
            ->where('sync_run_id', $previewRun->id)
            ->whereIn('product_id', $normalizedIds)
            ->get()
            ->keyBy(static fn (SyncRunItem $item): string => (string) $item->product_id);

        $trustItems = $this->entityTrustProjector->projectForTransferEligibility(
            $actor,
            $workspace,
            $account,
            $normalizedIds,
        );
        $trustByProduct = collect($trustItems)->keyBy(static fn ($item): string => (string) $item->productId);

        $transferable = [];
        $skippedNotReady = 0;
        $skippedNeedsTrust = 0;

        foreach ($normalizedIds as $productId) {
            $item = $itemsByProduct->get($productId);

            if (! $item instanceof SyncRunItem) {
                $skippedNotReady++;

                continue;
            }

            $outcome = $item->previewOutcome();

            if (! in_array($outcome, [SyncPreviewOutcome::Ready, SyncPreviewOutcome::Warning], true)) {
                $skippedNotReady++;

                continue;
            }

            $trust = $trustByProduct->get($productId);
            $trustStatus = $trust?->status;

            if ($trustStatus instanceof EntityTrustReadinessStatus
                && in_array($trustStatus, [
                    EntityTrustReadinessStatus::InitialLinkRequired,
                    EntityTrustReadinessStatus::ReconfirmationRequired,
                    EntityTrustReadinessStatus::RelinkReviewRequired,
                ], true)
            ) {
                $skippedNeedsTrust++;

                continue;
            }

            $transferable[] = $productId;
        }

        $skippedInactive = 0;

        if ($transferable !== []) {
            $candidates = Product::withoutWorkspaceScope()
                ->where('workspace_id', $workspace->id)
                ->whereIn('id', $transferable)
                ->where(function ($query): void {
                    $query->where('is_active', false)
                        ->orWhere('lifecycle_status', 'draft');
                })
                ->with('dataSource')
                ->get();

            foreach ($candidates as $product) {
                if (! $this->fieldOwnershipResolver->platformWrites($product, 'status')) {
                    continue;
                }

                $skippedInactive++;
            }
        }

        return new ProductChannelTransferEligibilitySummary(
            selected: count($normalizedIds),
            transferable: count($transferable),
            skippedNotReady: $skippedNotReady,
            skippedNeedsTrust: $skippedNeedsTrust,
            skippedInactive: (int) $skippedInactive,
            transferableProductIds: $transferable,
        );
    }
}
