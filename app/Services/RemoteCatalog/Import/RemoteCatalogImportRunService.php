<?php

namespace App\Services\RemoteCatalog\Import;

use App\Enums\RemoteCatalog\RemoteCatalogImportDisposition;
use App\Jobs\RemoteCatalog\ApplyRemoteCatalogImportJob;
use App\Models\ConnectorAccount;
use App\Models\RemoteCatalogSnapshotItem;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Connectors\AdobeRemoteCatalogProjectionService;
use App\Support\RemoteCatalog\Import\AdobeRemoteCatalogImportLineFactory;
use App\Support\RemoteCatalog\Import\RemoteCatalogImportRowResult;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

final class RemoteCatalogImportRunService
{
    public const MAX_ITEMS_PER_RUN = 50;

    public const PROGRESS_STALE_SECONDS = 600;

    public function __construct(
        private readonly RemoteCatalogImportAuthorization $authorization,
        private readonly RemoteCatalogImportClassifier $classifier,
        private readonly AdobeRemoteCatalogImportLineFactory $lineFactory,
        private readonly RemoteCatalogImportRowExecutor $rowExecutor,
    ) {}

    /**
     * @param  list<string>  $snapshotItemIds
     * @return array{
     *   creatable: list<array{id: string, sku: string, name: string, brand_unresolved: bool}>,
     *   skipped_exists: list<array{id: string, sku: string, name: string}>,
     *   creatable_count: int,
     *   skipped_exists_count: int,
     * }
     */
    public function buildPreview(Workspace $workspace, Collection $items, array $snapshotItemIds): array
    {
        $skus = $items
            ->map(fn (RemoteCatalogSnapshotItem $item): string => trim((string) $item->sku))
            ->filter(static fn (string $sku): bool => $sku !== '')
            ->unique()
            ->values()
            ->all();

        $skuIndex = RemoteCatalogImportSkuIndex::build($workspace, $skus);
        $brandResolver = app()->makeWith(RemoteCatalogImportBrandResolver::class, ['workspace' => $workspace]);

        $creatable = [];
        $skippedExists = [];

        foreach ($items as $item) {
            if (! in_array((string) $item->id, $snapshotItemIds, true)) {
                continue;
            }

            $line = $this->lineFactory->fromSnapshotItem($item);
            $disposition = $this->classifier->classify($line, (bool) $item->getAttribute('is_linked'), $skuIndex);
            $displayName = $line->name !== '' ? $line->name : $line->sku;

            if ($disposition === RemoteCatalogImportDisposition::Creatable) {
                [, $brandUnresolved] = $brandResolver->resolveBrandId($line->providerBrandLabel);
                $creatable[] = [
                    'id' => (string) $item->id,
                    'sku' => $line->sku,
                    'name' => $displayName,
                    'brand_unresolved' => $brandUnresolved && $line->providerBrandLabel !== null,
                ];
            }

            if (in_array($disposition, [
                RemoteCatalogImportDisposition::ExistsInPlatform,
                RemoteCatalogImportDisposition::Ambiguous,
                RemoteCatalogImportDisposition::DraftInPlatform,
                RemoteCatalogImportDisposition::ArchivedInPlatform,
            ], true)) {
                $skippedExists[] = [
                    'id' => (string) $item->id,
                    'sku' => $line->sku,
                    'name' => $displayName,
                ];
            }
        }

        return [
            'creatable' => $creatable,
            'skipped_exists' => $skippedExists,
            'creatable_count' => count($creatable),
            'skipped_exists_count' => count($skippedExists),
        ];
    }

