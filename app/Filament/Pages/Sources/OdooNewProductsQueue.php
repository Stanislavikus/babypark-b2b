<?php

namespace App\Filament\Pages\Sources;

use App\Filament\Pages\Sources\Concerns\InteractsWithOdooSourceHealth;
use App\Models\Category;
use App\Models\DataSource;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\SourceRecord;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Sources\Odoo\OdooAutoIntakeSettings;
use App\Services\Sources\Odoo\OdooDataSourceLocator;
use App\Services\Sources\Odoo\OdooIntakeQueueQuery;
use App\Services\Sources\Odoo\OdooIntakeQueueService;
use App\Services\Sources\Odoo\OdooProductReader;
use App\Services\Sources\Odoo\OdooSourceHealth;
use App\Support\Connectors\ConnectorAuthorization;
use App\Support\Sources\Odoo\OdooIntakeConflictLabels;
use App\Support\Sources\Odoo\OdooUiExceptionMapper;
use App\Support\Workspace\WorkspaceContext;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;

class OdooNewProductsQueue extends Page implements HasTable
{
    use InteractsWithOdooSourceHealth;
    use InteractsWithTable;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-inbox-arrow-down';

    protected static ?string $slug = 'data-sources/odoo/queue';

    protected string $view = 'filament.pages.sources.odoo-new-products-queue';

    #[Url]
    public string $tab = OdooIntakeQueueQuery::TAB_NEW;

    public static function getNavigationGroup(): ?string
    {
        return __('odoo.navigation.group');
    }

    public static function getNavigationLabel(): string
    {
        return __('odoo.navigation.queue');
    }

    public static function getNavigationBadge(): ?string
    {
        $workspace = app(WorkspaceContext::class)->current();
        $source = app(OdooDataSourceLocator::class)->forWorkspace($workspace);

        if ($source === null) {
            return null;
        }

        if (app(OdooSourceHealth::class)->needsAttention($source)) {
            return '!';
        }

        $count = app(OdooSourceHealth::class)->queuedUnlinkedCount($source);

        return $count > 0 ? (string) $count : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return static::getNavigationBadge() === '!' ? 'danger' : null;
    }

    public function getTitle(): string|Htmlable
    {
        return __('odoo.queue.page_title');
    }

    public static function canAccess(): bool
    {
        $user = Auth::user();

        return $user instanceof User
            && app(ConnectorAuthorization::class)->canSafeRead($user, app(WorkspaceContext::class)->current());
    }

    public function mount(): void
    {
        $this->refreshOdooHealth();
    }

    public function autoIntakeStatsLine(): ?string
    {
        if ($this->tab !== OdooIntakeQueueQuery::TAB_NEW) {
            return null;
        }

        $workspace = app(WorkspaceContext::class)->current();
        $source = app(OdooDataSourceLocator::class)->forWorkspace($workspace);

        if ($source === null) {
            return null;
        }

        $autoIntake = OdooAutoIntakeSettings::fromDataSourceSettings(
            is_array($source->settings) ? $source->settings : [],
        );

        $lastRun = $autoIntake->lastRunAt !== null
            ? Carbon::parse($autoIntake->lastRunAt)->timezone(config('app.timezone'))->format('d.m.Y H:i')
            : __('odoo.auto_intake.stats.never');

        return __('odoo.auto_intake.stats', [
            'total' => $autoIntake->createdTotal,
            'last_run' => $lastRun,
            'errors' => $autoIntake->lastRunErrors,
        ]);
    }

    public function setTab(string $tab): void
    {
        $this->tab = $tab;
        $this->resetTable();
    }

    #[On('odoo-intake-changed')]
    public function onOdooIntakeChanged(): void
    {
        $this->refreshOdooHealth();
    }

    private function afterIntakeMutation(): void
    {
        $this->refreshOdooHealth();
        $this->dispatch('odoo-intake-changed');
    }

