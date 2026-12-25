<?php

namespace App\Filament\Pages\Sync;

use App\Enums\AdobeProductsExportRunStartResult;
use App\Enums\EntityTrust\EntityTrustReadinessStatus;
use App\Enums\ProductChannelProblemKind;
use App\Enums\ProductChannelTransferDisabledReason;
use App\Enums\ProductChannelWorkbenchPanelState;
use App\Enums\SyncPreviewOutcome;
use App\Filament\Pages\Sync\Concerns\ManagesAdobeChannelProductClassificationWorkbench;
use App\Filament\Pages\Sync\Concerns\ManagesChannelProductProblems;
use App\Filament\Pages\Sync\Concerns\ResolvesMagentoWorkbenchTabAccess;
use App\Filament\Resources\ProductResource;
use App\Models\Brand;
use App\Models\Category;
use App\Models\ConnectorAccount;
use App\Models\ExternalRecordLink;
use App\Models\Product;
use App\Models\SyncConfigurationProductSelection;
use App\Models\SyncRunItem;
use App\Models\User;
use App\Services\Connectors\ProductExportFieldOwnershipResolver;
use App\Services\Sync\AdobeProductExportSetupAuthorizationService;
use App\Services\Sync\AdobeProductRemoteDeleteAuthorizationService;
use App\Services\Sync\AdobeProductRemoteDeleteMerchantService;
use App\Services\Sync\AdobeProductRemoteDeletePreview;
use App\Services\Sync\AdobeProductRepublishService;
use App\Services\Sync\AdobeProductsExportLiveAuthorizationService;
use App\Services\Sync\AdobeProductsExportPreviewAuthorizationService;
use App\Services\Sync\AdobeProductsExportRunStarter;
use App\Services\Sync\EntityTrust\AdobeProductEntityTrustLinkReadinessProjector;
use App\Services\Sync\ProductChannelSelectionService;
use App\Services\Sync\ProductChannelTransferEligibilityService;
use App\Services\Sync\ProductChannelWorkbenchReadService;
use App\Services\Sync\ProductChannelWorklistPresentationService;
use App\Services\Sync\SyncConfigurationLookupService;
use App\Services\Sync\SyncConfigurationReachabilityService;
use App\Services\Sync\SyncDataSetupLandingService;
use App\Support\Sync\ProductChannel\ProductChannelWorkbenchReadModel;
use App\Support\Workspace\Rbac\Concerns\RequiresFreshWorkspaceSyncDataSetupLandingPermission;
use App\Support\Workspace\WorkspaceContext;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ViewColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;

class ManageAdobeProductsChannel extends Page implements HasActions, HasTable
{
    use InteractsWithActions;
    use InteractsWithTable;
    use ManagesAdobeChannelProductClassificationWorkbench;
    use ManagesChannelProductProblems;
    use RequiresFreshWorkspaceSyncDataSetupLandingPermission;
    use ResolvesMagentoWorkbenchTabAccess;

    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $slug = 'sync-data-setup/{account}/products/channel';

    protected Width|string|null $maxContentWidth = Width::Full;

    protected string $view = 'filament.pages.sync.manage-adobe-products-channel';

    #[Locked]
    public string $accountId;

    public string $platformName = '';

    public string $accountName = '';

    public ?string $configurationId = null;

    public int $selectedProductCount = 0;

    public int $masterProductCount = 0;

    public bool $canManageSelection = false;

    public bool $canRunPreview = false;

    public bool $canOpenExecution = false;

    public bool $canExecuteRemoteMagentoActions = false;

    public bool $canAccessLiveTransfer = false;

    public string $readinessPanelState = '';

    public bool $readinessPollActive = false;

    public ?string $readinessCompletedAtLabel = null;

    public bool $readinessConfigurationChangedSinceRun = false;

    public int $readinessTotalInChannel = 0;

    public int $readinessReadyCount = 0;

    public int $readinessWarningCount = 0;

    public int $readinessBlockedCount = 0;

    public int $readinessNotCheckedCount = 0;

    public int $readinessReadyAwaitingTrustCount = 0;

    public int $readinessTransferableCount = 0;

    public int $readinessTransferInactiveCount = 0;

    public bool $readinessCanStartPreview = false;

    public bool $readinessCanTransfer = false;

    public ?string $readinessTransferDisabledReason = null;

    public ?string $readinessDisplayedRunId = null;

    public ?string $liveCompletedAtLabel = null;

    public ?int $liveSynchronizedCount = null;

    public ?int $liveNotAppliedCount = null;

    public ?int $liveNeedsAttentionCount = null;

    #[Url(as: 'readiness')]
    public ?string $readinessFilter = null;

    /** @var array<string, array<string, mixed>>|null */
    private ?array $pageWorklistRowsByProductId = null;

    /** @var array<string, bool>|null */
    private ?array $entityTrustPendingByProductId = null;

    private bool $pageWorklistRowsLoaded = false;

    private bool $pageWorklistRowsLoading = false;

    public static function canAccess(array $parameters = []): bool
    {
        $user = Auth::user();
        $workspace = app(WorkspaceContext::class)->current();

        if (! $user instanceof User) {
            return false;
        }

        $accountId = $parameters['account'] ?? null;

        return is_string($accountId) && $accountId !== ''
            ? app(SyncDataSetupLandingService::class)->canAccessChannelTarget($user, $workspace, $accountId)
            : app(SyncDataSetupLandingService::class)->canAccessLanding($user, $workspace);
    }

    public function getTitle(): string|Htmlable
    {
        return __('product_channels.workbench.title');
    }

    public function getHeading(): string|Htmlable|null
    {
        return null;
    }

    public function mount(string $account): void
    {
        $workspace = $this->resolveSyncDataSetupLandingWorkspace();
        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        abort_unless(
            app(SyncDataSetupLandingService::class)->canAccessChannelTarget($user, $workspace, $account),
            403,
        );

        $record = ConnectorAccount::withoutWorkspaceScope()
            ->where('workspace_id', $workspace->id)
            ->where('id', $account)
            ->with('connectorDefinition')
            ->firstOrFail();

        abort_unless($record->connectorDefinition?->code === 'adobe_commerce', 404);

        $this->accountId = (string) $record->id;
        $this->platformName = __('connectors.ui.layer_a.magento_name');
        $this->accountName = (string) $record->name;
        $this->resolveMagentoWorkbenchTabAccess((string) $record->id);
        $this->refreshChannelState($user);
    }

    public function updatedReadinessFilter(): void
    {
        $this->resetPageWorklistPresentation();
        $this->resetTable();
    }

    public function setReadinessFilter(?string $filter): void
    {
        $allowed = ['ready', 'warning', 'blocked', 'not_checked', 'needs_attention', 'all'];

        if ($filter !== null && ! in_array($filter, $allowed, true)) {
            return;
        }

        if ($filter === 'all') {
            $filter = null;
        }

        $this->readinessFilter = ($this->readinessFilter === $filter) ? null : $filter;
        $this->problemFilter = null;
        $this->problemDetail = null;
        $this->updatedReadinessFilter();
    }

    public function clearReadinessFilter(): void
    {
        if ($this->readinessFilter === null || $this->readinessFilter === '') {
            return;
        }

        $this->readinessFilter = null;
        $this->updatedReadinessFilter();
    }

    public function transferDisabledTooltip(): ?string
    {
        if ($this->readinessCanTransfer) {
            return null;
        }

        $reason = ProductChannelTransferDisabledReason::tryFrom((string) $this->readinessTransferDisabledReason);

        return match ($reason) {
            ProductChannelTransferDisabledReason::NotChecked => __('product_channels.workbench.transfer.disabled.not_checked'),
            ProductChannelTransferDisabledReason::Stale => __('product_channels.workbench.transfer.disabled.stale'),
            ProductChannelTransferDisabledReason::ActiveRun => __('product_channels.workbench.transfer.disabled.active_run'),
            ProductChannelTransferDisabledReason::SetupBarrier => __('product_channels.workbench.transfer.disabled.setup_barrier'),
            ProductChannelTransferDisabledReason::LiveUnsupported => __('product_channels.workbench.transfer.disabled.live_unsupported'),
            ProductChannelTransferDisabledReason::NothingReady => __('product_channels.workbench.transfer.disabled.nothing_ready'),
            default => null,
        };
    }

