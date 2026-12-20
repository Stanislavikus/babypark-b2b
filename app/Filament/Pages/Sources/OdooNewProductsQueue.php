<?php

namespace App\Filament\Pages\Sources;

use App\Models\Category;
use App\Models\DataSource;
use App\Models\Product;
use App\Models\SourceRecord;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Sources\Odoo\OdooDataSourceLocator;
use App\Services\Sources\Odoo\OdooIntakeQueueQuery;
use App\Services\Sources\Odoo\OdooIntakeQueueService;
use App\Services\Sources\Odoo\OdooManualReadDispatchService;
use App\Services\Sources\Odoo\OdooSourceHealth;
use App\Support\Connectors\ConnectorAuthorization;
use App\Support\Sources\Odoo\OdooIntakeConflictLabels;
use App\Support\Workspace\WorkspaceContext;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Tables\Actions\Action;
use Filament\Tables\Actions\BulkAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Url;

class OdooNewProductsQueue extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-inbox-arrow-down';

    protected static ?string $slug = 'data-sources/odoo/queue';

    protected string $view = 'filament.pages.sources.odoo-new-products-queue';

    #[Url]
    public string $tab = OdooIntakeQueueQuery::TAB_NEW;

    public ?array $healthView = null;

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

        $count = app(OdooSourceHealth::class)->queuedUnlinkedCount($source);

        return $count > 0 ? (string) $count : null;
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
        $this->refreshHealth();
    }

    public function setTab(string $tab): void
    {
        $this->tab = $tab;
        $this->resetTable();
    }

    public function table(Table $table): Table
    {
        $workspace = app(WorkspaceContext::class)->current();
        $source = app(OdooDataSourceLocator::class)->forWorkspace($workspace);

        if ($source === null) {
            return $table->query(SourceRecord::query()->whereRaw('1=0'));
        }

        $queryService = app(OdooIntakeQueueQuery::class);

        return $table
            ->query(fn (): Builder => $queryService->base($source, $this->tab))
            ->columns($this->tableColumns($source))
            ->recordActions($this->recordActions())
            ->bulkActions($this->tab === OdooIntakeQueueQuery::TAB_NEW ? $this->bulkActions($source, $workspace) : [])
            ->paginated([25, 50, 100]);
    }

    /**
     * @return list<TextColumn>
     */
    private function tableColumns(DataSource $source): array
    {
        $columns = [
            TextColumn::make('source_snapshot.name')
                ->label(__('odoo.queue.columns.name'))
                ->searchable(),
            TextColumn::make('sku')
                ->label(__('odoo.queue.columns.sku')),
            TextColumn::make('barcode')
                ->label(__('odoo.queue.columns.barcode')),
            TextColumn::make('source_snapshot.categ_id')
                ->label(__('odoo.queue.columns.category'))
                ->formatStateUsing(function ($state): string {
                    if (is_array($state) && isset($state['name'])) {
                        return (string) $state['name'];
                    }

                    return '';
                }),
            TextColumn::make('source_snapshot.create_date')
                ->label(__('odoo.queue.columns.created_in_odoo')),
            TextColumn::make('source_snapshot.active')
                ->label(__('odoo.queue.columns.odoo_active'))
                ->formatStateUsing(fn ($state): string => $state ? __('odoo.queue.odoo_active.yes') : __('odoo.queue.odoo_active.no')),
        ];

        if ($this->tab === OdooIntakeQueueQuery::TAB_REMOTE_SKU_CHANGES) {
            $columns[] = TextColumn::make('product.sku')
                ->label(__('odoo.queue.columns.platform_sku'));
            $columns[] = TextColumn::make('sku')
                ->label(__('odoo.queue.columns.odoo_sku'));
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
    private function recordActions(): array
    {
        if ($this->tab === OdooIntakeQueueQuery::TAB_REMOTE_SKU_CHANGES) {
            return [];
        }

        $user = Auth::user();
        $canManage = $user instanceof User
            && app(ConnectorAuthorization::class)->canManage($user, app(WorkspaceContext::class)->current());

        if (! $canManage) {
            return [];
        }

        $queue = app(OdooIntakeQueueService::class);
        $workspace = app(WorkspaceContext::class)->current();
        $source = app(OdooDataSourceLocator::class)->forWorkspace($workspace);

        if ($source === null) {
            return [];
        }

        return [
            Action::make('create_card')
                ->label(__('odoo.queue.actions.create_card'))
                ->disabled(fn (SourceRecord $record): bool => $record->conflict_code !== null)
                ->tooltip(fn (SourceRecord $record): ?string => $record->conflict_code !== null ? __('odoo.intake.errors.conflict_blocks_create') : null)
                ->form([
                    TextInput::make('name')->required()->default(fn (SourceRecord $record): string => (string) ($record->source_snapshot['name'] ?? '')),
                    TextInput::make('sku')->default(fn (SourceRecord $record): ?string => $record->sku),
                    TextInput::make('barcode_ean')->default(fn (SourceRecord $record): ?string => $record->barcode),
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
                    $queue->createCard($workspace, $source, $record, $data);
                    Notification::make()->title(__('odoo.queue.notifications.created'))->success()->send();
                }),
            Action::make('link')
                ->label(__('odoo.queue.actions.link'))
                ->form([
                    Select::make('product_id')
                        ->label(__('odoo.queue.fields.product'))
                        ->searchable()
                        ->getSearchResultsUsing(function (string $search) use ($workspace): array {
                            return Product::withoutWorkspaceScope()
                                ->where('workspace_id', $workspace->id)
                                ->where(function ($q) use ($search): void {
                                    $q->where('sku', 'like', "%{$search}%")
                                        ->orWhere('barcode_ean', 'like', "%{$search}%")
                                        ->orWhere('name', 'like', "%{$search}%");
                                })
                                ->limit(20)
                                ->pluck('name', 'id')
                                ->all();
                        }),
                ])
                ->visible(fn (): bool => $this->tab === OdooIntakeQueueQuery::TAB_NEW)
                ->action(function (SourceRecord $record, array $data) use ($queue): void {
                    $product = Product::withoutWorkspaceScope()->findOrFail($data['product_id']);
                    $queue->linkToProduct($record, $product);
                    Notification::make()->title(__('odoo.queue.notifications.linked'))->success()->send();
                }),
            Action::make('dismiss')
                ->label(__('odoo.queue.actions.dismiss'))
                ->visible(fn (): bool => $this->tab === OdooIntakeQueueQuery::TAB_NEW)
                ->action(function (SourceRecord $record) use ($queue): void {
                    $queue->dismiss($record);
                    Notification::make()->title(__('odoo.queue.notifications.dismissed'))->success()->send();
                }),
            Action::make('restore')
                ->label(__('odoo.queue.actions.restore'))
                ->visible(fn (): bool => $this->tab === OdooIntakeQueueQuery::TAB_DISMISSED)
                ->action(function (SourceRecord $record) use ($queue): void {
                    $queue->restoreToQueue($record);
                    Notification::make()->title(__('odoo.queue.notifications.restored'))->success()->send();
                }),
            Action::make('add_to_queue')
                ->label(__('odoo.queue.actions.add_to_queue'))
                ->visible(fn (): bool => $this->tab === OdooIntakeQueueQuery::TAB_BASELINE)
                ->action(function (SourceRecord $record) use ($queue): void {
                    $queue->addBaselineToQueue($record);
                    Notification::make()->title(__('odoo.queue.notifications.added_to_queue'))->success()->send();
                }),
        ];
    }

    /**
     * @return list<BulkAction>
     */
    private function bulkActions(DataSource $source, Workspace $workspace): array
    {
        return [
            BulkAction::make('bulk_create')
                ->label(__('odoo.queue.actions.bulk_create'))
                ->requiresConfirmation()
                ->action(function (Collection $records) use ($source, $workspace): void {
                    $service = app(OdooIntakeQueueService::class);
                    $ids = $records->pluck('id')->map(fn ($id): string => (string) $id)->all();
                    $result = $service->bulkCreateCards($workspace, $source, $ids, []);

                    Notification::make()
                        ->title(__('odoo.queue.notifications.bulk_result', $result))
                        ->success()
                        ->send();
                })
                ->deselectRecordsAfterCompletion(),
        ];
    }

    public function dispatchReadNow(OdooManualReadDispatchService $dispatch, OdooDataSourceLocator $locator): void
    {
        $source = $locator->forWorkspace(app(WorkspaceContext::class)->current());

        if ($source === null) {
            return;
        }

        $dispatch->dispatch($source);
        Notification::make()->title(__('odoo.health.read_now.queued'))->success()->send();
    }

    private function refreshHealth(): void
    {
        $source = app(OdooDataSourceLocator::class)->forWorkspace(app(WorkspaceContext::class)->current());

        if ($source === null) {
            $this->healthView = null;

            return;
        }

        $health = app(OdooSourceHealth::class);
        $report = $health->for($source);

        $this->healthView = [
            'chip' => $health->chipStatus($source, $report),
            'queued' => $health->queuedUnlinkedCount($source),
            'dismissed' => $health->dismissedCount($source),
            'conflicts' => $health->openConflictCount($source),
            'last_success' => $health->lastSuccessfulReadAt($source)?->toIso8601String(),
            'next_read' => $health->nextScheduledReadAt($source)?->toIso8601String(),
            'key_warnings' => $report->keyWarnings,
            'scopes' => $report->scopes,
            'can_read_now' => app(OdooManualReadDispatchService::class)->canDispatchNow($source),
        ];
    }
}