    /**
     * @param  list<string>  $snapshotItemIds
     */
    public function dispatchRun(
        User $actor,
        Workspace $workspace,
        ConnectorAccount $account,
        array $snapshotItemIds,
    ): void {
        $this->authorization->assertCanImport($actor, $workspace);
        $snapshotItemIds = array_values(array_unique(array_filter(
            $snapshotItemIds,
            static fn (mixed $id): bool => is_string($id) && $id !== '',
        )));

        if ($snapshotItemIds === []) {
            throw new RuntimeException(__('product_channels.remote_catalog.import.errors.empty_selection'));
        }

        if (count($snapshotItemIds) > self::MAX_ITEMS_PER_RUN) {
            throw new RuntimeException(__('product_channels.remote_catalog.import.errors.too_many_items', [
                'max' => self::MAX_ITEMS_PER_RUN,
            ]));
        }

        $status = $this->reconcileInterruptedRun($workspace, $account);
        if (($status['status'] ?? 'none') === 'running') {
            throw new RuntimeException(__('product_channels.remote_catalog.import.errors.running'));
        }

        $items = $this->loadItems($workspace, $account, $snapshotItemIds);
        $this->assertAllCreatable($workspace, $items);

        $now = now()->toIso8601String();
        Cache::put($this->stateKey($workspace, $account), [
            'status' => 'running',
            'interrupted' => false,
            'started_at' => $now,
            'finished_at' => null,
            'progress_at' => $now,
            'actor_id' => (string) $actor->getAuthIdentifier(),
            'item_ids' => $snapshotItemIds,
            'progress' => [
                'processed' => 0,
                'total' => count($snapshotItemIds),
                'created' => 0,
                'failed' => 0,
            ],
            'rows' => [],
        ], now()->addDay());

        ApplyRemoteCatalogImportJob::dispatch(
            (string) $workspace->id,
            (string) $actor->getAuthIdentifier(),
            (string) $account->id,
        );
    }