    public function table(Table $table): Table
    {
        $workspace = app(WorkspaceContext::class)->current();
        $source = app(OdooDataSourceLocator::class)->forWorkspace($workspace);

        if ($source === null) {
            return $table->query(SourceRecord::query()->whereRaw('1=0'));
        }

        $queryService = app(OdooIntakeQueueQuery::class);
        $canManage = $this->userCanManage($workspace);

        return $table
            ->query(fn (): Builder => $queryService->base($source, $this->tab))
            ->columns($this->tableColumns($source))
            ->recordActions($this->recordActions($workspace, $source, $canManage))
            ->bulkActions($this->bulkActions($source, $workspace, $canManage))
            ->emptyStateHeading(__('odoo.queue.empty_state.heading'))
            ->emptyStateDescription(__('odoo.queue.empty_state.description'))
            ->selectCurrentPageOnly()
            ->selectable($canManage)
            ->paginated([25, 50, 100]);
    }

    /**
     * @return list<TextColumn>
     */
    private function tableColumns(DataSource $source): array
    {
        $columns = [
            TextColumn::make('odoo_name')
                ->label(__('odoo.queue.columns.name'))
                ->state(fn (SourceRecord $record): string => (string) ($record->source_snapshot['name'] ?? ''))
                ->searchable(query: function (Builder $query, string $search): Builder {
                    return $query->where('source_snapshot->name', 'like', '%'.addcslashes($search, '%_\\').'%');
                }),
            TextColumn::make('sku')
                ->label(__('odoo.queue.columns.sku')),
            TextColumn::make('barcode')
                ->label(__('odoo.queue.columns.barcode')),
        ];

        if ($this->tab === OdooIntakeQueueQuery::TAB_NEW) {
            $columns[] = TextColumn::make('source_snapshot.prep_state')
                ->label(__('odoo.queue.columns.prep_state'))
                ->formatStateUsing(function ($state): string {
                    if ($state === 'prep') {
                        return __('odoo.queue.prep_state.prep');
                    }

                    if ($state === 'ready') {
                        return __('odoo.queue.prep_state.ready');
                    }

                    return '—';
                });
            $columns[] = TextColumn::make('source_snapshot.origin_supplier_name')
                ->label(__('odoo.queue.columns.origin_supplier_name'))
                ->limit(48)
                ->tooltip(function (SourceRecord $record): ?string {
                    $name = $record->source_snapshot['origin_supplier_name'] ?? null;

                    return is_string($name) && mb_strlen($name) > 48 ? $name : null;
                })
                ->formatStateUsing(fn ($state): string => is_string($state) && $state !== '' ? $state : '—');
        }

        $columns = [
            ...$columns,
            TextColumn::make('source_snapshot.categ_id')
                ->label(__('odoo.queue.columns.category'))
                ->formatStateUsing(function ($state): string {
                    if (is_array($state) && isset($state['name'])) {
                        $name = trim((string) $state['name']);

                        return $name !== '' ? $name : '—';
                    }

                    return '—';
                }),
            TextColumn::make('source_snapshot.create_date')
                ->label(__('odoo.queue.columns.created_in_odoo')),
            TextColumn::make('source_snapshot.active')
                ->label(__('odoo.queue.columns.odoo_active'))
                ->formatStateUsing(fn ($state): string => $state ? __('odoo.queue.odoo_active.yes') : __('odoo.queue.odoo_active.no')),
        ];

        if ($this->tab === OdooIntakeQueueQuery::TAB_REMOTE_SKU_CHANGES) {
            $columns[] = TextColumn::make('platform_sku')
                ->label(__('odoo.queue.columns.platform_sku'))
                ->state(function (SourceRecord $record): string {
                    if ($record->external_model === OdooProductReader::SCOPE_VARIANT && $record->product_variant_id !== null) {
                        return (string) ($record->productVariant?->sku ?? '');
                    }

                    return (string) ($record->product?->sku ?? '');
                });
            $columns[] = TextColumn::make('odoo_sku')
                ->label(__('odoo.queue.columns.odoo_sku'))
                ->state(fn (SourceRecord $record): string => (string) ($record->sku ?? ''));
        }

        $columns[] = TextColumn::make('conflict_code')
            ->label(__('odoo.queue.columns.conflict'))
            ->formatStateUsing(fn (?string $state): string => OdooIntakeConflictLabels::label($state) ?? '')
            ->badge();

        $columns[] = TextColumn::make('source_snapshot.variant_count')
            ->label(__('odoo.queue.columns.variants'))
            ->formatStateUsing(fn ($state): string => (int) ($state ?? 1) > 1 ? (string) $state : '—');

        return $columns;
    }

