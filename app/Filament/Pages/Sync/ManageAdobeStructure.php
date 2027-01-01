<?php

namespace App\Filament\Pages\Sync;

use App\Enums\ConnectorStructureRefreshRunStatus;
use App\Filament\Pages\Sync\Concerns\ResolvesMagentoWorkbenchTabAccess;
use App\Models\ConnectorAccount;
use App\Models\User;
use App\Services\Sync\AdobeMagentoStructureAttributeSetReadService;
use App\Services\Sync\AdobeMagentoStructureReadService;
use App\Services\Sync\AdobeMagentoStructureRefreshDispatchService;
use App\Services\Sync\AdobeMagentoStructureRefreshReadService;
use App\Services\Sync\ConnectorCategoryMappingMutationService;
use App\Services\Sync\SyncDataSetupLandingService;
use App\Services\Workspace\WorkspaceAuthorization;
use App\Support\Workspace\Rbac\Concerns\RequiresFreshWorkspaceSyncDataSetupLandingPermission;
use App\Support\Workspace\WorkspaceContext;
use App\Support\Workspace\WorkspacePermissions;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;

class ManageAdobeStructure extends Page
{
    use RequiresFreshWorkspaceSyncDataSetupLandingPermission;
    use ResolvesMagentoWorkbenchTabAccess;

    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $slug = 'sync-data-setup/{account}/structure';

    protected string $view = 'filament.pages.sync.manage-adobe-structure';

    #[Locked]
    public string $accountId;

    public string $platformName = '';

    public string $accountName = '';

    #[Url(as: 'tab')]
    public string $activeTab = 'categories';

    public string $categoryFilter = 'all';

    public ?string $selectedExternalCategoryId = null;

    public ?string $selectedAttributeSetId = null;

    /** @var array<string, mixed> */
    public array $categoriesModel = [];

    /** @var array<string, mixed> */
    public array $attributeSetsModel = [];

    /** @var array<string, mixed> */
    public array $refreshModel = [];

    public bool $canManageMappings = false;

    public bool $showAcceptGreenModal = false;

    /** @var array<string, int|string|null> */
    public array $draftMasterByExternal = [];

    /** @var array<string, string|null> */
    public array $draftSetByExternal = [];

    public static function canAccess(array $parameters = []): bool
    {
        $user = Auth::user();
        $workspace = app(WorkspaceContext::class)->current();
        $accountId = $parameters['account'] ?? null;

        if (! $user instanceof User) {
            return false;
        }

        return is_string($accountId) && $accountId !== ''
            ? app(SyncDataSetupLandingService::class)->canAccessChannelTarget($user, $workspace, $accountId)
            : app(SyncDataSetupLandingService::class)->canAccessLanding($user, $workspace);
    }

    public function getTitle(): string|Htmlable
    {
        return __('magento_structure.title');
    }

    public function getHeading(): string|Htmlable|null
    {
        return null;
    }

    public function mount(string $account): void
    {
        $record = $this->resolveAccount($account);
        $this->accountId = (string) $record->id;
        $this->platformName = __('connectors.ui.layer_a.magento_name');
        $this->accountName = (string) $record->name;
        $this->refreshAccess();
        $this->reloadModels($record);
        $this->switchTab(in_array($this->activeTab, ['categories', 'attribute_sets', 'refresh'], true) ? $this->activeTab : 'categories');
    }

    public function hydrate(): void
    {
        $record = $this->resolveAccount($this->accountId);
        $this->accountName = (string) $record->name;
        $this->refreshAccess();
        $this->reloadModels($record);
    }

    public function switchTab(string $tab): void
    {
        $this->activeTab = $tab;

        if ($tab === 'attribute_sets' && $this->selectedAttributeSetId === null) {
            $sets = $this->attributeSetsModel['sets'] ?? [];

            if (is_array($sets) && isset($sets[0]['id'])) {
                $this->selectedAttributeSetId = (string) $sets[0]['id'];
            }
        }

        $this->reloadModels($this->resolveAccount($this->accountId));
    }

