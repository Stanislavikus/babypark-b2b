<?php

namespace App\Services\Sync\EntityTrust;

use App\Enums\EntityTrust\EntityTrustReadinessStatus;
use App\Enums\SyncSemanticOperation;
use App\Models\ConnectorAccount;
use App\Models\ExternalRecordLink;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\ProductVariantAxis;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Sync\SyncConfigurationLookupService;
use App\Services\Sync\SyncPreviewConfigurationSnapshotBuilder;
use App\Support\Connectors\AdobePaaS\AdobeProductExportRunMetadataPreparer;
use App\Support\Connectors\AdobePaaS\Command\AdobeProductExternalRecordLinkGuard;
use App\Support\Connectors\AdobePaaS\Semantic\AdobeProductExportSemanticPlanner;
use App\Support\Sync\EntityTrust\EntityTrustLinkReadinessItem;
use App\Support\Sync\Preview\ProductExecutionAggregateBuilder;
use App\Support\Sync\Preview\ProductVariantExecutionSlice;
use Illuminate\Support\Collection;

final class AdobeProductEntityTrustLinkReadinessProjector
{
    public function __construct(
        private readonly AdobeProductEntityTrustAuthorizationService $authorization,
        private readonly SyncConfigurationLookupService $configurationLookup,
        private readonly ProductExecutionAggregateBuilder $aggregateBuilder,
        private readonly SyncPreviewConfigurationSnapshotBuilder $snapshotBuilder,
        private readonly AdobeProductExportRunMetadataPreparer $metadataPreparer,
        private readonly AdobeProductExportSemanticPlanner $semanticPlanner,
        private readonly AdobeProductExternalRecordLinkGuard $linkGuard,
    ) {}

    /**
     * @return list<EntityTrustLinkReadinessItem>
     */
    public function projectForAccount(
        User $actor,
        Workspace $workspace,
        string $connectorAccountId,
    ): array {
        if (! $this->authorization->canReviewOrConfirm($actor, $workspace)) {
            return [];
        }

        $account = ConnectorAccount::withoutWorkspaceScope()
            ->where('workspace_id', $workspace->id)
            ->where('id', $connectorAccountId)
            ->where('is_enabled', true)
            ->first();

        if ($account === null) {
            return [];
        }

        $configuration = $this->configurationLookup->findProductsDefaultContext($account);

        if ($configuration === null) {
            return [];
        }

        $products = Product::withoutWorkspaceScope()
            ->where('workspace_id', $workspace->id)
            ->where('is_active', true)
            ->orderBy('id')
            ->get();

        $snapshot = $this->snapshotBuilder->build($configuration, SyncSemanticOperation::Export);
        unset(
            $snapshot['adobe_product_classifications'],
            $snapshot['adobe_product_classification_revision'],
        );

        $metadata = $this->metadataPreparer->prepareMetadata(
            $workspace->id,
            $account->id,
            $snapshot,
        );

        $items = [];

        foreach ($products as $product) {
            $items[] = $this->projectProduct(
                $account,
                $product,
                $snapshot,
                $metadata,
            );
        }

        return $items;
    }

