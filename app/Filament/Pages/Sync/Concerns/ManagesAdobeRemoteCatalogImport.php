<?php

namespace App\Filament\Pages\Sync\Concerns;

use App\Enums\RemoteCatalog\RemoteCatalogImportDisposition;
use App\Models\ConnectorAccount;
use App\Models\RemoteCatalogSnapshotItem;
use App\Models\User;
use App\Services\Connectors\AdobeRemoteCatalogProjectionService;
use App\Services\RemoteCatalog\Import\RemoteCatalogImportAuthorization;
use App\Services\RemoteCatalog\Import\RemoteCatalogImportDispatchException;
use App\Services\RemoteCatalog\Import\RemoteCatalogImportDispositionCache;
use App\Services\RemoteCatalog\Import\RemoteCatalogImportRunService;
use Filament\Notifications\Notification;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Locked;

trait ManagesAdobeRemoteCatalogImport
{
    #[Locked]
    public string $remoteCatalogImportWizard = 'closed';

    /** @var list<string> */
    public array $remoteCatalogImportSelection = [];

    public ?string $remoteCatalogImportCardFilter = null;

    /** @var array<string, mixed> */
    public array $remoteCatalogImportPreview = [];

    /** @var array<string, mixed> */
    public array $remoteCatalogImportRunStatus = [];

    public function setRemoteCatalogImportCardFilter(?string $filter): void
    {
        if ($this->remoteCatalogImportCardFilter === $filter) {
            $this->remoteCatalogImportCardFilter = null;
        } else {
            $this->remoteCatalogImportCardFilter = $filter;
        }

        $this->forgetImportDispositionCache();
        $this->resetTable();
    }

    public function openRemoteCatalogImportDialog(?string $snapshotItemId = null): void
    {
        if (! $this->canRemoteCatalogImport()) {
            abort(403);
        }

        if (is_string($snapshotItemId) && $snapshotItemId !== '') {
            $this->remoteCatalogImportSelection = [$snapshotItemId];
        } elseif ($this->remoteCatalogImportSelection === []) {
            $this->remoteCatalogImportSelection = $this->creatableSnapshotItemIdsForCurrentTable(
                limit: RemoteCatalogImportRunService::MAX_ITEMS_PER_RUN,
            );
        }

        $workspace = $this->resolveSyncDataSetupLandingWorkspace();
        $account = $this->resolveAccount($this->accountId);
        $items = $this->loadImportItemsForSelection($account);
        $this->remoteCatalogImportPreview = app(RemoteCatalogImportRunService::class)->buildPreview(
            $workspace,
            $items,
            $this->remoteCatalogImportSelection,
        );
        $this->remoteCatalogImportWizard = 'dialog';
    }

    public function openRemoteCatalogImportPreview(): void
    {
        if (! $this->canRemoteCatalogImport()) {
            abort(403);
        }

        $workspace = $this->resolveSyncDataSetupLandingWorkspace();
        $account = $this->resolveAccount($this->accountId);
        $items = $this->loadImportItemsForSelection($account);
        $this->remoteCatalogImportPreview = app(RemoteCatalogImportRunService::class)->buildPreview(
            $workspace,
            $items,
            $this->remoteCatalogImportSelection,
        );
        $this->remoteCatalogImportWizard = 'preview';
    }

    public function backFromRemoteCatalogImportPreview(): void
    {
        $this->remoteCatalogImportWizard = 'dialog';
    }

    public function startRemoteCatalogImport(): void
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        if (! $this->canRemoteCatalogImport()) {
            abort(403);
        }

        $workspace = $this->resolveSyncDataSetupLandingWorkspace();
        $account = $this->resolveAccount($this->accountId);

        try {
            app(RemoteCatalogImportRunService::class)->dispatchRun(
                $user,
                $workspace,
                $account,
                $this->remoteCatalogImportSelection,
            );
        } catch (AuthorizationException) {
            abort(403);
        } catch (RemoteCatalogImportDispatchException $exception) {
            $runService = app(RemoteCatalogImportRunService::class);
            $isRunning = ($runService->runStatus($workspace, $account)['status'] ?? 'none') === 'running';

            $notification = Notification::make()
                ->title(__('product_channels.remote_catalog.import.errors.title'))
                ->body($exception->getMessage());

            if ($isRunning) {
                $notification->warning()->send();
                $this->remoteCatalogImportWizard = 'running';
                $this->refreshRemoteCatalogImportRunStatus();

                return;
            }

            $notification->danger()->send();
            $this->forgetImportDispositionCache();
            $this->remoteCatalogImportWizard = 'closed';
            $this->remoteCatalogImportSelection = [];
            $this->remoteCatalogImportPreview = [];
            $this->resetTable();

            return;
        }