    /**
     * @return list<Action>
     */
    private function recordActions(Workspace $workspace, DataSource $source, bool $canManage): array
    {
        if (! $canManage || $this->tab === OdooIntakeQueueQuery::TAB_REMOTE_SKU_CHANGES) {
            return [];
        }

        $queue = app(OdooIntakeQueueService::class);

        return [
            Action::make('create_card')
                ->label(__('odoo.queue.actions.create_card'))
                ->disabled(fn (SourceRecord $record): bool => $record->conflict_code !== null)
                ->tooltip(fn (SourceRecord $record): ?string => $record->conflict_code !== null ? __('odoo.intake.errors.conflict_blocks_create') : null)
                ->form([
                    TextInput::make('name')
                        ->label(__('odoo.queue.fields.name'))
                        ->required()
                        ->default(fn (SourceRecord $record): string => (string) ($record->source_snapshot['name'] ?? '')),
                    TextInput::make('sku')
                        ->label(__('odoo.queue.fields.sku'))
                        ->default(fn (SourceRecord $record): ?string => $record->sku),
                    TextInput::make('barcode_ean')
                        ->label(__('odoo.queue.fields.barcode_ean'))
                        ->default(fn (SourceRecord $record): ?string => $record->barcode),
                    Select::make('category_id')
                        ->label(__('odoo.queue.fields.platform_category'))
                        ->searchable()
                        ->options(fn (): array => Category::withoutWorkspaceScope()
                            ->where('workspace_id', $workspace->id)
                            ->where('is_active', true)
                            ->orderBy('name')
                            ->pluck('name', 'id')
                            ->all()),
                ])
                ->visible(fn (): bool => $this->tab === OdooIntakeQueueQuery::TAB_NEW)
                ->action(function (SourceRecord $record, array $data) use ($queue, $workspace, $source): void {
                    $user = Auth::user();
                    if (! $user instanceof User) {
                        return;
                    }

                    try {
                        $queue->createCard($user, $workspace, $source, $record, $data);
                        Notification::make()->title(__('odoo.queue.notifications.created'))->success()->send();
                        $this->afterIntakeMutation();
                    } catch (\Throwable $throwable) {
                        OdooUiExceptionMapper::notify($this, $throwable);
                    }
                }),
            Action::make('link')
                ->label(__('odoo.queue.actions.link'))
                ->form([
                    Select::make('product_id')
                        ->label(__('odoo.queue.fields.product'))
                        ->searchable()
                        ->live()
                        ->required()
                        ->getSearchResultsUsing(fn (string $search): array => $this->productSearchOptions($workspace, $search)),
                    Select::make('product_variant_id')
                        ->label(__('odoo.queue.fields.variant'))
                        ->visible(function (Get $get, SourceRecord $record) use ($workspace): bool {
                            if ((int) ($record->source_snapshot['variant_count'] ?? 1) > 1) {
                                return false;
                            }

                            $productId = $get('product_id');
                            if (! filled($productId)) {
                                return false;
                            }

                            return Product::withoutWorkspaceScope()
                                ->whereKey($productId)
                                ->where('workspace_id', $workspace->id)
                                ->withCount('variants')
                                ->value('variants_count') > 1;
                        })
                        ->required(function (Get $get, SourceRecord $record) use ($workspace): bool {
                            if ((int) ($record->source_snapshot['variant_count'] ?? 1) > 1) {
                                return false;
                            }

                            $productId = $get('product_id');
                            if (! filled($productId)) {
                                return false;
                            }

                            return Product::withoutWorkspaceScope()
                                ->whereKey($productId)
                                ->where('workspace_id', $workspace->id)
                                ->withCount('variants')
                                ->value('variants_count') > 1;
                        })
                        ->options(function (Get $get) use ($workspace): array {
                            $productId = $get('product_id');
                            if (! filled($productId)) {
                                return [];
                            }

                            return ProductVariant::withoutWorkspaceScope()
                                ->where('workspace_id', $workspace->id)
                                ->where('product_id', $productId)
                                ->get()
                                ->mapWithKeys(fn (ProductVariant $v): array => [
                                    (string) $v->id => trim(($v->sku ?? '—').' · '.($v->barcode_ean ?? '—')),
                                ])
                                ->all();
                        }),
                    Placeholder::make('family_hint')
                        ->hiddenLabel()
                        ->content(__('odoo.queue.link.family_variants_hint'))
                        ->visible(fn (SourceRecord $record): bool => (int) ($record->source_snapshot['variant_count'] ?? 1) > 1),
                ])
                ->visible(fn (): bool => $this->tab === OdooIntakeQueueQuery::TAB_NEW)
                ->action(function (SourceRecord $record, array $data) use ($queue, $workspace, $source): void {
                    $user = Auth::user();
                    if (! $user instanceof User) {
                        return;
                    }

                    try {
                        $product = Product::withoutWorkspaceScope()
                            ->whereKey($data['product_id'])
                            ->where('workspace_id', $workspace->id)
                            ->firstOrFail();

                        $variant = null;
                        if (filled($data['product_variant_id'] ?? null)) {
                            $variant = ProductVariant::withoutWorkspaceScope()
                                ->whereKey($data['product_variant_id'])
                                ->where('workspace_id', $workspace->id)
                                ->where('product_id', $product->id)
                                ->firstOrFail();
                        }

                        $queue->linkToProduct($user, $workspace, $source, $record, $product, $variant);
                        Notification::make()->title(__('odoo.queue.notifications.linked'))->success()->send();
                    } catch (\Throwable $throwable) {
                        OdooUiExceptionMapper::notify($this, $throwable);
                    }
                }),
            Action::make('dismiss')
                ->label(__('odoo.queue.actions.dismiss'))
                ->visible(fn (): bool => $this->tab === OdooIntakeQueueQuery::TAB_NEW)
                ->action(function (SourceRecord $record) use ($queue, $workspace, $source): void {
                    $user = Auth::user();
                    if (! $user instanceof User) {
                        return;
                    }

                    try {
                        $queue->dismiss($user, $workspace, $source, $record);
                        Notification::make()->title(__('odoo.queue.notifications.dismissed'))->success()->send();
                    } catch (\Throwable $throwable) {
                        OdooUiExceptionMapper::notify($this, $throwable);
                    }
                }),
            Action::make('restore')
                ->label(__('odoo.queue.actions.restore'))
                ->visible(fn (): bool => $this->tab === OdooIntakeQueueQuery::TAB_DISMISSED)
                ->action(function (SourceRecord $record) use ($queue, $workspace, $source): void {
                    $user = Auth::user();
                    if (! $user instanceof User) {
                        return;
                    }

                    try {
                        $queue->restoreToQueue($user, $workspace, $source, $record);
                        Notification::make()->title(__('odoo.queue.notifications.restored'))->success()->send();
                    } catch (\Throwable $throwable) {
                        OdooUiExceptionMapper::notify($this, $throwable);
                    }
                }),
            Action::make('add_to_queue')
                ->label(__('odoo.queue.actions.add_to_queue'))
                ->visible(fn (): bool => $this->tab === OdooIntakeQueueQuery::TAB_BASELINE)
                ->action(function (SourceRecord $record) use ($queue, $workspace, $source): void {
                    $user = Auth::user();
                    if (! $user instanceof User) {
                        return;
                    }

                    try {
                        $queue->addBaselineToQueue($user, $workspace, $source, $record);
                        Notification::make()->title(__('odoo.queue.notifications.added_to_queue'))->success()->send();
                    } catch (\Throwable $throwable) {
                        OdooUiExceptionMapper::notify($this, $throwable);
                    }
                }),
        ];
    }