    /**
     * Lightweight trust projection for channel workbench counts (no live Adobe metadata fetch).
     *
     * @param  list<int|string>  $productIds
     * @return list<EntityTrustLinkReadinessItem>
     */
    public function projectForTransferEligibility(
        User $actor,
        Workspace $workspace,
        ConnectorAccount $account,
        array $productIds,
    ): array {
        if (! $this->authorization->canReviewOrConfirm($actor, $workspace)) {
            return [];
        }

        $normalizedIds = array_values(array_unique(array_filter(
            array_map(static fn ($id): string => (string) $id, $productIds),
            static fn (string $id): bool => $id !== '',
        )));

        if ($normalizedIds === []) {
            return [];
        }

        $variantsByProductId = ProductVariant::withoutWorkspaceScope()
            ->where('workspace_id', $workspace->id)
            ->whereIn('product_id', $normalizedIds)
            ->where('is_active', true)
            ->orderBy('id')
            ->get()
            ->groupBy(static fn (ProductVariant $variant): string => (string) $variant->product_id);

        $configurableProductIds = ProductVariantAxis::withoutWorkspaceScope()
            ->where('workspace_id', $workspace->id)
            ->whereIn('product_id', $normalizedIds)
            ->distinct()
            ->pluck('product_id')
            ->map(static fn ($id): string => (string) $id)
            ->flip();

        $variantIds = $variantsByProductId
            ->flatten()
            ->map(static fn (ProductVariant $variant): int => (int) $variant->id)
            ->unique()
            ->values()
            ->all();

        $links = ExternalRecordLink::withoutWorkspaceScope()
            ->where('workspace_id', $workspace->id)
            ->where('connector_account_id', $account->id)
            ->where(function ($query) use ($normalizedIds, $variantIds): void {
                $query->whereIn('product_id', $normalizedIds);

                if ($variantIds !== []) {
                    $query->orWhereIn('product_variant_id', $variantIds);
                }
            })
            ->get();

        /** @var Collection<string, Collection<int, ExternalRecordLink>> $parentLinksByProductId */
        $parentLinksByProductId = $links
            ->whereNotNull('product_id')
            ->groupBy(static fn (ExternalRecordLink $link): string => (string) $link->product_id);

        /** @var Collection<string, Collection<int, ExternalRecordLink>> $variantLinksByVariantId */
        $variantLinksByVariantId = $links
            ->whereNotNull('product_variant_id')
            ->groupBy(static fn (ExternalRecordLink $link): string => (string) $link->product_variant_id);

        $products = Product::withoutWorkspaceScope()
            ->where('workspace_id', $workspace->id)
            ->whereIn('id', $normalizedIds)
            ->orderBy('id')
            ->get();

        $items = [];

        foreach ($products as $product) {
            $productId = (string) $product->id;
            /** @var Collection<int, ProductVariant> $variants */
            $variants = $variantsByProductId->get($productId, collect());

            if ($variants->isEmpty()) {
                $items[] = new EntityTrustLinkReadinessItem(
                    productId: $productId,
                    productName: $product->name,
                    primarySku: null,
                    status: EntityTrustReadinessStatus::NoAction,
                    isConfigurableFamily: false,
                );

                continue;
            }

            $isConfigurable = $configurableProductIds->has($productId) || $variants->count() > 1;

            $items[] = $this->projectLinkStatusesFromVariants(
                $account,
                $product,
                $variants,
                $isConfigurable,
                $parentLinksByProductId->get($productId, collect()),
                $variantLinksByVariantId,
            );
        }

        return $items;
    }

    private function projectProduct(
        ConnectorAccount $account,
        Product $product,
        array $snapshot,
        $metadata,
    ): EntityTrustLinkReadinessItem {
        $aggregates = $this->aggregateBuilder->buildForProductIds(
            $account->workspace_id,
            [(string) $product->id],
            $snapshot,
            (string) $account->id,
        );

        if ($aggregates === []) {
            return new EntityTrustLinkReadinessItem(
                productId: (string) $product->id,
                productName: $product->name,
                primarySku: null,
                status: EntityTrustReadinessStatus::NoAction,
                isConfigurableFamily: false,
            );
        }

        $aggregate = $aggregates[0];
        $semantic = $this->semanticPlanner->evaluate($aggregate, $snapshot, $metadata);
        $isConfigurable = $this->hasConfigurableParent($semantic);

        return $this->projectLinkStatuses(
            $account,
            $product,
            $aggregate,
            $isConfigurable,
            collect(),
            collect(),
        );
    }

