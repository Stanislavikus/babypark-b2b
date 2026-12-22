<?php

namespace App\Services\Sync;

use App\Enums\SyncDataDomain;
use App\Enums\SyncLiveOutcome;
use App\Enums\SyncRunMode;
use App\Enums\SyncRunStatus;
use App\Enums\SyncSemanticOperation;
use App\Models\AdobeProductCategoryAssignment;
use App\Models\ConnectorAccount;
use App\Models\ExternalRecordLink;
use App\Models\Product;
use App\Models\SyncConfiguration;
use App\Models\SyncRun;
use App\Models\SyncRunItem;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Connectors\AdobePaaS\AdobePaaSRequestContext;
use App\Support\Connectors\AdobePaaS\AdobePaaSRequestContextFactory;
use App\Support\Connectors\AdobePaaS\Command\AdobeProductRemoteGetClassification;
use App\Support\Connectors\AdobePaaS\Command\AdobeProductRemoteStateClient;
use App\Support\Connectors\AdobePaaS\RemoteCatalog\AdobeRemoteCatalogReadClient;
use App\Support\Connectors\AdobePaaS\RemoteCatalog\AdobeRemoteCatalogReadException;
use App\Support\Connectors\ConnectorAccountOperationLock;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Explicit merchant action (03-DOMAIN_MODEL E13b): lets a Product deleted in Magento be sent again as
 * a new one. Magento is only read here. Links are released only when Magento confirms that both the
 * SKU and the trusted entity_id are gone, so trust never moves to another Magento product.
 */
final class AdobeProductRepublishService
{
    public const int MAX_PRODUCTS = 50;

    public const string OPERATION = 'remote_republish_prepared';

    private const string PRESENT = 'present';

    private const string MISSING = 'missing';

    public function __construct(
        private readonly AdobeProductRemoteDeleteAuthorizationService $authorization,
        private readonly AdobePaaSRequestContextFactory $contextFactory,
        private readonly AdobeProductRemoteStateClient $remoteStateClient,
        private readonly AdobeRemoteCatalogReadClient $catalogClient,
        private readonly SyncConfigurationLookupService $configurationLookup,
    ) {}

    /** @param  list<int>  $productIds */
    public function prepare(
        User $actor,
        Workspace $workspace,
        ConnectorAccount $account,
        array $productIds,
    ): AdobeProductRepublishResult {
        if ($account->workspace_id !== $workspace->id
            || ! $this->authorization->canExecute($actor, $workspace, $account->id)) {
            throw new AuthorizationException('This action is unauthorized.');
        }

        $productIds = array_values(array_unique(array_map('intval', $productIds)));

        if (count($productIds) > self::MAX_PRODUCTS) {
            throw new InvalidArgumentException('Too many products for one republish request.');
        }

        $products = Product::withoutWorkspaceScope()
            ->where('workspace_id', $workspace->id)
            ->whereIn('id', $productIds)
            ->with(['variants' => fn ($query) => $query->withoutGlobalScopes()->where('workspace_id', $workspace->id)])
            ->orderBy('id')
            ->get();

        $configuration = $this->configurationLookup->findProductsDefaultContext($account);

        // Links are the audit trail, so nothing is released without a place to keep their record.
        if ($configuration === null || $configuration->data_domain !== SyncDataDomain::Products) {
            return $this->refuseAll($products, 'configuration_missing');
        }

        try {
            return Cache::lock(
                ConnectorAccountOperationLock::cacheKey($account->id),
                max(180, (int) config('sync_runtime.live_job_timeout_seconds')
                    + (int) config('sync_runtime.max_inflight_external_request_seconds')),
            )->block(5, fn (): AdobeProductRepublishResult => $this->prepareLocked(
                $actor,
                $workspace,
                $account,
                $configuration,
                $products,
            ));
        } catch (LockTimeoutException) {
            return $this->refuseAll($products, 'account_busy');
        }
    }

    /** @param  Collection<int, Product>  $products */
    private function prepareLocked(
        User $actor,
        Workspace $workspace,
        ConnectorAccount $account,
        SyncConfiguration $configuration,
        Collection $products,
    ): AdobeProductRepublishResult {
        $context = $this->contextFactory->create($workspace->id, $account->id);
        $release = [];
        $present = [];
        $refused = [];

        foreach ($products as $product) {
            $productId = (int) $product->id;
            $links = $this->links($workspace, $account, $product);

            if ($links->isEmpty()) {
                $refused[$productId] = 'never_transferred';

                continue;
            }

            $missing = [];

            foreach ($links as $link) {
                $state = $this->remoteState($context, $link);

                if ($state === self::MISSING) {
                    $missing[] = $link;
                } elseif ($state !== self::PRESENT) {
                    $refused[$productId] = $state;

                    continue 2;
                }
            }

            if ($missing === []) {
                $present[] = $productId;

                continue;
            }

            $release[$productId] = $missing;
        }

        $prepared = $release === []
            ? []
            : $this->release($actor, $workspace, $configuration, $release);

        foreach (array_diff(array_keys($release), $prepared) as $productId) {
            $refused[$productId] = 'link_changed';
        }

        return new AdobeProductRepublishResult($prepared, $present, $refused);
    }

    /** @return Collection<int, ExternalRecordLink> */
    private function links(Workspace $workspace, ConnectorAccount $account, Product $product): Collection
    {
        return ExternalRecordLink::withoutWorkspaceScope()
            ->where('workspace_id', $workspace->id)
            ->where('connector_account_id', $account->id)
            ->where(fn ($query) => $query
                ->where('product_id', $product->id)
                ->orWhereIn('product_variant_id', $product->variants->modelKeys()))
            ->orderBy('id')
            ->get();
    }