    /**
     * @return list<BulkAction>
     */
    private function bulkActions(DataSource $source, Workspace $workspace, bool $canManage): array
    {
        if (! $canManage) {
            return [];
        }

        $actions = [];

        if ($this->tab === OdooIntakeQueueQuery::TAB_NEW) {
            $actions[] = BulkAction::make('bulk_create')
                ->label(__('odoo.queue.actions.bulk_create'))
                ->requiresConfirmation()
                ->modalHeading(__('odoo.queue.bulk_create.modal_heading'))
                ->modalSubmitActionLabel(__('odoo.queue.bulk_create.modal_submit'))
                ->modalDescription(function (Collection $records): string {
                    $total = $records->count();
                    $conflicts = $records->filter(fn (SourceRecord $r): bool => $r->conflict_code !== null)->count();

                    return __('odoo.queue.bulk_create.confirm', [
                        'total' => $total,
                        'conflicts' => $conflicts,
                    ]);
                })
                ->action(function (Collection $records) use ($source, $workspace): void {
                    $user = Auth::user();
                    if (! $user instanceof User) {
                        return;
                    }

                    $service = app(OdooIntakeQueueService::class);
                    $ids = $records->pluck('id')->map(fn ($id): string => (string) $id)->all();

                    try {
                        $result = $service->bulkCreateCards($user, $workspace, $source, $ids, []);
                    } catch (\Throwable $throwable) {
                        OdooUiExceptionMapper::notify($this, $throwable);

                        return;
                    }

                    $hasIssues = $result['skipped'] > 0 || $result['failed'] > 0;

                    $notification = Notification::make()
                        ->title(__('odoo.queue.notifications.bulk_result', [
                            'created' => $result['created'],
                            'skipped' => $result['skipped'],
                            'failed' => $result['failed'],
                        ]));

                    if ($hasIssues) {
                        $body = implode("\n", array_slice($result['errors'], 0, 5));
                        $notification->warning()->body($body !== '' ? $body : null);
                    } else {
                        $notification->success();
                    }

                    $notification->send();
                    $this->afterIntakeMutation();
                })
                ->deselectRecordsAfterCompletion();
        }

        if ($this->tab === OdooIntakeQueueQuery::TAB_BASELINE) {
            $actions[] = BulkAction::make('bulk_add_to_queue')
                ->label(__('odoo.queue.actions.bulk_add_to_queue'))
                ->requiresConfirmation()
                ->modalHeading(__('odoo.queue.bulk_add_to_queue.modal_heading'))
                ->modalSubmitActionLabel(__('odoo.queue.bulk_add_to_queue.modal_submit'))
                ->action(function (Collection $records) use ($source, $workspace): void {
                    $user = Auth::user();
                    if (! $user instanceof User) {
                        return;
                    }

                    $service = app(OdooIntakeQueueService::class);
                    $ids = $records->pluck('id')->map(fn ($id): string => (string) $id)->all();

                    try {
                        $added = $service->bulkAddBaselineToQueue($user, $workspace, $source, $ids);
                        Notification::make()
                            ->title(__('odoo.queue.notifications.bulk_added_to_queue', ['count' => $added]))
                            ->success()
                            ->send();
                    } catch (\Throwable $throwable) {
                        OdooUiExceptionMapper::notify($this, $throwable);
                    }
                })
                ->deselectRecordsAfterCompletion();
        }

        return $actions;
    }