    /**
     * @param  Collection<int, ProductVariant>  $variants
     * @param  Collection<int, ExternalRecordLink>  $parentLinks
     * @param  Collection<string, Collection<int, ExternalRecordLink>>  $variantLinksByVariantId
     */
    private function projectLinkStatusesFromVariants(
        ConnectorAccount $account,
        Product $product,
        Collection $variants,
        bool $isConfigurable,
        Collection $parentLinks,
        Collection $variantLinksByVariantId,
    ): EntityTrustLinkReadinessItem {
        $aggregateLike = (object) [
            'variants' => $variants->map(static fn (ProductVariant $variant): object => (object) [
                'variantId' => $variant->id,
                'sku' => $variant->sku,
            ])->all(),
        ];

        return $this->projectLinkStatuses(
            $account,
            $product,
            $aggregateLike,
            $isConfigurable,
            $parentLinks,
            $variantLinksByVariantId,
        );
    }

    /**
     * @param  Collection<int, ExternalRecordLink>  $parentLinks
     * @param  Collection<string, Collection<int, ExternalRecordLink>>  $variantLinksByVariantId
     */
    private function projectLinkStatuses(
        ConnectorAccount $account,
        Product $product,
        $aggregate,
        bool $isConfigurable,
        ?Collection $parentLinks = null,
        ?Collection $variantLinksByVariantId = null,
    ): EntityTrustLinkReadinessItem {
        $parentLinks ??= collect();
        $variantLinksByVariantId ??= collect();
        if ($isConfigurable) {
            $parentLookup = $parentLinks->isNotEmpty()
                ? $this->linkGuard->resolveTrustedParentLinkFromLinks($parentLinks)
                : $this->linkGuard->resolveTrustedParentLinkBySubject(
                    $account->workspace_id,
                    $account->id,
                    $product->id,
                );

            if ($parentLookup->isAmbiguous()) {
                return new EntityTrustLinkReadinessItem(
                    productId: (string) $product->id,
                    productName: $product->name,
                    primarySku: null,
                    status: EntityTrustReadinessStatus::RelinkReviewRequired,
                    isConfigurableFamily: true,
                );
            }

            $childStatuses = [];

            foreach ($aggregate->variants as $variantSlice) {
                $variantLinkCollection = $variantLinksByVariantId->get((string) $variantSlice->variantId, collect());
                $variantLookup = $variantLinkCollection->isNotEmpty()
                    ? $this->linkGuard->resolveTrustedVariantLinkFromLinks($variantLinkCollection)
                    : $this->linkGuard->resolveTrustedVariantLinkBySubject(
                        $account->workspace_id,
                        $account->id,
                        (string) $variantSlice->variantId,
                    );

                if ($variantLookup->isAmbiguous()) {
                    return new EntityTrustLinkReadinessItem(
                        productId: (string) $product->id,
                        productName: $product->name,
                        primarySku: $this->variantSku($variantSlice),
                        status: EntityTrustReadinessStatus::RelinkReviewRequired,
                        isConfigurableFamily: true,
                    );
                }

                $childStatuses[] = $variantLookup->isTrusted();
            }

            if (! $parentLookup->isTrusted() || in_array(false, $childStatuses, true)) {
                if (! $this->configurableFamilyHasAnyLinkRecord(
                    $account,
                    $product,
                    $aggregate,
                    $parentLinks,
                    $variantLinksByVariantId,
                )) {
                    return new EntityTrustLinkReadinessItem(
                        productId: (string) $product->id,
                        productName: $product->name,
                        primarySku: $this->variantSku($aggregate->variants[0]),
                        status: EntityTrustReadinessStatus::NoAction,
                        isConfigurableFamily: true,
                    );
                }

                return new EntityTrustLinkReadinessItem(
                    productId: (string) $product->id,
                    productName: $product->name,
                    primarySku: $this->variantSku($aggregate->variants[0]),
                    status: EntityTrustReadinessStatus::InitialLinkRequired,
                    isConfigurableFamily: true,
                );
            }

            return new EntityTrustLinkReadinessItem(
                productId: (string) $product->id,
                productName: $product->name,
                primarySku: $parentLookup->link?->external_identifier,
                status: EntityTrustReadinessStatus::AlreadyConfirmed,
                isConfigurableFamily: true,
            );
        }

        $variant = $aggregate->variants[0] ?? null;

        if ($variant === null) {
            return new EntityTrustLinkReadinessItem(
                productId: (string) $product->id,
                productName: $product->name,
                primarySku: null,
                status: EntityTrustReadinessStatus::NoAction,
                isConfigurableFamily: false,
            );
        }

        $variantLinkCollection = $variantLinksByVariantId->get((string) $variant->variantId, collect());
        $lookup = $variantLinkCollection->isNotEmpty()
            ? $this->linkGuard->resolveTrustedVariantLinkFromLinks($variantLinkCollection)
            : $this->linkGuard->resolveTrustedVariantLinkBySubject(
                $account->workspace_id,
                $account->id,
                (string) $variant->variantId,
            );

        if ($lookup->isAmbiguous()) {
            return new EntityTrustLinkReadinessItem(
                productId: (string) $product->id,
                productName: $product->name,
                primarySku: $this->variantSku($variant),
                status: EntityTrustReadinessStatus::RelinkReviewRequired,
                isConfigurableFamily: false,
            );
        }

        if (! $lookup->isTrusted()) {
            $hasAnyLink = $variantLinkCollection->isNotEmpty()
                || $this->linkGuard->hasAnyVariantLinkBySubject(
                    $account->workspace_id,
                    $account->id,
                    (string) $variant->variantId,
                );

            if (! $hasAnyLink) {
                return new EntityTrustLinkReadinessItem(
                    productId: (string) $product->id,
                    productName: $product->name,
                    primarySku: $this->variantSku($variant),
                    status: EntityTrustReadinessStatus::NoAction,
                    isConfigurableFamily: false,
                );
            }

            return new EntityTrustLinkReadinessItem(
                productId: (string) $product->id,
                productName: $product->name,
                primarySku: $this->variantSku($variant),
                status: EntityTrustReadinessStatus::InitialLinkRequired,
                isConfigurableFamily: false,
            );
        }

        return new EntityTrustLinkReadinessItem(
            productId: (string) $product->id,
            productName: $product->name,
            primarySku: $this->variantSku($variant),
            status: EntityTrustReadinessStatus::AlreadyConfirmed,
            isConfigurableFamily: false,
        );
    }

