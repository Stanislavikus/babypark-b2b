<?php

namespace App\Filament\Pages\Sync\Concerns;

use App\Enums\RemoteCatalog\RemoteCatalogImportDisposition;
use App\Models\ConnectorAccount;
use App\Models\RemoteCatalogSnapshotItem;
use App\Models\User;
use App\Services\Connectors\AdobeRemoteCatalogProjectionService;
use App\Services\RemoteCatalog\Import\RemoteCatalogImportAuthorization;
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

        if (($status['status'] ?? 'none') === 'done') {
            $this->remoteCatalogImportWizard = 'done';
            $this->refreshProjectionState($account->fresh());
        }

        if (($status['status'] ?? 'none') === 'failed') {
            $this->remoteCatalogImportWizard = 'done';
        }
    }

    public function finishRemoteCatalogImportWizard(): void
    {
        $workspace = $this->resolveSyncDataSetupLandingWorkspace();
        $account = $this->resolveAccount($this->accountId);
        app(RemoteCatalogImportRunService::class)->clearRun($workspace, $account);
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
        $user = Auth::user();

        return $user instanceof User
            && app(RemoteCatalogImportAuthorization::class)->canImport(
                $user,
                $this->resolveSyncDataSetupLandingWorkspace(),
            );
    }

    public function remoteCatalogCreatableCount(): int
    {
        return count($this->creatableSnapshotItemIdsForCurrentTable());
    }

    public function remoteCatalogImportPollActive(): bool
    {
        return $this->remoteCatalogImportWizard === 'running'
            && ($this->remoteCatalogImportRunStatus['status'] ?? 'running') === 'running';
    }

    public function importDispositionForRecord(RemoteCatalogSnapshotItem $record): RemoteCatalogImportDisposition
    {
        return $this->importDispositionMap()[(string) $record->id]
            ?? RemoteCatalogImportDisposition::Unsupported;
    }

    public function isImportSelectableRecord(RemoteCatalogSnapshotItem $record): bool
    {
        return $this->importDispositionForRecord($record)->isImportable();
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
        if (! isset($this->importDispositionCache)) {
            $workspace = $this->resolveSyncDataSetupLandingWorkspace();
            $items = $this->remoteCatalogTableQueryForImportCounts()->limit(5000)->get();
            $this->importDispositionCache = app(RemoteCatalogImportRunService::class)->classifyItems($workspace, $items);
        }

        return $this->importDispositionCache;
    }

    /** @var array<string, RemoteCatalogImportDisposition>|null */
    private ?array $importDispositionCache = null;

    /** @return list<string> */
    protected function creatableSnapshotItemIdsForCurrentTable(?int $limit = null): array
    {
        $ids = [];
        foreach ($this->importDispositionMap() as $id => $disposition) {
            if ($disposition === RemoteCatalogImportDisposition::Creatable) {
                $ids[] = $id;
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
}