    /**
     * @return array<string, string>
     */
    private function productSearchOptions(Workspace $workspace, string $search): array
    {
        $search = trim($search);

        if ($search === '') {
            return [];
        }

        $needle = mb_strtolower($search);

        $products = Product::withoutWorkspaceScope()
            ->where('workspace_id', $workspace->id)
            ->where(function ($q) use ($search): void {
                $q->where('sku', 'like', "%{$search}%")
                    ->orWhere('barcode_ean', 'like', "%{$search}%")
                    ->orWhere('name', 'like', "%{$search}%");
            })
            ->limit(40)
            ->get()
            ->sortByDesc(function (Product $product) use ($needle): int {
                $score = 0;
                foreach ([$product->sku, $product->barcode_ean] as $value) {
                    if ($value === null || $value === '') {
                        continue;
                    }

                    $lower = mb_strtolower($value);
                    if ($lower === $needle) {
                        $score += 100;
                    } elseif (str_starts_with($lower, $needle)) {
                        $score += 60;
                    } elseif (str_contains($lower, $needle)) {
                        $score += 30;
                    }
                }

                return $score;
            });

        $options = [];

        foreach ($products->take(20) as $product) {
            $label = $product->name;
            if ($product->sku) {
                $label .= ' · '.$product->sku;
            }
            if ($product->barcode_ean) {
                $label .= ' · '.$product->barcode_ean;
            }
            $options[(string) $product->id] = $label;
        }

        return $options;
    }

    private function userCanManage(Workspace $workspace): bool
    {
        $user = Auth::user();

        return $user instanceof User
            && app(ConnectorAuthorization::class)->canManage($user, $workspace);
    }
}