    public function transferBlockedNotificationMessage(?ProductChannelTransferDisabledReason $reason): string
    {
        return match ($reason) {
            ProductChannelTransferDisabledReason::Stale,
            ProductChannelTransferDisabledReason::NotChecked => __('product_channels.workbench.transfer.notifications.blocked_stale'),
            ProductChannelTransferDisabledReason::ActiveRun => __('product_channels.workbench.transfer.notifications.blocked_active_run'),
            default => __('product_channels.workbench.transfer.notifications.blocked'),
        };
    }

    public function readinessCheckDisabledTooltip(): ?string
    {
        if ($this->readinessCanStartPreview && ! $this->readinessPollActive) {
            return null;
        }

        if ($this->readinessPollActive) {
            return __('product_channels.workbench.transfer.disabled.active_run');
        }

        return __('product_channels.workbench.readiness.disabled.cannot_start');
    }

    public function refreshChannelStateFromPoll(): void
    {
        $user = Auth::user();

        if (! $user instanceof User) {
            return;
        }

        $this->refreshChannelState($user);
    }

    public function startReadinessCheck(): void
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        $workspace = $this->resolveSyncDataSetupLandingWorkspace();

        try {
            app(AdobeProductsExportRunStarter::class)->startPreview($user, $workspace, $this->accountId);
        } catch (AuthorizationException) {
            abort(403);
        }