    public function run(User $actor, Workspace $workspace, ConnectorAccount $account): void
    {
        $this->authorization->assertCanImport($actor, $workspace);

        $lock = Cache::lock($this->lockKey($workspace, $account), 3600);
        if (! $lock->get()) {
            throw new RuntimeException(__('product_channels.remote_catalog.import.errors.parallel'));
        }

        try {
            $state = Cache::get($this->stateKey($workspace, $account));
            if (! is_array($state) || ($state['status'] ?? null) !== 'running') {
                return;
            }

            $itemIds = is_array($state['item_ids'] ?? null) ? $state['item_ids'] : [];
            $items = $this->loadItems($workspace, $account, $itemIds);
            $rows = is_array($state['rows'] ?? null) ? $state['rows'] : [];
            $progress = is_array($state['progress'] ?? null) ? $state['progress'] : [
                'processed' => 0,
                'total' => count($itemIds),
                'created' => 0,
                'failed' => 0,
            ];

            $brandResolver = app()->makeWith(RemoteCatalogImportBrandResolver::class, ['workspace' => $workspace]);

            foreach ($items as $item) {
                $result = $this->rowExecutor->execute($actor, $workspace, $account, $item, $brandResolver);
                $rows[] = $this->serializeRowResult($result);
                $progress['processed'] = (int) ($progress['processed'] ?? 0) + 1;

                if ($result->outcome === RemoteCatalogImportRowResult::OUTCOME_CREATED_LINKED) {
                    $progress['created'] = (int) ($progress['created'] ?? 0) + 1;
                } elseif ($result->outcome !== RemoteCatalogImportRowResult::OUTCOME_SKIPPED_EXISTS) {
                    $progress['failed'] = (int) ($progress['failed'] ?? 0) + 1;
                }

                Cache::put($this->stateKey($workspace, $account), [
                    ...$state,
                    'progress' => $progress,
                    'rows' => $rows,
                    'progress_at' => now()->toIso8601String(),
                ], now()->addDay());
            }

            Cache::put($this->stateKey($workspace, $account), [
                ...$state,
                'status' => 'done',
                'finished_at' => now()->toIso8601String(),
                'progress_at' => now()->toIso8601String(),
                'progress' => $progress,
                'rows' => $rows,
            ], now()->addDay());
        } finally {
            $lock->release();
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function runStatus(Workspace $workspace, ConnectorAccount $account): array
    {
        $state = $this->reconcileInterruptedRun($workspace, $account);

        return [
            'status' => (string) ($state['status'] ?? 'none'),
            'interrupted' => (bool) ($state['interrupted'] ?? false),
            'progress' => is_array($state['progress'] ?? null) ? $state['progress'] : [
                'processed' => 0,
                'total' => 0,
                'created' => 0,
                'failed' => 0,
            ],
            'rows' => is_array($state['rows'] ?? null) ? $state['rows'] : [],
            'started_at' => $state['started_at'] ?? null,
            'finished_at' => $state['finished_at'] ?? null,
        ];
    }

    public function clearRun(Workspace $workspace, ConnectorAccount $account): void
    {
        Cache::forget($this->stateKey($workspace, $account));
    }

    /**
     * @param  list<string>  $snapshotItemIds
     */
    private function loadItems(Workspace $workspace, ConnectorAccount $account, array $snapshotItemIds): Collection
    {
        $projection = app(AdobeRemoteCatalogProjectionService::class);
        $snapshot = $projection->currentSnapshot($account);

        return $projection->itemsQuery($account, $snapshot)
            ->whereIn('remote_catalog_snapshot_items.id', $snapshotItemIds)
            ->orderBy('remote_catalog_snapshot_items.name')
            ->get();
    }

    /**
     * @return array<string, mixed>
     */
    private function reconcileInterruptedRun(Workspace $workspace, ConnectorAccount $account): array
    {
        $key = $this->stateKey($workspace, $account);
        $state = Cache::get($key);
        if (! is_array($state) || ($state['status'] ?? '') !== 'running' || ! $this->isHeartbeatStale($state)) {
            return is_array($state) ? $state : ['status' => 'none'];
        }

        $lock = Cache::lock($this->lockKey($workspace, $account), 3600);
        if (! $lock->get()) {
            return $state;
        }

        try {
            $state = Cache::get($key);
            if (! is_array($state) || ($state['status'] ?? '') !== 'running' || ! $this->isHeartbeatStale($state)) {
                return is_array($state) ? $state : ['status' => 'none'];
            }

            $finishedAt = now()->toIso8601String();
            $next = [
                ...$state,
                'status' => 'failed',
                'interrupted' => true,
                'finished_at' => $finishedAt,
                'progress_at' => $finishedAt,
            ];
            Cache::put($key, $next, now()->addDay());

            return $next;
        } finally {
            $lock->release();
        }
    }

    /**
     * @param  array<string, mixed>  $state
     */
    private function isHeartbeatStale(array $state): bool
    {
        $heartbeat = $state['progress_at'] ?? $state['started_at'] ?? null;
        if (! is_string($heartbeat) || trim($heartbeat) === '') {
            return false;
        }

        return now()->greaterThan(Carbon::parse($heartbeat)->addSeconds(self::PROGRESS_STALE_SECONDS));
    }

    private function assertAllCreatable(Workspace $workspace, Collection $items): void
    {
        $skus = $items
            ->map(fn (RemoteCatalogSnapshotItem $item): string => trim((string) $item->sku))
            ->filter(static fn (string $sku): bool => $sku !== '')
            ->unique()
            ->values()
            ->all();
        $skuIndex = RemoteCatalogImportSkuIndex::build($workspace, $skus);

        foreach ($items as $item) {
            $line = $this->lineFactory->fromSnapshotItem($item);
            $disposition = $this->classifier->classify($line, (bool) $item->getAttribute('is_linked'), $skuIndex);
            if ($disposition !== RemoteCatalogImportDisposition::Creatable) {
                throw new RuntimeException(__('product_channels.remote_catalog.import.errors.not_creatable'));
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeRowResult(RemoteCatalogImportRowResult $result): array
    {
        return [
            'snapshot_item_id' => $result->snapshotItemId,
            'sku' => $result->sku,
            'name' => $result->name,
            'outcome' => $result->outcome,
            'product_id' => $result->productId,
            'message_key' => $result->messageKey,
            'message_replace' => $result->messageReplace,
            'failure_code' => $result->failureCode,
        ];
    }

    public function invalidateDispositionCache(?string $cacheKey): void
    {
        if (is_string($cacheKey) && $cacheKey !== '') {
            Cache::forget($cacheKey);
        }
    }

    private function stateKey(Workspace $workspace, ConnectorAccount $account): string
    {
        return 'remote-catalog-import:state:'.$workspace->id.':'.$account->id;
    }

    private function lockKey(Workspace $workspace, ConnectorAccount $account): string
    {
        return 'remote-catalog-import:lock:'.$workspace->id.':'.$account->id;
    }

    /**
     * @param  Collection<int, RemoteCatalogSnapshotItem>  $items
     */
    public function classifyItems(Workspace $workspace, Collection $items): array
    {
        $skus = $items
            ->map(fn (RemoteCatalogSnapshotItem $item): string => trim((string) $item->sku))
            ->filter(static fn (string $sku): bool => $sku !== '')
            ->unique()
            ->values()
            ->all();
        $skuIndex = RemoteCatalogImportSkuIndex::build($workspace, $skus);
        $map = [];

        foreach ($items as $item) {
            $line = $this->lineFactory->fromSnapshotItem($item);
            $map[(string) $item->id] = $this->classifier->classify(
                $line,
                (bool) $item->getAttribute('is_linked'),
                $skuIndex,
            );
        }

        return $map;
    }
}