    public function setCategoryFilter(string $filter): void
    {
        $this->categoryFilter = $filter;
    }

    public function selectCategoryRow(string $externalCategoryId): void
    {
        $this->selectedExternalCategoryId = $externalCategoryId;
    }

    public function selectAttributeSet(string $setId): void
    {
        $this->selectedAttributeSetId = $setId;
        $account = $this->resolveAccount($this->accountId);
        $this->attributeSetsModel = app(AdobeMagentoStructureAttributeSetReadService::class)
            ->read($account, $setId);
    }

    public function saveMappingForExternal(string $externalCategoryId): void
    {
        $masterRaw = $this->draftMasterByExternal[$externalCategoryId] ?? null;
        $masterCategoryId = is_numeric($masterRaw) ? (int) $masterRaw : 0;

        if ($masterCategoryId <= 0) {
            Notification::make()->title(__('magento_structure.validation.master_category_required'))->warning()->send();

            return;
        }

        $setId = $this->draftSetByExternal[$externalCategoryId] ?? null;
        $setId = is_string($setId) && $setId !== '' ? $setId : null;

        $this->saveMapping($masterCategoryId, $externalCategoryId, $setId);
    }

    public function saveMapping(int $masterCategoryId, string $externalCategoryId, ?string $attributeSetId = null): void
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 403);
        abort_unless($this->canManageMappings, 403);

        $workspace = $this->resolveSyncDataSetupLandingWorkspace();
        $account = $this->resolveAccount($this->accountId);

        app(ConnectorCategoryMappingMutationService::class)->save(
            $user,
            $workspace,
            $account,
            $masterCategoryId,
            $externalCategoryId,
            $attributeSetId,
        );

        Notification::make()->title(__('magento_structure.notifications.mapping_saved'))->success()->send();
        $this->reloadModels($account);
    }

    public function clearMapping(int $masterCategoryId): void
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 403);
        abort_unless($this->canManageMappings, 403);

        $workspace = $this->resolveSyncDataSetupLandingWorkspace();
        $account = $this->resolveAccount($this->accountId);

        app(ConnectorCategoryMappingMutationService::class)->clear($user, $workspace, $account, $masterCategoryId);

        Notification::make()->title(__('magento_structure.notifications.mapping_cleared'))->success()->send();
        $this->reloadModels($account);
    }

    public function openAcceptGreenModal(): void
    {
        abort_unless($this->canManageMappings, 403);
        $this->showAcceptGreenModal = true;
    }

    public function acceptGreenSuggestions(): void
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 403);
        abort_unless($this->canManageMappings, 403);

        $workspace = $this->resolveSyncDataSetupLandingWorkspace();
        $account = $this->resolveAccount($this->accountId);
        $rows = [];

        foreach (($this->categoriesModel['suggestions'] ?? []) as $suggestion) {
            if (! is_array($suggestion) || ! ($suggestion['is_green'] ?? false)) {
                continue;
            }

            if (! is_string($suggestion['external_category_id'] ?? null)) {
                continue;
            }

            $rows[] = [
                'category_id' => (int) $suggestion['category_id'],
                'external_category_id' => (string) $suggestion['external_category_id'],
                'adobe_product_attribute_set_id' => isset($suggestion['adobe_product_attribute_set_id'])
                    ? (string) $suggestion['adobe_product_attribute_set_id']
                    : null,
            ];
        }

        app(ConnectorCategoryMappingMutationService::class)->saveMany($user, $workspace, $account, $rows);
        $this->showAcceptGreenModal = false;

        Notification::make()
            ->title(__('magento_structure.notifications.green_accepted', ['count' => count($rows)]))
            ->success()
            ->send();

        $this->reloadModels($account);
    }

    public function refreshStructure(): void
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 403);
        abort_unless($this->canManageMappings, 403);

        $workspace = $this->resolveSyncDataSetupLandingWorkspace();

        try {
            app(AdobeMagentoStructureRefreshDispatchService::class)->dispatch(
                $user,
                $workspace,
                $this->accountId,
            );
        } catch (AuthorizationException $exception) {
            Notification::make()->title($exception->getMessage())->warning()->send();

            return;
        }

        Notification::make()->title(__('magento_structure.notifications.refresh_queued'))->success()->send();
        $this->reloadModels($this->resolveAccount($this->accountId));
    }

    private function refreshAccess(): void
    {
        $user = Auth::user();
        $workspace = $this->resolveSyncDataSetupLandingWorkspace();

        $canManageSyncSetup = $user instanceof User
            && app(WorkspaceAuthorization::class)->allows(
                $user,
                $workspace,
                WorkspacePermissions::MANAGE_SYNC_CONFIGURATIONS,
            );
        $this->canManageMappings = $canManageSyncSetup;
        $this->canAccessWorkbenchStructure = true;
        $this->resolveMagentoWorkbenchTabAccess($this->accountId);
    }

    private function reloadModels(ConnectorAccount $account): void
    {
        $this->categoriesModel = app(AdobeMagentoStructureReadService::class)->categoriesTab($account);
        $this->syncDraftMappingsFromRows();
        $this->attributeSetsModel = app(AdobeMagentoStructureAttributeSetReadService::class)
            ->read($account, $this->selectedAttributeSetId);

        $refreshReader = app(AdobeMagentoStructureRefreshReadService::class);
        $latest = $refreshReader->latestRun($account);

        $statusValue = $latest?->status?->value;

        $this->refreshModel = [
            'running' => $refreshReader->isRunning($account),
            'stale' => $refreshReader->isStale($account),
            'latest_status' => $statusValue,
            'latest_status_label' => $this->structureRefreshStatusLabel($latest?->status),
            'latest_started_at' => $latest?->started_at?->format('d.m.Y H:i'),
            'latest_finished_at' => $latest?->finished_at?->format('d.m.Y H:i'),
            'latest_duration_ms' => $latest?->duration_ms,
            'latest_duration_display' => $latest?->duration_ms !== null
                ? __('magento_structure.refresh.duration_seconds', [
                    'seconds' => number_format($latest->duration_ms / 1000, 1, ',', ' '),
                ])
                : '—',
            'latest_error' => $latest?->error_message,
            'diff_counts' => $latest?->status === ConnectorStructureRefreshRunStatus::Success
                ? ($latest->diff_counts ?? [])
                : [],
        ];
    }

    private function syncDraftMappingsFromRows(): void
    {
        foreach (($this->categoriesModel['rows'] ?? []) as $row) {
            if (! is_array($row)) {
                continue;
            }

            $externalId = (string) ($row['external_category_id'] ?? '');

            if ($externalId === '') {
                continue;
            }

            $masterIds = $row['mapped_master_category_ids'] ?? [];
            $this->draftMasterByExternal[$externalId] = is_array($masterIds) && $masterIds !== []
                ? (int) $masterIds[0]
                : null;
            $this->draftSetByExternal[$externalId] = isset($row['default_attribute_set_id'])
                ? (string) $row['default_attribute_set_id']
                : null;
        }
    }

    private function resolveAccount(string $accountId): ConnectorAccount
    {
        $workspace = $this->resolveSyncDataSetupLandingWorkspace();
        $user = Auth::user();
        abort_unless($user instanceof User, 403);
        abort_unless(
            app(SyncDataSetupLandingService::class)->canAccessChannelTarget($user, $workspace, $accountId),
            403,
        );

        $record = ConnectorAccount::withoutWorkspaceScope()
            ->where('workspace_id', $workspace->id)
            ->whereKey($accountId)
            ->with('connectorDefinition')
            ->firstOrFail();
        abort_unless($record->connectorDefinition?->code === 'adobe_commerce', 404);

        return $record;
    }

    private function structureRefreshStatusLabel(?ConnectorStructureRefreshRunStatus $status): string
    {
        if (! $status instanceof ConnectorStructureRefreshRunStatus) {
            return '—';
        }

        $key = 'magento_structure.refresh.statuses.'.$status->value;
        $label = __($key);

        return $label !== $key ? $label : $status->value;
    }
}