        $this->refreshChannelState($user);
    }

    public function startMagentoTransfer(): void
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        $workspace = $this->resolveSyncDataSetupLandingWorkspace();

        if (! app(AdobeProductsExportLiveAuthorizationService::class)->isEligibleLiveTarget($user, $workspace, $this->accountId)) {
            abort(403);
        }

        $workbench = $this->currentWorkbenchReadModel($user);

        if (! $workbench->canTransfer) {
            $reason = ProductChannelTransferDisabledReason::tryFrom((string) $workbench->transferDisabledReason?->value);

            Notification::make()
                ->warning()
                ->title($this->transferBlockedNotificationMessage($reason))
                ->body($this->transferDisabledTooltip())
                ->send();
            $this->refreshChannelState($user);

            return;
        }

        $result = app(AdobeProductsExportRunStarter::class)->startLive($user, $workspace, $this->accountId);

        if ($result === AdobeProductsExportRunStartResult::Started) {
            Notification::make()
                ->success()
                ->title(__('product_channels.workbench.transfer.notifications.started'))
                ->send();
        } elseif ($result === AdobeProductsExportRunStartResult::Blocked) {
            $reason = ProductChannelTransferDisabledReason::tryFrom((string) $this->readinessTransferDisabledReason);

            Notification::make()
                ->warning()
                ->title($this->transferBlockedNotificationMessage($reason))
                ->body($this->transferDisabledTooltip())
                ->send();
        }

        $this->refreshChannelState($user);
    }

    public function startSelectedMagentoTransfer(): void
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        $workspace = $this->resolveSyncDataSetupLandingWorkspace();
        $selectedIds = $this->getSelectedTableRecords()->modelKeys();

        if ($selectedIds === []) {
            Notification::make()
                ->warning()
                ->title(__('product_channels.workbench.transfer.selected.none'))
                ->send();

            return;
        }

        if ($this->configurationId === null || $this->readinessDisplayedRunId === null) {
            Notification::make()
                ->warning()
                ->title($this->transferBlockedNotificationMessage(ProductChannelTransferDisabledReason::NotChecked))
                ->send();

            return;
        }

        $account = ConnectorAccount::withoutWorkspaceScope()
            ->where('workspace_id', $workspace->id)
            ->where('id', $this->accountId)
            ->firstOrFail();

        $summary = app(ProductChannelTransferEligibilityService::class)->summarize(
            $user,
            $workspace,
            $account,
            $this->configurationId,
            $this->readinessDisplayedRunId,
            $selectedIds,
        );

        if ($summary->transferableProductIds === []) {
            Notification::make()
                ->warning()
                ->title(__('product_channels.workbench.transfer.notifications.blocked'))
                ->body(__('product_channels.workbench.transfer.selected.none_transferable'))
                ->send();

            return;
        }

        $result = app(AdobeProductsExportRunStarter::class)->startLive(
            $user,
            $workspace,
            $this->accountId,
            $summary->transferableProductIds,
        );

        if ($result === AdobeProductsExportRunStartResult::Started) {
            Notification::make()
                ->success()
                ->title(__('product_channels.workbench.transfer.notifications.started'))
                ->send();
        } elseif ($result === AdobeProductsExportRunStartResult::Blocked) {
            Notification::make()
                ->warning()
                ->title(__('product_channels.workbench.transfer.notifications.blocked'))
                ->body($this->transferDisabledTooltip())
                ->send();
        }

        $this->refreshChannelState($user);
        $this->deselectAllTableRecords();
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn (): Builder => $this->selectedProductsQuery())
            ->columns([
                ImageColumn::make('channel_image')
                    ->label(__('product_channels.workbench.columns.image'))
                    ->state(fn (Product $record): ?string => ProductResource::firstImage($record))
                    ->size(44)
                    ->defaultImageUrl(fn (): string => 'data:image/svg+xml,'.rawurlencode(ProductResource::placeholderSvg(44)))
                    ->extraImgAttributes(fn (Product $record): array => ProductResource::lightboxImgAttributes($record))
                    ->toggleable(),
                TextColumn::make('sku')
                    ->label(__('product_channels.workbench.columns.sku'))
                    ->searchable()
                    ->sortable()
                    ->placeholder('—'),
                TextColumn::make('name')
                    ->label(__('product_channels.workbench.columns.name'))
                    ->searchable()
                    ->sortable()
                    ->wrap(),
                ViewColumn::make('magento_category_classification')
                    ->label(__('product_channels.workbench.columns.magento_category'))
                    ->view('filament.pages.sync.partials.product-channel-magento-category-cell')
                    ->viewData(fn (Product $record): array => [
                        'presentation' => $this->classificationPresentationForProduct((string) $record->id),
                    ])
                    ->visible(fn (): bool => ! $this->isProblemView())
                    ->toggleable(),
                ViewColumn::make('magento_attribute_set_classification')
                    ->label(__('product_channels.workbench.columns.magento_attribute_set'))
                    ->view('filament.pages.sync.partials.product-channel-magento-attribute-set-cell')
                    ->viewData(fn (Product $record): array => [
                        'presentation' => $this->classificationPresentationForProduct((string) $record->id),
                    ])
                    ->visible(fn (): bool => ! $this->isProblemView())
                    ->toggleable(),
                TextColumn::make('data_state')
                    ->label(__('products.columns.data_state'))
                    ->state(fn (Product $record): ?string => ($state = $this->dataStateForProduct($record)) === null ? null : $state->percentage.'%')
                    ->badge()
                    ->color(fn (Product $record): string => match ($this->dataStateForProduct($record)?->band) {
                        'red' => 'danger',
                        'yellow' => 'warning',
                        default => 'success',
                    })
                    ->description(fn (Product $record): ?string => ($state = $this->dataStateForProduct($record)) === null || $state->attributesTotal === 0
                        ? null
                        : __('product_channels.workbench.problems.attributes', ['filled' => $state->attributesFilled, 'total' => $state->attributesTotal]))
                    ->placeholder('—')
                    ->visible(fn (): bool => ! $this->isProblemView())
                    ->toggleable(),
                TextColumn::make('seo_state')
                    ->label(__('product_channels.workbench.problems.completeness.seo_column'))
                    ->state(fn (Product $record): ?string => ($state = $this->dataStateForProduct($record)) === null ? null : $state->seoPercentage.'%')
                    ->badge()
                    // Never red: SEO makes a card better, its absence does not stop a transfer.
                    ->color(fn (Product $record): string => match ($this->dataStateForProduct($record)?->seoPercentage) {
                        100 => 'success',
                        0 => 'gray',
                        default => 'warning',
                    })
                    ->tooltip(fn (Product $record): ?string => $this->seoTooltip($record))
                    ->placeholder('—')
                    ->visible(fn (): bool => ! $this->isProblemView())
                    ->toggleable(),
                TextColumn::make('problem_details')
                    ->label(fn (): string => ($this->openProblem()['kind'] ?? null) === ProductChannelProblemKind::Characteristic->value
                        ? __('product_channels.workbench.problems.columns.empty_fields')
                        : __('product_channels.workbench.problems.columns.details'))
                    ->state(fn (Product $record): array => $this->openProblemDetailLabels($record))
                    ->badge()
                    ->color('gray')
                    ->wrap()
                    ->limitList(8)
                    ->expandableLimitedList()
                    ->visible(fn (): bool => $this->showsProblemDetails()),
                TextColumn::make('problem_current')
                    ->label(__('product_channels.workbench.problems.columns.current'))
                    ->state(fn (Product $record): string => $this->currentValueLabel($record))
                    ->color('gray')
                    ->wrap()
                    ->visible(fn (): bool => $this->isProblemView() && ! $this->showsProblemDetails()),
                TextColumn::make('problem_proposed')
                    ->label(__('product_channels.workbench.problems.columns.proposed'))
                    ->state(fn (Product $record): ?string => $this->openProblemProposal($record)?->proposedLabel)
                    ->weight('medium')
                    ->placeholder(__('product_channels.workbench.problems.no_proposal'))
                    ->wrap()
                    ->visible(fn (): bool => $this->isProblemView() && ! $this->showsProblemDetails()),
                TextColumn::make('problem_reason')
                    ->label(__('product_channels.workbench.problems.columns.reason'))
                    ->state(fn (Product $record): ?string => $this->openProblemProposal($record)?->reason)
                    ->placeholder('—')
                    ->color('gray')
                    ->wrap()
                    ->visible(fn (): bool => $this->isProblemView() && ! $this->showsProblemDetails()),
                TextColumn::make('preview_outcome')
                    ->label(__('product_channels.workbench.readiness.columns.readiness'))
                    ->badge()
                    ->sortable(query: function (Builder $query, string $direction): Builder {
                        return $query->orderBy('readiness_severity', $direction)->orderBy('name');
                    })
                    ->formatStateUsing(fn (?string $state): string => match ($state) {
                        SyncPreviewOutcome::Ready->value => __('product_channels.workbench.readiness.outcomes.ready'),
                        SyncPreviewOutcome::Warning->value => __('product_channels.workbench.readiness.outcomes.warning'),
                        SyncPreviewOutcome::Blocked->value => __('product_channels.workbench.readiness.outcomes.blocked'),
                        default => __('product_channels.workbench.readiness.outcomes.not_checked'),
                    })
                    ->color(fn (?string $state): string => match ($state) {
                        SyncPreviewOutcome::Ready->value => 'success',
                        SyncPreviewOutcome::Warning->value => 'warning',
                        SyncPreviewOutcome::Blocked->value => 'danger',
                        default => 'gray',
                    }),
                ViewColumn::make('problems')
                    ->label(__('product_channels.workbench.problems.columns.problems'))
                    ->view('filament.pages.sync.partials.product-channel-problems-cell')
                    ->viewData(fn (Product $record): array => $this->problemCellData($record))
                    ->action(function (Product $record): void {
                        $this->mountTableAction('productProblems', (string) $record->getKey());
                    })
                    ->sortable(query: fn (Builder $query, string $direction): Builder => $this->sortByProblems($query, $direction))
                    ->toggleable(),
                TextColumn::make('is_linked')
                    ->label(__('product_channels.workbench.publication.columns.in_magento'))
                    ->formatStateUsing(fn (mixed $state): string => $state
                        ? __('product_channels.workbench.publication.in_magento.present')
                        : __('product_channels.workbench.publication.not_in_magento'))
                    ->badge()
                    ->sortable()
                    ->color(fn (mixed $state): string => $state ? 'success' : 'gray')
                    ->visible(fn (): bool => ! $this->isProblemView())
                    ->toggleable(),
                TextColumn::make('is_active')
                    ->label(__('product_channels.columns.status'))
                    ->formatStateUsing(fn (bool $state): string => $state
                        ? __('product_channels.product_status.active')
                        : __('product_channels.product_status.inactive'))
                    ->badge()
                    ->sortable()
                    ->color(fn (bool $state): string => $state ? 'success' : 'gray')
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('link_status')
                    ->label(__('product_channels.workbench.publication.columns.in_magento'))
                    ->options([
                        'linked' => __('product_channels.workbench.publication.in_magento.present'),
                        'unlinked' => __('product_channels.workbench.publication.not_in_magento'),
                    ])
                    ->query(fn (Builder $query, array $data): Builder => $this->filterByLinkStatus(
                        $query,
                        is_string($data['value'] ?? null) ? $data['value'] : null,
                    )),
                SelectFilter::make('is_active')
                    ->label(__('product_channels.columns.status'))
                    ->options([
                        '1' => __('product_channels.product_status.active'),
                        '0' => __('product_channels.product_status.inactive'),
                    ]),
                SelectFilter::make('brand_id')
                    ->label(__('product_channels.workbench.columns.provider_brand'))
                    ->options(fn (): array => $this->publicationBrandFilterOptions()),
                SelectFilter::make('category_id')
                    ->label(__('product_channels.workbench.columns.category'))
                    ->options(fn (): array => $this->publicationCategoryFilterOptions()),
                SelectFilter::make('merchant_type')
                    ->label(__('product_channels.workbench.columns.product_type'))
                    ->options(fn (): array => $this->publicationProductTypeFilterOptions()),
            ])
            ->filtersLayout(FiltersLayout::Modal)
            ->filtersFormWidth('md')
            ->filtersTriggerAction(
                fn (Action $action): Action => $action
                    ->button()
                    ->label(__('product_channels.workbench.toolbar.filters'))
                    ->tooltip(__('product_channels.workbench.toolbar.filters'))
                    ->extraAttributes(['class' => 'bp-workbench-toolbar-trigger bp-toolbar-count-trigger'])
                    ->slideOver()
            )
            ->columnManagerTriggerAction(
                fn (Action $action): Action => $action
                    ->button()
                    ->label(__('product_channels.workbench.toolbar.columns'))
                    ->tooltip(__('product_channels.workbench.toolbar.columns'))
                    ->badge(fn (): ?string => $this->visibleToggleableColumnCount())
                    ->extraAttributes(['class' => 'bp-workbench-toolbar-trigger bp-toolbar-count-trigger'])
                    ->slideOver()
            )
            ->searchPlaceholder(__('product_channels.workbench.search_placeholder'))
            ->emptyStateHeading(__('product_channels.workbench.table.empty_state_heading'))
            ->recordUrl(null)
            ->recordAction('openProduct')
            ->bulkActions([
                $this->acceptSelectedProposalsAction(),
                BulkAction::make('transferSelectedToMagentoBulk')
                    ->label(__('product_channels.workbench.transfer.selected.action'))
                    ->icon('heroicon-o-paper-airplane')
                    ->color('primary')
                    ->visible(fn (): bool => $this->canAccessLiveTransfer)
                    ->requiresConfirmation()
                    ->modalHeading(__('product_channels.workbench.transfer.selected.confirm_title'))
                    ->modalDescription(fn (): string => $this->selectedTransferConfirmationDescription())
                    ->modalSubmitActionLabel(__('product_channels.workbench.transfer.confirm_submit'))
                    ->disabled(fn (): bool => ! $this->readinessCanTransfer || $this->readinessPollActive)
                    ->deselectRecordsAfterCompletion()
                    ->action(fn () => $this->startSelectedMagentoTransfer()),
                BulkAction::make('assignMagentoCategoryBulk')
                    ->label(__('product_channels.workbench.bulk.assign_magento_category'))
                    ->icon('heroicon-o-folder')
                    ->color('primary')
                    ->visible(fn (): bool => $this->canManageSelection)
                    ->modalHeading(__('product_channels.workbench.bulk.assign_magento_category'))
                    ->modalSubmitActionLabel(__('product_channels.workbench.bulk.submit_assign'))
                    ->schema([
                        Select::make('external_category_ids')
                            ->label(__('product_channels.workbench.bulk.category_field'))
                            ->multiple()
                            ->searchable()
                            ->preload()
                            ->options(fn (): array => $this->channelMagentoCategoryOptions())
                            ->required(),
                    ])
                    ->deselectRecordsAfterCompletion()
                    ->action(function (Collection $records, array $data): void {
                        $selected = $records->isNotEmpty()
                            ? $records
                            : $this->getSelectedTableRecords();

                        $this->bulkAssignMagentoCategories($selected, $data);
                    }),
                BulkActionGroup::make([
                    BulkAction::make('assignMagentoAttributeSetBulk')
                        ->label(__('product_channels.workbench.bulk.assign_attribute_set'))
                        ->icon('heroicon-o-rectangle-stack')
                        ->color('gray')
                        ->visible(fn (): bool => $this->canManageSelection)
                        ->modalHeading(__('product_channels.workbench.bulk.assign_attribute_set'))
                        ->modalSubmitActionLabel(__('product_channels.workbench.bulk.submit_assign'))
                        ->schema([
                            Select::make('adobe_product_attribute_set_id')
                                ->label(__('product_channels.workbench.bulk.attribute_set_field'))
                                ->searchable()
                                ->preload()
                                ->options(fn (): array => $this->channelMagentoAttributeSetOptions())
                                ->required(),
                        ])
                        ->deselectRecordsAfterCompletion()
                        ->action(function (Collection $records, array $data): void {
                            $selected = $records->isNotEmpty()
                                ? $records
                                : $this->getSelectedTableRecords();

                            $this->bulkAssignMagentoAttributeSet($selected, $data);
                        }),
                    BulkAction::make('resetMagentoClassificationToRuleBulk')
                        ->label(__('product_channels.workbench.bulk.reset_to_rule'))
                        ->icon('heroicon-o-arrow-path')
                        ->color('gray')
                        ->visible(fn (): bool => $this->canManageSelection)
                        ->requiresConfirmation()
                        ->modalHeading(__('product_channels.workbench.bulk.reset_to_rule'))
                        ->modalDescription(__('product_channels.workbench.bulk.reset_to_rule_description'))
                        ->deselectRecordsAfterCompletion()
                        ->action(function (Collection $records): void {
                            $selected = $records->isNotEmpty()
                                ? $records
                                : $this->getSelectedTableRecords();

                            $this->bulkResetMagentoClassificationToRule($selected);
                        }),
                    BulkAction::make('prepareRepublishBulk')
                        ->label(__('product_channels.workbench.republish.label'))
                        ->icon('heroicon-o-arrow-uturn-up')
                        ->color('gray')
                        ->visible(fn (): bool => $this->canExecuteRemoteMagentoActions)
                        ->requiresConfirmation()
                        ->modalHeading(__('product_channels.workbench.republish.heading'))
                        ->modalDescription(__('product_channels.workbench.republish.description'))
                        ->modalSubmitActionLabel(__('product_channels.workbench.republish.submit'))
                        ->deselectRecordsAfterCompletion()
                        ->action(function (Collection $records): void {
                            $this->prepareRepublish($records->isNotEmpty()
                                ? $records
                                : $this->getSelectedTableRecords());
                        }),
                    BulkAction::make('removeFromChannelBulk')
                        ->label(__('product_channels.actions.remove'))
                        ->modalDescription(__('product_channels.actions.remove_description'))
                        ->icon('heroicon-o-trash')
                        ->color('danger')
                        ->visible(fn (): bool => $this->canManageSelection)
                        ->requiresConfirmation()
                        ->action(function (Collection $records): void {
                            $this->removeProductsFromChannel($records);
                        }),
                ]),
            ])
            ->checkIfRecordIsSelectableUsing(fn (): bool => $this->canManageSelection)
            ->recordActions([
                ViewAction::make('openProduct')
                    ->label(__('product_channels.workbench.actions.open'))
                    ->icon('heroicon-o-arrow-top-right-on-square')
                    ->iconButton()
                    ->tooltip(__('product_channels.workbench.actions.open'))
                    ->slideOver()
                    ->schema(fn (Schema $schema): Schema => ProductResource::infolist($schema))
                    ->extraModalFooterActions(fn (Product $record): array => array_merge(
                        $this->productRemoteMagentoFooterActions($record),
                        [
                            Action::make('open_full_page_footer')
                                ->label(__('product_channels.workbench.actions.open_full'))
                                ->icon('heroicon-m-arrow-top-right-on-square')
                                ->color('gray')
                                ->url(ProductResource::getUrl('view', ['record' => $record])),
                        ],
                    )),
                Action::make('removeFromChannel')
                    ->label(__('product_channels.actions.remove_single'))
                    ->icon('heroicon-o-trash')
                    ->iconButton()
                    ->tooltip(__('product_channels.actions.remove_single'))
                    ->color('gray')
                    ->visible(fn (): bool => $this->canManageSelection)
                    ->requiresConfirmation()
                    ->modalDescription(__('product_channels.actions.remove_description'))
                    ->action(fn (Product $record) => $this->removeProduct($record)),
                Action::make('confirmEntityTrustLink')
                    ->label(__('product_channels.workbench.actions.confirm_entity_trust'))
                    ->icon('heroicon-o-link')
                    ->iconButton()
                    ->tooltip(__('product_channels.workbench.actions.confirm_entity_trust'))
                    ->color('warning')
                    ->visible(fn (Product $record): bool => $this->productRecordNeedsEntityTrust($record))
                    ->url(fn (): string => ManageAdobeProductsExportPreview::getUrl(['account' => $this->accountId])),
                $this->productProblemsAction(),
            ])
            ->recordActionsColumnLabel(view('filament.pages.sync.partials.product-workbench-action-column-label'))
            ->recordActionsAlignment('start')
            ->paginated([10, 20, 50, 100])
            ->defaultPaginationPageOption(20)
            ->defaultSort('readiness_severity');
    }

    private function visibleToggleableColumnCount(): ?string
    {
        $count = 0;

        foreach ($this->tableColumns as $item) {
            if (($item['type'] ?? null) === self::TABLE_COLUMN_MANAGER_COLUMN_TYPE) {
                if (($item['isToggleable'] ?? false) && ($item['isToggled'] ?? false) && ! ($item['isHidden'] ?? false)) {
                    $count++;
                }

                continue;
            }

            foreach ($item['columns'] ?? [] as $column) {
                if (($column['isToggleable'] ?? false) && ($column['isToggled'] ?? false) && ! ($column['isHidden'] ?? false)) {
                    $count++;
                }
            }
        }

        return $count > 0 ? (string) $count : null;
    }

    public function selectProducts(): void
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 403);
        $workspace = $this->resolveSyncDataSetupLandingWorkspace();

        abort_unless(
            app(ProductChannelSelectionService::class)->canManage($user, $workspace),
            403,
        );

        $account = ConnectorAccount::withoutWorkspaceScope()
            ->where('workspace_id', $workspace->id)
            ->where('id', $this->accountId)
            ->firstOrFail();

        if ($this->configurationId === null) {
            abort_unless(
                app(AdobeProductExportSetupAuthorizationService::class)
                    ->isEligibleAdobeProductsExportSetupTarget($user, $workspace, $this->accountId),
                403,
            );

            $configuration = app(SyncConfigurationReachabilityService::class)
                ->ensureProductsExportConfiguration($account);
            $this->configurationId = (string) $configuration->id;
        }

        $this->redirect(ProductResource::getUrl('index', [
            'channel' => $this->configurationId,
        ]));
    }

    private function filterByLinkStatus(Builder $query, ?string $status): Builder
    {
        if (! in_array($status, ['linked', 'unlinked'], true)) {
            return $query;
        }

        $workspaceId = $this->resolveSyncDataSetupLandingWorkspace()->id;
        $linkedProductIds = $this->trustedLinkedProductIds($workspaceId);

        return $status === 'linked'
            ? $query->whereIn('products.id', $linkedProductIds)
            : $query->whereNotIn('products.id', $linkedProductIds);
    }

    /** @return array<string, string> */
    private function publicationBrandFilterOptions(): array
    {
        $workspaceId = $this->resolveSyncDataSetupLandingWorkspace()->id;
        $brandIds = $this->publicationFilterProductsQuery()
            ->whereNotNull('brand_id')
            ->distinct()
            ->pluck('brand_id')
            ->filter()
            ->values()
            ->all();

        return Brand::withoutWorkspaceScope()
            ->where('workspace_id', $workspaceId)
            ->whereIn('id', $brandIds)
            ->orderBy('name')
            ->orderBy('id')
            ->pluck('name', 'id')
            ->all();
    }

    /** @return array<string, string> */
    private function publicationCategoryFilterOptions(): array
    {
        $workspaceId = $this->resolveSyncDataSetupLandingWorkspace()->id;
        $categoryIds = $this->publicationFilterProductsQuery()
            ->whereNotNull('category_id')
            ->distinct()
            ->pluck('category_id')
            ->all();

        if ($categoryIds === []) {
            return [];
        }

        return Category::withoutWorkspaceScope()
            ->where('workspace_id', $workspaceId)
            ->whereIn('id', $categoryIds)
            ->orderBy('name')
            ->pluck('name', 'id')
            ->all();
    }

    /** @return array<string, string> */
    private function publicationProductTypeFilterOptions(): array
    {
        return $this->publicationFilterProductsQuery()
            ->whereNotNull('merchant_type')
            ->where('merchant_type', '!=', '')
            ->distinct()
            ->orderBy('merchant_type')
            ->pluck('merchant_type', 'merchant_type')
            ->all();
    }

    private function publicationFilterProductsQuery(): Builder
    {
        $workspaceId = $this->resolveSyncDataSetupLandingWorkspace()->id;
        $query = Product::withoutWorkspaceScope()->where('workspace_id', $workspaceId);

        if ($this->configurationId === null) {
            return $query->whereRaw('1 = 0');
        }

        return $query->whereIn(
            'products.id',
            SyncConfigurationProductSelection::withoutWorkspaceScope()
                ->select('product_id')
                ->where('workspace_id', $workspaceId)
                ->where('sync_configuration_id', $this->configurationId),
        );
    }

    private function removeProduct(Product $product): void
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 403);
        abort_unless($this->configurationId !== null, 404);

        $workspace = $this->resolveSyncDataSetupLandingWorkspace();

        app(ProductChannelSelectionService::class)->remove(
            $user,
            $workspace,
            $this->configurationId,
            [$product->id],
        );

        $this->refreshChannelState($user);

        Notification::make()
            ->success()
            ->title(__('product_channels.notifications.removed'))
            ->send();
    }

    private function selectedProductsQuery(): Builder
    {
        $workspaceId = $this->resolveSyncDataSetupLandingWorkspace()->id;
        $query = Product::withoutWorkspaceScope()->where('workspace_id', $workspaceId);

        if ($this->configurationId === null) {
            return $query->whereRaw('1 = 0');
        }

        $trustedLinkedProductIds = $this->trustedLinkedProductIds($workspaceId);
        $displayedRunId = $this->readinessDisplayedRunId;

        $query = $query
            ->select('products.*')
            ->whereIn(
                'products.id',
                SyncConfigurationProductSelection::withoutWorkspaceScope()
                    ->select('product_id')
                    ->where('workspace_id', $workspaceId)
                    ->where('sync_configuration_id', $this->configurationId),
            );

        [$previewOutcomeSql, $previewOutcomeBindings] = $this->previewOutcomeSubquerySql($displayedRunId, $workspaceId);

        $query->selectRaw("{$previewOutcomeSql} as preview_outcome", $previewOutcomeBindings);

        [$readinessSeveritySql, $readinessSeverityBindings] = $this->readinessSeverityCaseSql($displayedRunId, $workspaceId);

        $query->selectRaw("{$readinessSeveritySql} as readiness_severity", $readinessSeverityBindings);

        $query = $this->filterByProblem($this->filterByReadiness($query, $this->readinessFilter));

        if ($trustedLinkedProductIds === []) {
            return $query->selectRaw('0 AS is_linked');
        }

        return $query->selectRaw(
            'CASE WHEN products.id IN ('.implode(',', array_fill(0, count($trustedLinkedProductIds), '?')).') THEN 1 ELSE 0 END AS is_linked',
            $trustedLinkedProductIds,
        );
    }

    /**
     * @return array{0: string, 1: list<int|string>}
     */
    private function previewOutcomeSubquerySql(?string $displayedRunId, string $workspaceId): array
    {
        if ($displayedRunId === null) {
            return ['NULL', []];
        }

        return [
            '(SELECT sync_run_items.outcome FROM sync_run_items WHERE sync_run_items.product_id = products.id AND sync_run_items.workspace_id = ? AND sync_run_items.sync_run_id = ? LIMIT 1)',
            [$workspaceId, $displayedRunId],
        ];
    }

    /**
     * @return array{0: string, 1: list<int|string>}
     */
    private function readinessSeverityCaseSql(?string $displayedRunId, string $workspaceId): array
    {
        [$previewOutcomeSql, $previewOutcomeBindings] = $this->previewOutcomeSubquerySql($displayedRunId, $workspaceId);

        $blocked = SyncPreviewOutcome::Blocked->value;
        $warning = SyncPreviewOutcome::Warning->value;
        $ready = SyncPreviewOutcome::Ready->value;

        $sql = "CASE
                WHEN {$previewOutcomeSql} = ? THEN 1
                WHEN {$previewOutcomeSql} = ? THEN 2
                WHEN {$previewOutcomeSql} IS NULL THEN 3
                WHEN {$previewOutcomeSql} = ? THEN 4
                ELSE 3
            END";

        if ($displayedRunId === null) {
            return [$sql, [$blocked, $warning, $ready]];
        }

        $bindings = [
            ...$previewOutcomeBindings,
            $blocked,
            ...$previewOutcomeBindings,
            $warning,
            ...$previewOutcomeBindings,
            ...$previewOutcomeBindings,
            $ready,
        ];

        return [$sql, $bindings];
    }

    /** @return list<int|string> */
    private function trustedLinkedProductIds(string $workspaceId): array
    {
        return ExternalRecordLink::withoutWorkspaceScope()
            ->where('workspace_id', $workspaceId)
            ->where('connector_account_id', $this->accountId)
            ->with('productVariant:id,product_id')
            ->get()
            ->filter(static fn (ExternalRecordLink $link): bool => $link->hasTrustedIdentity())
            ->map(static fn (ExternalRecordLink $link): int|string|null => $link->product_id
                ?? $link->productVariant?->product_id)
            ->filter(static fn ($productId): bool => is_int($productId) || (is_string($productId) && $productId !== ''))
            ->unique()
            ->values()
            ->all();
    }

    private function refreshChannelState(User $user): void
    {
        $workspace = $this->resolveSyncDataSetupLandingWorkspace();

        abort_unless(
            app(SyncDataSetupLandingService::class)->canAccessChannelTarget($user, $workspace, $this->accountId),
            403,
        );

        $account = ConnectorAccount::withoutWorkspaceScope()
            ->where('workspace_id', $workspace->id)
            ->where('id', $this->accountId)
            ->firstOrFail();

        $configuration = app(SyncConfigurationLookupService::class)
            ->findProductsDefaultContext($account);

        $this->configurationId = $configuration?->id;
        $this->selectedProductCount = $configuration === null
            ? 0
            : SyncConfigurationProductSelection::withoutWorkspaceScope()
                ->where('workspace_id', $workspace->id)
                ->where('sync_configuration_id', $configuration->id)
                ->count();
        $this->masterProductCount = Product::withoutWorkspaceScope()
            ->where('workspace_id', $workspace->id)
            ->count();
        $this->canManageSelection = app(ProductChannelSelectionService::class)
            ->canManage($user, $workspace);
        $this->canRunPreview = $configuration !== null
            && app(AdobeProductsExportPreviewAuthorizationService::class)
                ->isEligiblePreviewTarget($user, $workspace, $this->accountId);
        $this->canOpenExecution = $configuration !== null
            && ($this->canRunPreview
                || app(AdobeProductsExportLiveAuthorizationService::class)
                    ->isEligibleLiveTarget($user, $workspace, $this->accountId));
        $this->canExecuteRemoteMagentoActions = app(AdobeProductRemoteDeleteAuthorizationService::class)
            ->canExecute($user, $workspace, $this->accountId);
        $this->canAccessLiveTransfer = app(AdobeProductsExportLiveAuthorizationService::class)
            ->isEligibleLiveTarget($user, $workspace, $this->accountId);

        $this->refreshWorkbenchPresentation($user);
        $this->resetPageWorklistPresentation();

        // A running check changes nothing in the products, so the page does not read them again on every poll.
        if (! $this->readinessPollActive || $this->productsWithProposals === null) {
            $this->refreshProblemSummary();
        }
    }

    private function refreshWorkbenchPresentation(User $user): void
    {
        $workspace = $this->resolveSyncDataSetupLandingWorkspace();

        try {
            $workbench = app(ProductChannelWorkbenchReadService::class)
                ->project($user, $workspace, $this->accountId);
        } catch (AuthorizationException) {
            $this->readinessPanelState = ProductChannelWorkbenchPanelState::NeverChecked->value;
            $this->readinessPollActive = false;

            return;
        }

        $this->readinessPanelState = $workbench->panelState->value;
        $this->readinessPollActive = $workbench->pollActive;
        $this->readinessDisplayedRunId = $workbench->displayedRunId;
        $this->readinessCompletedAtLabel = $workbench->completedAtLabel;
        $this->readinessConfigurationChangedSinceRun = $workbench->configurationChangedSinceRun
            || $workbench->hasChannelProductsWithoutRunItem;
        $this->readinessTotalInChannel = $workbench->totalInChannel;
        $this->readinessReadyCount = $workbench->readyCount;
        $this->readinessWarningCount = $workbench->warningCount;
        $this->readinessBlockedCount = $workbench->blockedCount;
        $this->readinessNotCheckedCount = $workbench->notCheckedCount;
        $this->readinessReadyAwaitingTrustCount = $workbench->readyAwaitingTrustCount;
        $this->readinessTransferableCount = $workbench->transferableCount;
        $this->readinessTransferInactiveCount = $workbench->transferInactiveCount;
        $this->readinessCanStartPreview = $workbench->canStartPreview
            && $workbench->previewEligible;
        $this->readinessCanTransfer = $workbench->canTransfer;
        $this->readinessTransferDisabledReason = $workbench->transferDisabledReason?->value;
        $this->liveCompletedAtLabel = $workbench->liveCompletedAtLabel;
        $this->liveSynchronizedCount = $workbench->liveSynchronizedCount;
        $this->liveNotAppliedCount = $workbench->liveNotAppliedCount;
        $this->liveNeedsAttentionCount = $workbench->liveNeedsAttentionCount;
    }

    private function currentWorkbenchReadModel(User $user): ProductChannelWorkbenchReadModel
    {
        $workspace = $this->resolveSyncDataSetupLandingWorkspace();

        return app(ProductChannelWorkbenchReadService::class)->project($user, $workspace, $this->accountId);
    }

    private function filterByReadiness(Builder $query, ?string $filter): Builder
    {
        if ($filter === null || $filter === '') {
            return $query;
        }

        $workspaceId = $this->resolveSyncDataSetupLandingWorkspace()->id;
        $runId = $this->readinessDisplayedRunId;

        $hasOutcome = function (string $outcome) use ($query, $workspaceId, $runId): Builder {
            if ($runId === null) {
                return $query->whereRaw('1 = 0');
            }

            return $query->whereExists(function ($sub) use ($workspaceId, $runId, $outcome): void {
                $sub->selectRaw('1')
                    ->from('sync_run_items')
                    ->whereColumn('sync_run_items.product_id', 'products.id')
                    ->where('sync_run_items.workspace_id', $workspaceId)
                    ->where('sync_run_items.sync_run_id', $runId)
                    ->where('sync_run_items.outcome', $outcome);
            });
        };

        return match ($filter) {
            'ready' => $hasOutcome(SyncPreviewOutcome::Ready->value),
            'warning' => $hasOutcome(SyncPreviewOutcome::Warning->value),
            'blocked' => $hasOutcome(SyncPreviewOutcome::Blocked->value),
            'not_checked' => $runId === null
                ? $query
                : $query->whereNotExists(function ($sub) use ($workspaceId, $runId): void {
                    $sub->selectRaw('1')
                        ->from('sync_run_items')
                        ->whereColumn('sync_run_items.product_id', 'products.id')
                        ->where('sync_run_items.workspace_id', $workspaceId)
                        ->where('sync_run_items.sync_run_id', $runId);
                }),
            'needs_attention' => $runId === null
                ? $query
                : $query->where(function (Builder $inner) use ($workspaceId, $runId): void {
                    $inner->whereNotExists(function ($sub) use ($workspaceId, $runId): void {
                        $sub->selectRaw('1')
                            ->from('sync_run_items')
                            ->whereColumn('sync_run_items.product_id', 'products.id')
                            ->where('sync_run_items.workspace_id', $workspaceId)
                            ->where('sync_run_items.sync_run_id', $runId);
                    })->orWhereExists(function ($sub) use ($workspaceId, $runId): void {
                        $sub->selectRaw('1')
                            ->from('sync_run_items')
                            ->whereColumn('sync_run_items.product_id', 'products.id')
                            ->where('sync_run_items.workspace_id', $workspaceId)
                            ->where('sync_run_items.sync_run_id', $runId)
                            ->whereIn('sync_run_items.outcome', [
                                SyncPreviewOutcome::Warning->value,
                                SyncPreviewOutcome::Blocked->value,
                            ]);
                    });
                }),
            default => $query,
        };
    }

    /** @param  Collection<int, Product>  $records */
    private function removeProductsFromChannel(Collection $records): void
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 403);
        abort_unless($this->configurationId !== null, 404);

        $workspace = $this->resolveSyncDataSetupLandingWorkspace();

        app(ProductChannelSelectionService::class)->remove(
            $user,
            $workspace,
            $this->configurationId,
            $records->pluck('id')->all(),
        );

        $this->refreshChannelState($user);

        Notification::make()
            ->success()
            ->title(__('product_channels.notifications.removed'))
            ->send();

        $this->deselectAllTableRecords();
    }

    private function resetPageWorklistPresentation(): void
    {
        $this->pageWorklistRowsByProductId = null;
        $this->pageWorklistRowsLoaded = false;
        $this->pageWorklistRowsLoading = false;
        $this->entityTrustPendingByProductId = null;
        $this->resetPageClassificationPresentation();
        $this->resetProblemIndexes();
    }

    /**
     * @return array<string, mixed>|null
     */
    private function worklistRowForProduct(string $productId): ?array
    {
        $this->ensurePageWorklistPresentationLoaded();

        return $this->pageWorklistRowsByProductId[$productId] ?? null;
    }

    private function ensurePageWorklistPresentationLoaded(): void
    {
        if ($this->pageWorklistRowsLoaded || $this->pageWorklistRowsLoading) {
            return;
        }

        $user = Auth::user();
        if (! $user instanceof User || $this->readinessDisplayedRunId === null || $this->configurationId === null) {
            $this->pageWorklistRowsLoaded = true;

            return;
        }

        $this->pageWorklistRowsLoading = true;
        $this->pageWorklistRowsByProductId = [];

        try {
            $records = $this->getTableRecords();

            if ($records->isEmpty()) {
                return;
            }

            $workspace = $this->resolveSyncDataSetupLandingWorkspace();

            $this->pageWorklistRowsByProductId = app(ProductChannelWorklistPresentationService::class)->rowsByProductId(
                $user,
                $workspace,
                $this->accountId,
                $this->readinessDisplayedRunId,
                $this->configurationId,
                $records->pluck('id')->all(),
            );

        } finally {
            $this->pageWorklistRowsLoading = false;
            $this->pageWorklistRowsLoaded = true;
        }
    }

    private function productRecordNeedsEntityTrust(Product $record): bool
    {
        if ($this->entityTrustPendingByProductId === null) {
            $this->entityTrustPendingByProductId = $this->buildEntityTrustPendingFlagsForCurrentTablePage();
        }

        return (bool) ($this->entityTrustPendingByProductId[(string) $record->id] ?? false);
    }

    /**
     * @return array<string, bool>
     */
    private function buildEntityTrustPendingFlagsForCurrentTablePage(): array
    {
        if ($this->readinessDisplayedRunId === null || $this->configurationId === null) {
            return [];
        }

        $user = Auth::user();
        if (! $user instanceof User) {
            return [];
        }

        $records = $this->getTableRecords();
        if ($records->isEmpty()) {
            return [];
        }

        $workspace = $this->resolveSyncDataSetupLandingWorkspace();
        $account = ConnectorAccount::withoutWorkspaceScope()
            ->where('workspace_id', $workspace->id)
            ->where('id', $this->accountId)
            ->first();

        if ($account === null) {
            return [];
        }

        $productIds = $records->pluck('id')->map(static fn ($id): string => (string) $id)->all();
        $previewItems = SyncRunItem::withoutWorkspaceScope()
            ->where('workspace_id', $workspace->id)
            ->where('sync_run_id', $this->readinessDisplayedRunId)
            ->whereIn('product_id', $productIds)
            ->get()
            ->keyBy(static fn (SyncRunItem $item): string => (string) $item->product_id);

        $trustItems = app(AdobeProductEntityTrustLinkReadinessProjector::class)->projectForTransferEligibility(
            $user,
            $workspace,
            $account,
            $productIds,
        );
        $trustByProductId = collect($trustItems)->keyBy(static fn ($item): string => (string) $item->productId);

        $flags = [];

        foreach ($productIds as $productId) {
            $item = $previewItems->get($productId);

            if (! $item instanceof SyncRunItem
                || ! in_array($item->previewOutcome(), [SyncPreviewOutcome::Ready, SyncPreviewOutcome::Warning], true)
            ) {
                continue;
            }
            $status = $trustByProductId->get($productId)?->status;
            $flags[$productId] = $status instanceof EntityTrustReadinessStatus
                && in_array($status, [
                    EntityTrustReadinessStatus::InitialLinkRequired,
                    EntityTrustReadinessStatus::ReconfirmationRequired,
                    EntityTrustReadinessStatus::RelinkReviewRequired,
                ], true);
        }

        return $flags;
    }

    public function addProductsAction(): Action
    {
        return Action::make('addProducts')
            ->label(__('product_channels.workbench.add_products.action'))
            ->visible(fn (): bool => $this->canManageSelection)
            ->slideOver()
            ->modalSubmitActionLabel(__('product_channels.workbench.add_products.submit'))
            ->schema([
                Select::make('product_ids')
                    ->label(__('product_channels.workbench.add_products.field_label'))
                    ->multiple()
                    ->searchable()
                    ->noSearchResultsMessage(__('product_channels.workbench.add_products.no_search_results'))
                    ->getSearchResultsUsing(fn (string $search): array => $this->addProductsSearchOptions($search))
                    ->getOptionLabelsUsing(fn (array $values): array => $this->addProductsOptionLabels($values))
                    ->required()
                    ->maxItems(200),
            ])
            ->action(function (array $data): void {
                $this->addProductsToChannel($data['product_ids'] ?? []);
            })
            ->modalFooterActions(fn (Action $action): array => [
                $action->getModalSubmitAction(),
                Action::make('openFullCatalog')
                    ->label(__('product_channels.workbench.add_products.open_full_catalog'))
                    ->color('gray')
                    ->action(fn () => $this->selectProducts()),
            ]);
    }

    public function transferToMagentoAction(): Action
    {
        return Action::make('transferToMagento')
            ->label(__('product_channels.workbench.transfer.action'))
            ->button()
            ->size('sm')
            ->color('primary')
            ->requiresConfirmation()
            ->modalHeading(__('product_channels.workbench.transfer.confirm_title'))
            ->modalDescription(fn (): string => $this->transferConfirmationDescription())
            ->modalSubmitActionLabel(__('product_channels.workbench.transfer.confirm_submit'))
            ->disabled(fn (): bool => ! $this->readinessCanTransfer)
            ->tooltip(fn (): ?string => $this->transferDisabledTooltip())
            ->action(fn () => $this->startMagentoTransfer());
    }

    /** @param  list<int|string>  $productIds */
    private function addProductsToChannel(array $productIds): void
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        $workspace = $this->resolveSyncDataSetupLandingWorkspace();

        $normalizedIds = array_values(array_unique(array_filter(
            $productIds,
            static fn (mixed $id): bool => is_int($id) || (is_string($id) && $id !== ''),
        )));

        if ($normalizedIds === []) {
            throw ValidationException::withMessages([
                'product_ids' => __('product_channels.workbench.add_products.invalid_products'),
            ]);
        }

        $workspaceMatchCount = Product::withoutWorkspaceScope()
            ->where('workspace_id', $workspace->id)
            ->whereIn('id', $normalizedIds)
            ->count();

        if ($workspaceMatchCount !== count($normalizedIds)) {
            throw ValidationException::withMessages([
                'product_ids' => __('product_channels.workbench.add_products.invalid_products'),
            ]);
        }

        if (count($normalizedIds) > 200) {
            throw ValidationException::withMessages([
                'product_ids' => __('product_channels.workbench.add_products.limit_exceeded'),
            ]);
        }

        if ($this->configurationId === null) {
            abort_unless(
                app(AdobeProductExportSetupAuthorizationService::class)
                    ->isEligibleAdobeProductsExportSetupTarget($user, $workspace, $this->accountId),
                403,
            );

            $account = ConnectorAccount::withoutWorkspaceScope()
                ->where('workspace_id', $workspace->id)
                ->where('id', $this->accountId)
                ->firstOrFail();

            $configuration = app(SyncConfigurationReachabilityService::class)
                ->ensureProductsExportConfiguration($account);
            $this->configurationId = (string) $configuration->id;
        }

        app(ProductChannelSelectionService::class)->add(
            $user,
            $workspace,
            $this->configurationId,
            $normalizedIds,
        );

        $this->refreshChannelState($user);

        Notification::make()
            ->success()
            ->title(__('product_channels.workbench.add_products.added'))
            ->send();
    }

    /** @return array<string, string> */
    private function addProductsSearchOptions(string $search): array
    {
        $term = trim($search);

        if ($term === '') {
            return [];
        }

        $workspaceId = $this->resolveSyncDataSetupLandingWorkspace()->id;
        $selectedIds = $this->configurationId === null
            ? []
            : SyncConfigurationProductSelection::withoutWorkspaceScope()
                ->where('workspace_id', $workspaceId)
                ->where('sync_configuration_id', $this->configurationId)
                ->pluck('product_id')
                ->all();

        $like = '%'.addcslashes($term, '%_\\').'%';

        return Product::withoutWorkspaceScope()
            ->where('workspace_id', $workspaceId)
            ->when($selectedIds !== [], fn (Builder $query) => $query->whereNotIn('products.id', $selectedIds))
            ->where(function (Builder $inner) use ($like): void {
                $inner->where('name', 'like', $like)
                    ->orWhere('sku', 'like', $like)
                    ->orWhereHas('brand', fn (Builder $brandQuery): Builder => $brandQuery->where('name', 'like', $like))
                    ->orWhereHas('variants', function (Builder $variantQuery) use ($like): void {
                        $variantQuery
                            ->where('is_active', true)
                            ->where('sku', 'like', $like);
                    });
            })
            ->orderBy('name')
            ->limit(50)
            ->get()
            ->mapWithKeys(fn (Product $product): array => [
                (string) $product->id => trim(($product->sku ?? '—').' — '.$product->name),
            ])
            ->all();
    }

    /**
     * @param  list<int|string>  $values
     * @return array<string, string>
     */
    private function addProductsOptionLabels(array $values): array
    {
        if ($values === []) {
            return [];
        }

        $workspaceId = $this->resolveSyncDataSetupLandingWorkspace()->id;

        return Product::withoutWorkspaceScope()
            ->where('workspace_id', $workspaceId)
            ->whereIn('id', $values)
            ->get()
            ->mapWithKeys(fn (Product $product): array => [
                (string) $product->id => trim(($product->sku ?? '—').' — '.$product->name),
            ])
            ->all();
    }

    /**
     * @return array{0: int, 1: int, 2: int}
     */
    private function transferEligibilityCountsForChannel(User $user): array
    {
        if ($this->configurationId === null || $this->readinessDisplayedRunId === null) {
            return [0, 0, 0];
        }

        $workspace = $this->resolveSyncDataSetupLandingWorkspace();
        $account = ConnectorAccount::withoutWorkspaceScope()
            ->where('workspace_id', $workspace->id)
            ->where('id', $this->accountId)
            ->first();

        if ($account === null) {
            return [0, 0, 0];
        }

        $productIds = SyncRunItem::withoutWorkspaceScope()
            ->where('workspace_id', $workspace->id)
            ->where('sync_run_id', $this->readinessDisplayedRunId)
            ->whereIn('outcome', [
                SyncPreviewOutcome::Ready->value,
                SyncPreviewOutcome::Warning->value,
            ])
            ->pluck('product_id')
            ->all();

        if ($productIds === []) {
            return [0, 0, 0];
        }

        $summary = app(ProductChannelTransferEligibilityService::class)->summarize(
            $user,
            $workspace,
            $account,
            $this->configurationId,
            $this->readinessDisplayedRunId,
            $productIds,
        );

        return [$summary->transferable, $summary->skippedNeedsTrust, $summary->skippedInactive];
    }

    private function transferConfirmationDescription(): string
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        $workbench = $this->currentWorkbenchReadModel($user);
        $channelLabel = $this->configurationId !== null
            ? (app(ProductChannelSelectionService::class)->labelForConfiguration(
                $this->resolveSyncDataSetupLandingWorkspace(),
                $this->configurationId,
            ) ?? $this->accountName)
            : $this->accountName;

        [$transferable, $trustPending, $inactive] = $this->transferEligibilityCountsForChannel($user);

        return __('product_channels.workbench.transfer.confirm_body', [
            'ready' => $transferable,
            'trust' => $trustPending,
            'inactive' => $inactive,
            'blocked' => $workbench->blockedCount + $workbench->notCheckedCount + $trustPending,
            'channel' => $channelLabel,
        ]);
    }

    private function selectedTransferConfirmationDescription(): string
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        $selectedIds = $this->getSelectedTableRecords()->modelKeys();
        $workspace = $this->resolveSyncDataSetupLandingWorkspace();

        if ($selectedIds === [] || $this->configurationId === null || $this->readinessDisplayedRunId === null) {
            return __('product_channels.workbench.transfer.selected.empty');
        }

        $account = ConnectorAccount::withoutWorkspaceScope()
            ->where('workspace_id', $workspace->id)
            ->where('id', $this->accountId)
            ->first();

        if ($account === null) {
            return __('product_channels.workbench.transfer.selected.empty');
        }

        $summary = app(ProductChannelTransferEligibilityService::class)->summarize(
            $user,
            $workspace,
            $account,
            $this->configurationId,
            $this->readinessDisplayedRunId,
            $selectedIds,
        );

        $body = __('product_channels.workbench.transfer.selected.confirm_body', [
            'selected' => $summary->selected,
            'ready' => $summary->transferable,
            'trust' => $summary->skippedNeedsTrust,
            'inactive' => $summary->skippedInactive,
            'skipped' => $summary->skippedNotReady,
        ]);

        if ($this->selectedProductsIncludeSourceOwnedExportPrice($selectedIds)) {
            $body .= ' '.__('product_channels.workbench.transfer.selected.price_owned_by_source_note');
        }

        return $body;
    }

    /**
     * @param  list<int|string>  $productIds
     */
    private function selectedProductsIncludeSourceOwnedExportPrice(array $productIds): bool
    {
        if ($productIds === []) {
            return false;
        }

        $resolver = app(ProductExportFieldOwnershipResolver::class);

        $products = Product::withoutWorkspaceScope()
            ->whereIn('id', $productIds)
            ->with('dataSource')
            ->get();

        foreach ($products as $product) {
            if (! $resolver->platformWrites($product, 'price')) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, Action> */
    private function productRemoteMagentoFooterActions(Product $record): array
    {
        if (! $this->canExecuteRemoteMagentoActions) {
            return [];
        }

        return [
            'prepare_republish' => Action::make('prepare_republish')
                ->label(__('product_channels.workbench.republish.label'))
                ->color('gray')
                ->requiresConfirmation()
                ->modalHeading(__('product_channels.workbench.republish.heading'))
                ->modalDescription(__('product_channels.workbench.republish.description'))
                ->modalSubmitActionLabel(__('product_channels.workbench.republish.submit'))
                ->action(function () use ($record): void {
                    $this->prepareRepublish(new Collection([$record]));
                }),
            'remote_disable_in_magento' => Action::make('remote_disable_in_magento')
                ->label(__('product_channels.workbench.remote_delete.disable.label'))
                ->color('gray')
                ->requiresConfirmation()
                ->action(function () use ($record): void {
                    $this->executeRemoteDisable($record);
                }),
            'remote_delete_in_magento' => Action::make('remote_delete_in_magento')
                ->label(__('product_channels.workbench.remote_delete.delete.label'))
                ->color('danger')
                ->modalDescription(__('product_channels.workbench.remote_delete.delete.description'))
                ->schema(fn (): array => $this->remoteDeleteConfirmationSchema($record))
                ->action(function (array $data) use ($record): void {
                    $this->executeRemoteDelete($record, (string) ($data['confirmed_sku'] ?? ''));
                }),
        ];
    }

    /** @return array<int, mixed> */
    private function remoteDeleteConfirmationSchema(Product $record): array
    {
        return [
            Placeholder::make('remote_delete_preview')
                ->label(__('product_channels.workbench.remote_delete.preview.heading'))
                ->content(fn (): HtmlString => $this->remoteDeletePreviewHtml($record)),
            TextInput::make('confirmed_sku')
                ->label(__('product_channels.workbench.remote_delete.delete.confirm_sku_label'))
                ->required()
                ->autocomplete('off'),
        ];
    }

    private function remoteDeletePreviewHtml(Product $record): HtmlString
    {
        $preview = $this->remoteDeletePreview($record);
        $lines = [
            __('product_channels.workbench.remote_delete.preview.sku', ['sku' => $preview->sku]),
        ];

        if ($preview->name !== null) {
            $lines[] = __('product_channels.workbench.remote_delete.preview.name', ['name' => $preview->name]);
        }

        if ($preview->entityId !== null) {
            $lines[] = __('product_channels.workbench.remote_delete.preview.entity_id', ['id' => $preview->entityId]);
        }

        if ($preview->status !== null) {
            $lines[] = __('product_channels.workbench.remote_delete.preview.status', ['status' => $preview->status]);
        }

        if ($preview->typeId !== null) {
            $lines[] = __('product_channels.workbench.remote_delete.preview.type', ['type' => $preview->typeId]);
        }

        if ($preview->configurableChildCount !== null) {
            $lines[] = __('product_channels.workbench.remote_delete.preview.child_count', [
                'count' => $preview->configurableChildCount,
            ]);
        }

        foreach ($preview->warningKeys as $warningKey) {
            $lines[] = __($warningKey);
        }

        if ($preview->isBlocked()) {
            $lines[] = __('product_channels.workbench.remote_delete.preview.blocked', [
                'reason' => (string) $preview->blockingReasonCode,
            ]);
        }

        return new HtmlString('<div class="space-y-1 text-sm">'.implode('<br>', array_map(
            static fn (string $line): string => e($line),
            $lines,
        )).'</div>');
    }

    private function remoteDeletePreview(Product $record): AdobeProductRemoteDeletePreview
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 403);
        $workspace = $this->resolveSyncDataSetupLandingWorkspace();

        return app(AdobeProductRemoteDeleteMerchantService::class)->preview(
            $user,
            $workspace,
            $this->accountId,
            $record,
        );
    }

    /** @param  Collection<int, Product>  $records */
    private function prepareRepublish(Collection $records): void
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 403);
        $workspace = $this->resolveSyncDataSetupLandingWorkspace();
        $account = ConnectorAccount::withoutWorkspaceScope()
            ->where('workspace_id', $workspace->id)
            ->where('id', $this->accountId)
            ->firstOrFail();

        if ($records->count() > AdobeProductRepublishService::MAX_PRODUCTS) {
            Notification::make()
                ->title(__('product_channels.workbench.republish.too_many', [
                    'max' => AdobeProductRepublishService::MAX_PRODUCTS,
                ]))
                ->warning()
                ->send();

            return;
        }

        $result = app(AdobeProductRepublishService::class)->prepare(
            $user,
            $workspace,
            $account,
            $records->map(static fn (Product $product): int => (int) $product->id)->values()->all(),
        );

        $lines = [];

        if ($result->stillInMagento !== []) {
            $lines[] = __('product_channels.workbench.republish.still_present', ['count' => count($result->stillInMagento)]);
        }

        foreach (array_count_values($result->refused) as $reason => $count) {
            $lines[] = __('product_channels.workbench.republish.refused.'.$reason, ['count' => $count]);
        }

        if ($result->prepared !== []) {
            $lines[] = __('product_channels.workbench.republish.next_step');
        }

        $notification = Notification::make()
            ->title(__('product_channels.workbench.republish.done', ['count' => count($result->prepared)]))
            ->body(implode(' ', $lines))
            ->persistent();

        ($result->prepared !== [] ? $notification->success() : $notification->warning())->send();
    }

    private function executeRemoteDisable(Product $record): void
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 403);
        $workspace = $this->resolveSyncDataSetupLandingWorkspace();

        $account = ConnectorAccount::withoutWorkspaceScope()
            ->where('workspace_id', $workspace->id)
            ->where('id', $this->accountId)
            ->firstOrFail();

        $result = app(AdobeProductRemoteDeleteMerchantService::class)->disable($user, $workspace, $account, $record);

        Notification::make()
            ->title(__('product_channels.workbench.remote_delete.disable.notification', [
                'outcome' => $result->outcome->value,
            ]))
            ->success()
            ->send();
    }

    private function executeRemoteDelete(Product $record, string $confirmedSku): void
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 403);
        $workspace = $this->resolveSyncDataSetupLandingWorkspace();

        $preview = $this->remoteDeletePreview($record);

        if ($preview->isBlocked()) {
            Notification::make()
                ->title(__('product_channels.workbench.remote_delete.delete.blocked'))
                ->danger()
                ->send();

            return;
        }

        if (! hash_equals($preview->sku, $confirmedSku)) {
            Notification::make()
                ->title(__('product_channels.workbench.remote_delete.delete.sku_mismatch'))
                ->danger()
                ->send();

            return;
        }

        $account = ConnectorAccount::withoutWorkspaceScope()
            ->where('workspace_id', $workspace->id)
            ->where('id', $this->accountId)
            ->firstOrFail();

        $result = app(AdobeProductRemoteDeleteMerchantService::class)->delete(
            $user,
            $workspace,
            $account,
            $record,
            $confirmedSku,
        );

        $notification = Notification::make()
            ->title(__('product_channels.workbench.remote_delete.delete.notification', [
                'outcome' => $result->outcome->value,
            ]));

        if ($result->outcome->value === 'synchronized') {
            $notification->success();
        } else {
            $notification->warning();
        }

        $notification->send();
    }
}