    /** Returns PRESENT, MISSING or the reason why the product must be left alone. */
    private function remoteState(AdobePaaSRequestContext $context, ExternalRecordLink $link): string
    {
        $sku = trim((string) $link->external_identifier);
        $entityId = (string) $link->external_record_discriminator;

        if ($sku === '' || ! $link->hasTrustedIdentity() || preg_match('/^[1-9][0-9]{0,17}$/', $entityId) !== 1) {
            return 'link_not_trusted';
        }

        $entityId = (int) $entityId;

        if ($link->product_id !== null) {
            $read = $this->remoteStateClient->getParentWithContext($context, $sku);
        } else {
            $read = $this->remoteStateClient->getProductWithContext($context, $sku);
        }

        if ($read->classification === AdobeProductRemoteGetClassification::Found && $read->observedState !== null) {
            return $read->observedState->entityId === $entityId ? self::PRESENT : 'sku_taken_by_other_product';
        }

        if ($read->classification !== AdobeProductRemoteGetClassification::TrustedKnownMissing) {
            return 'magento_unavailable';
        }

        // The SKU can be missing because it was renamed in Magento. Then the same entity still exists.
        try {
            $page = $this->catalogClient->readPage($context, $entityId - 1, $entityId, 1);
        } catch (AdobeRemoteCatalogReadException) {
            return 'magento_unavailable';
        }

        return $page->filteredTotalCount === 0 && $page->items === [] ? self::MISSING : 'sku_changed_in_magento';
    }

    /**
     * @param  array<int, list<ExternalRecordLink>>  $release
     * @return list<int>
     */
    private function release(
        User $actor,
        Workspace $workspace,
        SyncConfiguration $configuration,
        array $release,
    ): array {
        return DB::transaction(function () use ($actor, $workspace, $configuration, $release): array {
            $prepared = [];
            $run = null;

            foreach ($release as $productId => $checked) {
                $locked = ExternalRecordLink::withoutWorkspaceScope()
                    ->where('workspace_id', $workspace->id)
                    ->whereIn('id', array_map(static fn (ExternalRecordLink $link): string => (string) $link->id, $checked))
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');

                foreach ($checked as $link) {
                    $current = $locked->get($link->id);

                    if ($current === null
                        || $current->external_record_discriminator !== $link->external_record_discriminator
                        || $current->external_identifier !== $link->external_identifier) {
                        continue 2;
                    }
                }

                $assignments = AdobeProductCategoryAssignment::withoutWorkspaceScope()
                    ->where('workspace_id', $workspace->id)
                    ->whereIn('external_record_link_id', $locked->keys()->all())
                    ->orderBy('id')
                    ->get();

                $run ??= $this->createAuditRun($actor, $workspace, $configuration);

                SyncRunItem::withoutWorkspaceScope()->create([
                    'id' => (string) Str::uuid(),
                    'workspace_id' => $workspace->id,
                    'sync_run_id' => $run->id,
                    'product_id' => $productId,
                    // Nothing was sent: the product is absent in Magento until the next transfer.
                    'outcome' => SyncLiveOutcome::NotApplied->value,
                    'findings' => $locked->values()->map(fn (ExternalRecordLink $link): array => [
                        'code' => self::OPERATION,
                        'subject' => $link->external_identifier,
                        'context' => [
                            'released_link' => json_encode($link->getAttributes(), JSON_THROW_ON_ERROR),
                            'released_categories' => json_encode(
                                $assignments
                                    ->where('external_record_link_id', $link->id)
                                    ->map(static fn (AdobeProductCategoryAssignment $assignment): array => $assignment->getAttributes())
                                    ->values()
                                    ->all(),
                                JSON_THROW_ON_ERROR,
                            ),
                        ],
                    ])->all(),
                ]);

                AdobeProductCategoryAssignment::withoutWorkspaceScope()
                    ->where('workspace_id', $workspace->id)
                    ->whereIn('id', $assignments->modelKeys())
                    ->delete();
                ExternalRecordLink::withoutWorkspaceScope()
                    ->where('workspace_id', $workspace->id)
                    ->whereIn('id', $locked->keys()->all())
                    ->delete();

                $prepared[] = $productId;
            }

            return $prepared;
        });
    }

    private function createAuditRun(User $actor, Workspace $workspace, SyncConfiguration $configuration): SyncRun
    {
        return SyncRun::withoutWorkspaceScope()->create([
            'id' => (string) Str::uuid(),
            'workspace_id' => $workspace->id,
            'sync_configuration_id' => $configuration->id,
            'configuration_revision' => $configuration->configuration_revision,
            'mode' => SyncRunMode::Live,
            'semantic_operation' => SyncSemanticOperation::Export,
            'status' => SyncRunStatus::Completed,
            'initiated_by_user_id' => $actor->id,
            'configuration_snapshot' => ['merchant_manual_operation' => self::OPERATION],
            'started_at' => now(),
            'completed_at' => now(),
        ]);
    }

    /** @param  Collection<int, Product>  $products */
    private function refuseAll(Collection $products, string $reason): AdobeProductRepublishResult
    {
        return new AdobeProductRepublishResult(
            [],
            [],
            $products->mapWithKeys(static fn (Product $product): array => [(int) $product->id => $reason])->all(),
        );
    }
}