        $this->remoteCatalogImportWizard = 'running';
        $this->refreshRemoteCatalogImportRunStatus();
    }

    public function refreshRemoteCatalogImportRunStatus(): void
    {
        $account = $this->resolveAccount($this->accountId);
        $workspace = $this->resolveSyncDataSetupLandingWorkspace();
        $status = app(RemoteCatalogImportRunService::class)->runStatus($workspace, $account);
        $this->remoteCatalogImportRunStatus = $status;

        if (in_array($status['status'] ?? 'none', ['done', 'failed'], true)) {
            $this->remoteCatalogImportWizard = 'done';
            $this->forgetImportDispositionCache();
            if (($status['status'] ?? 'none') === 'done') {
                $this->refreshProjectionState($account->fresh());
            }
        }
    }

    public function finishRemoteCatalogImportWizard(): void
    {
        $workspace = $this->resolveSyncDataSetupLandingWorkspace();
        $account = $this->resolveAccount($this->accountId);
        app(RemoteCatalogImportRunService::class)->clearRun($workspace, $account);
        $this->forgetImportDispositionCache();
        $this->remoteCatalogImportWizard = 'closed';
        $this->remoteCatalogImportSelection = [];
        $this->remoteCatalogImportPreview = [];
        $this->remoteCatalogImportRunStatus = [];
        $this->resetTable();
    }

    public function importAllCreatableFromFilteredTable(): void
    {
        $this->remoteCatalogImportSelection = $this->creatableSnapshotItemIdsForCurrentTable(
            limit: RemoteCatalogImportRunService::MAX_ITEMS_PER_RUN,
        );
        $this->openRemoteCatalogImportDialog();
    }

    public function canRemoteCatalogImport(): bool
    {
        if ($this->remoteCatalogCanImportMemo !== null) {
            return $this->remoteCatalogCanImportMemo;
        }

        $user = Auth::user();
        $this->remoteCatalogCanImportMemo = $user instanceof User
            && app(RemoteCatalogImportAuthorization::class)->canImport(
                $user,
                $this->resolveSyncDataSetupLandingWorkspace(),
            );

        return $this->remoteCatalogCanImportMemo;
    }

    public function remoteCatalogCreatableCount(): int
    {
        return $this->resolvedImportDispositionBundle()['creatable_count'];
    }

    public function remoteCatalogImportPollActive(): bool
    {
        return $this->remoteCatalogImportWizard === 'running'
            && ($this->remoteCatalogImportRunStatus['status'] ?? 'running') === 'running';
    }

    public function importDispositionForRecord(RemoteCatalogSnapshotItem $record): RemoteCatalogImportDisposition
    {
        return $this->resolvedImportDispositionBundle()['map'][(string) $record->id]
            ?? RemoteCatalogImportDisposition::Unsupported;
    }

    public function isImportSelectableRecord(RemoteCatalogSnapshotItem $record): bool
    {
        return $this->importDispositionForRecord($record)->isImportable();
    }

    public function importDispositionBadgeLabel(RemoteCatalogImportDisposition $disposition): ?string
    {
        $key = match ($disposition) {
            RemoteCatalogImportDisposition::ExistsInPlatform => 'product_channels.remote_catalog.import.disposition.exists_in_platform',
            RemoteCatalogImportDisposition::Ambiguous => 'product_channels.remote_catalog.import.disposition.ambiguous',
            RemoteCatalogImportDisposition::DraftInPlatform => 'product_channels.remote_catalog.import.disposition.draft_in_platform',
            RemoteCatalogImportDisposition::ArchivedInPlatform => 'product_channels.remote_catalog.import.disposition.archived_in_platform',
            RemoteCatalogImportDisposition::EmptySku => 'product_channels.remote_catalog.import.disposition.empty_sku',
            default => null,
        };

        return $key === null ? null : __($key);
    }

    public function importDispositionTooltip(RemoteCatalogImportDisposition $disposition): ?string
    {
        $key = match ($disposition) {
            RemoteCatalogImportDisposition::DraftInPlatform => 'product_channels.remote_catalog.import.disposition.draft_tooltip',
            RemoteCatalogImportDisposition::ArchivedInPlatform => 'product_channels.remote_catalog.import.disposition.archived_tooltip',
            RemoteCatalogImportDisposition::EmptySku => 'product_channels.remote_catalog.import.disposition.empty_sku_tooltip',
            RemoteCatalogImportDisposition::Unsupported => 'product_channels.remote_catalog.import.disposition.unsupported_tooltip',
            default => null,
        };

        return $key === null ? null : __($key);
    }

    protected function applyRemoteCatalogImportCardFilter(Builder $query): Builder
    {
        return match ($this->remoteCatalogImportCardFilter) {
            'linked' => app(AdobeRemoteCatalogProjectionService::class)->filterItemsByLinkStatus(
                $query,
                $this->resolveAccount($this->accountId),
                'linked',
            ),
            'needs_action' => app(AdobeRemoteCatalogProjectionService::class)->filterItemsByLinkStatus(
                $query,
                $this->resolveAccount($this->accountId),
                'unlinked',
            ),
            default => $query,
        };
    }

    /** @return array<string, RemoteCatalogImportDisposition> */
    protected function importDispositionMap(): array
    {
        return $this->resolvedImportDispositionBundle()['map'];
    }

    /**
     * @return array{map: array<string, RemoteCatalogImportDisposition>, creatable_count: int}
     */
    protected function resolvedImportDispositionBundle(): array
    {
        if ($this->importDispositionBundle !== null) {
            return $this->importDispositionBundle;
        }

        $workspace = $this->resolveSyncDataSetupLandingWorkspace();
        $account = $this->resolveAccount($this->accountId);
        $query = $this->getFilteredTableQuery();

        if ($query === null) {
            $this->importDispositionBundle = ['map' => [], 'creatable_count' => 0];

            return $this->importDispositionBundle;
        }

        $fingerprint = $this->importDispositionFingerprint();
        $this->importDispositionCacheKey = RemoteCatalogImportDispositionCache::cacheKey(
            $workspace,
            $account,
            $this->snapshotId,
            $fingerprint,
        );

        $this->importDispositionBundle = app(RemoteCatalogImportDispositionCache::class)->resolve(
            $workspace,
            $this->snapshotId,
            $this->importDispositionCacheKey,
            $query,
        );

        return $this->importDispositionBundle;
    }

    protected function forgetImportDispositionCache(): void
    {
        $workspace = $this->resolveSyncDataSetupLandingWorkspace();
        $account = $this->resolveAccount($this->accountId);
        app(RemoteCatalogImportRunService::class)->bumpDispositionGeneration($workspace, $account);

        $this->importDispositionCacheKey = null;
        $this->importDispositionBundle = null;
        $this->remoteCatalogCanImportMemo = null;
    }

    protected function importDispositionFingerprint(): string
    {
        return hash('sha256', json_encode([
            'card' => $this->remoteCatalogImportCardFilter,
            'filters' => $this->tableFilters ?? [],
            'search' => $this->tableSearch ?? '',
            'snapshot' => $this->snapshotId,
        ], JSON_THROW_ON_ERROR));
    }

    /** @return list<string> */
    protected function creatableSnapshotItemIdsForCurrentTable(?int $limit = null): array
    {
        $ids = [];
        foreach ($this->importDispositionMap() as $id => $disposition) {
            if ($disposition === RemoteCatalogImportDisposition::Creatable) {
                $ids[] = (string) $id;
            }
        }

        return $limit === null ? $ids : array_slice($ids, 0, $limit);
    }

    protected function storefrontUrlForRemoteItem(RemoteCatalogSnapshotItem $record): ?string
    {
        $locator = $record->storefront_locator;
        if (! is_array($locator)) {
            return null;
        }

        $urlKey = $locator['url_key'] ?? null;
        if (! is_string($urlKey) || trim($urlKey) === '') {
            return null;
        }

        $base = rtrim($this->accountBaseUrl, '/');

        return $base === '' ? null : $base.'/'.ltrim($urlKey, '/');
    }

    /** @return Collection<int, RemoteCatalogSnapshotItem> */
    private function loadImportItemsForSelection(ConnectorAccount $account): Collection
    {
        $projection = app(AdobeRemoteCatalogProjectionService::class);
        $snapshot = $projection->currentSnapshot($account);

        return $projection->itemsQuery($account, $snapshot)
            ->whereIn('remote_catalog_snapshot_items.id', $this->remoteCatalogImportSelection)
            ->orderBy('remote_catalog_snapshot_items.name')
            ->get();
    }

    protected function notifyRemoteCatalogImportLimit(): void
    {
        Notification::make()
            ->warning()
            ->title(__('product_channels.remote_catalog.import.errors.too_many_items', [
                'max' => RemoteCatalogImportRunService::MAX_ITEMS_PER_RUN,
            ]))
            ->send();
    }

    /** @var array{map: array<string, RemoteCatalogImportDisposition>, creatable_count: int}|null */
    private ?array $importDispositionBundle = null;

    private ?string $importDispositionCacheKey = null;

    private ?bool $remoteCatalogCanImportMemo = null;
}