    /**
     * @param  Collection<int, ExternalRecordLink>  $parentLinks
     * @param  Collection<string, Collection<int, ExternalRecordLink>>  $variantLinksByVariantId
     */
    private function configurableFamilyHasAnyLinkRecord(
        ConnectorAccount $account,
        Product $product,
        object $aggregate,
        Collection $parentLinks,
        Collection $variantLinksByVariantId,
    ): bool {
        if ($parentLinks->isNotEmpty()) {
            return true;
        }

        if ($this->linkGuard->hasAnyParentLinkBySubject(
            $account->workspace_id,
            $account->id,
            $product->id,
        )) {
            return true;
        }

        foreach ($aggregate->variants as $variantSlice) {
            $variantId = (string) $variantSlice->variantId;
            $variantLinkCollection = $variantLinksByVariantId->get($variantId, collect());

            if ($variantLinkCollection->isNotEmpty()) {
                return true;
            }

            if ($this->linkGuard->hasAnyVariantLinkBySubject(
                $account->workspace_id,
                $account->id,
                $variantId,
            )) {
                return true;
            }
        }

        return false;
    }

    private function variantSku(object $slice): ?string
    {
        if (isset($slice->sku) && is_string($slice->sku) && $slice->sku !== '') {
            return $slice->sku;
        }

        if (! isset($slice->variantId)) {
            return null;
        }

        if ($slice instanceof ProductVariantExecutionSlice) {
            return ProductVariant::withoutWorkspaceScope()->find($slice->variantId)?->sku;
        }

        return ProductVariant::withoutWorkspaceScope()->find((int) $slice->variantId)?->sku;
    }

    private function hasConfigurableParent($semantic): bool
    {
        foreach ($semantic->operations as $operation) {
            if ($operation->operation === 'configurable_parent') {
                return true;
            }
        }

        return false;
    }
}
