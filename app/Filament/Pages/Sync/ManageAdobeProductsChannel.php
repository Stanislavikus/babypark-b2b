<?php

namespace App\Filament\Pages\Sync;

use App\Filament\Resources\ProductResource;
use App\Models\Brand;
use App\Models\Category;
use App\Models\ConnectorAccount;
use App\Models\ExternalRecordLink;
use App\Models\Product;
use App\Models\SyncConfigurationProductSelection;
use App\Models\User;
use App\Services\Sync\AdobeProductExportSetupAuthorizationService;
use App\Services\Sync\AdobeProductRemoteDeleteAuthorizationService;
use App\Services\Sync\AdobeProductRemoteDeleteMerchantService;
use App\Services\Sync\AdobeProductRemoteDeletePreview;
use App\Services\Sync\AdobeProductsExportLiveAuthorizationService;
use App\Services\Sync\AdobeProductsExportPreviewAuthorizationService;
use App\Services\Sync\ProductChannelSelectionService;
use App\Services\Sync\SyncConfigurationLookupService;
use App\Services\Sync\SyncConfigurationReachabilityService;
use App\Services\Sync\SyncDataSetupLandingService;
use App\Services\Workspace\WorkspaceAuthorization;
use App\Support\Workspace\Rbac\Concerns\RequiresFreshWorkspaceSyncDataSetupLandingPermission;
use App\Support\Workspace\WorkspaceContext;
use App\Support\Workspace\WorkspacePermissions;
use Filament\Actions\Action;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\HtmlString;
use Livewire\Attributes\Locked;

class ManageAdobeProductsChannel extends Page implements HasTable
{
    use InteractsWithTable;
    use RequiresFreshWorkspaceSyncDataSetupLandingPermission;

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

    public bool $canAccessWorkbenchSetup = false;

    public bool $canAccessWorkbenchStructure = false;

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
        $canManageSyncSetup = app(WorkspaceAuthorization::class)->allows(
            $user,
            $workspace,
            WorkspacePermissions::MANAGE_SYNC_CONFIGURATIONS,
        );
        $this->canAccessWorkbenchSetup = $canManageSyncSetup;
        $this->canAccessWorkbenchStructure = $canManageSyncSetup;
        $this->refreshChannelState($user);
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
                TextColumn::make('is_linked')
                    ->label(__('product_channels.workbench.publication.columns.in_magento'))
                    ->formatStateUsing(fn (mixed $state): string => $state
                        ? __('product_channels.workbench.publication.in_magento.present')
                        : __('product_channels.workbench.publication.not_in_magento'))
                    ->badge()
                    ->sortable()
                    ->color(fn (mixed $state): string => $state ? 'success' : 'gray')
                    ->toggleable(),
                TextColumn::make('is_active')
                    ->label(__('product_channels.columns.status'))
                    ->formatStateUsing(fn (bool $state): string => $state
                        ? __('product_channels.product_status.active')
                        : __('product_channels.product_status.inactive'))
                    ->badge()
                    ->sortable()
                    ->color(fn (bool $state): string => $state ? 'success' : 'gray')
                    ->toggleable(),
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
            ->recordUrl(null)
            ->recordAction('openProduct')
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
                    ->action(fn (Product $record) => $this->removeProduct($record)),
            ])
            ->recordActionsColumnLabel(view('filament.pages.sync.partials.product-workbench-action-column-label'))
            ->recordActionsAlignment('start')
            ->paginated([20, 50, 100])
            ->defaultPaginationPageOption(20)
            ->defaultSort('name');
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

        $query = $query
            ->select('products.*')
            ->whereIn(
                'products.id',
                SyncConfigurationProductSelection::withoutWorkspaceScope()
                    ->select('product_id')
                    ->where('workspace_id', $workspaceId)
                    ->where('sync_configuration_id', $this->configurationId),
            );

        if ($trustedLinkedProductIds === []) {
            return $query->selectRaw('0 AS is_linked');
        }

        return $query->selectRaw(
            'CASE WHEN products.id IN ('.implode(',', array_fill(0, count($trustedLinkedProductIds), '?')).') THEN 1 ELSE 0 END AS is_linked',
            $trustedLinkedProductIds,
        );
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
    }

    /** @return array<string, Action> */
    private function productRemoteMagentoFooterActions(Product $record): array
    {
        if (! $this->canExecuteRemoteMagentoActions) {
            return [];
        }

        return [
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
