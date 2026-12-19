<?php

namespace App\Filament\Resources\ProductResource\Concerns;

use App\Enums\ExternalRecordLinkRemoteCatalogPresence;
use App\Enums\ProductLifecycleStatus;
use App\Enums\TagBulkOperation;
use App\Filament\Resources\ProductResource;
use App\Filament\Resources\ProductResource\Pages\ListProducts;
use App\Models\Brand;
use App\Models\ExternalRecordLink;
use App\Models\Product;
use App\Models\ProductType;
use App\Models\SyncConfigurationProductSelection;
use App\Services\Pricing\PricingSqlExpressions;
use App\Services\Pricing\ProductPricingSummary;
use App\Services\Sync\ProductChannelSelectionService;
use App\Support\AdminAvailabilityPresenter;
use App\Support\ProductFields\AdminProductMargin;
use App\Support\ProductFields\MarginToggle;
use App\Support\ProductFields\ProductColumnVisibility;
use App\Support\Workspace\WorkspaceContext;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\HtmlString;
use Livewire\Livewire;

/**
 * @mixin ProductResource
 */
trait ConfiguresProductListTables
{
    public static function table(Table $table): Table
    {
        return self::configureMasterProductsTable($table);
    }

    public static function configureMasterProductsTable(Table $table): Table
    {
        $panel = 'admin';
        $toggleable = ProductColumnVisibility::toggleableColumns($panel);

        return self::applySharedListTableBehavior($table)
            ->columns([
                ...self::masterCatalogVisibleColumns($toggleable),
                ...self::masterCatalogHiddenColumns($toggleable),
            ])
            ->filters(self::masterCatalogFilters())
            ->toolbarActions([
                self::makeChannelBulkAction(adding: true),
                self::makeCategoryBulkAction()->color('gray'),
                BulkActionGroup::make([
                    self::makeChannelBulkAction(adding: false),
                    ...self::tagBulkActions(),
                ]),
            ]);
    }

    public static function configureB2bProductsTable(Table $table): Table
    {
        $panel = 'admin';
        $toggleable = ProductColumnVisibility::toggleableColumns($panel);

        return self::applySharedListTableBehavior($table)
            ->columns([
                ...self::b2bCatalogVisibleColumns($toggleable),
                ...self::b2bCatalogHiddenColumns($toggleable),
            ])
            ->filters(self::b2bCatalogFilters())
            ->toolbarActions([
                self::makeTagBulkAction(
                    operation: TagBulkOperation::Add,
                    name: 'add_tags',
                    label: 'Додати теги',
                    icon: 'heroicon-o-plus-circle',
                    successTitle: 'Теги додано',
                    failureTitle: 'Не вдалося додати теги',
                )->color('primary'),
                self::makeCategoryBulkAction()->color('gray'),
                BulkActionGroup::make([
                    self::makeTagBulkAction(
                        operation: TagBulkOperation::Remove,
                        name: 'remove_tags',
                        label: 'Видалити теги',
                        icon: 'heroicon-o-minus-circle',
                        successTitle: 'Теги видалено',
                        failureTitle: 'Не вдалося видалити теги',
                    ),
                ]),
            ]);
    }

    private static function applySharedListTableBehavior(Table $table): Table
    {
        return $table
            ->defaultSort('sku')
            ->toggleColumnsTriggerAction(
                fn (Action $action) => $action
                    ->label('Стовпці')
                    ->tooltip('Стовпці')
            )
            ->recordUrl(null)
            ->recordAction('view')
            ->recordActions([
                ViewAction::make()
                    ->extraAttributes(['class' => 'bp-admin-row-view-action-hidden'])
                    ->slideOver()
                    ->extraModalFooterActions(fn (Product $record) => [
                        Action::make('open_full_page_footer')
                            ->label('Відкрити повну картку')
                            ->icon('heroicon-m-arrow-top-right-on-square')
                            ->color('gray')
                            ->url(static::getUrl('view', [
                                'record' => $record,
                                ...static::listContextParameters(),
                            ]))
                            ->openUrlInNewTab(),
                    ]),
            ]);
    }

    /**
     * @param  list<string>  $toggleable
     * @return list<ImageColumn|TextColumn>
     */
    private static function masterCatalogVisibleColumns(array $toggleable): array
    {
        return [
            ...self::photoNameSkuBrandCategoryColumns($toggleable),
            TextColumn::make('product_type_display')
                ->label(__('products.columns.product_type'))
                ->getStateUsing(fn (Product $record): string => self::productTypeDisplayLabel($record->productType))
                ->sortable(query: fn (Builder $query, string $direction): Builder => $query->orderBy(
                    ProductType::withoutWorkspaceScope()
                        ->select('code')
                        ->whereColumn('product_types.id', 'products.product_type_id')
                        ->whereColumn('product_types.workspace_id', 'products.workspace_id')
                        ->limit(1),
                    $direction,
                ))
                ->toggleable(),
            self::lifecycleStatusColumn(),
            self::dataStateColumn(),
            self::syncChannelsColumn(),
            self::updatedAtColumn(),
        ];
    }

    /**
     * @param  list<string>  $toggleable
     * @return list<TextColumn>
     */
    private static function masterCatalogHiddenColumns(array $toggleable): array
    {
        return [
            TextColumn::make('barcode_ean')
                ->label('EAN')
                ->searchable()
                ->sortable()
                ->placeholder('—')
                ->toggleable(in_array('barcode_ean', $toggleable), isToggledHiddenByDefault: true),

            TextColumn::make('merchant_type')
                ->label('Внутрішня класифікація')
                ->searchable()
                ->sortable()
                ->placeholder('—')
                ->toggleable(in_array('merchant_type', $toggleable), isToggledHiddenByDefault: true),

            TextColumn::make('tags.name')
                ->label('Теги')
                ->placeholder('—')
                ->toggleable(in_array('tags', $toggleable), isToggledHiddenByDefault: true),
        ];
    }

    /**
     * @param  list<string>  $toggleable
     * @return list<ImageColumn|TextColumn>
     */
    private static function b2bCatalogVisibleColumns(array $toggleable): array
    {
        return [
            ...self::photoNameSkuBrandCategoryColumns($toggleable),
            TextColumn::make('admin_sale_price')
                ->label('Ціна')
                ->getStateUsing(fn (Product $record): ?string => app(ProductPricingSummary::class)->formatDefaultSalePrice($record))
                ->placeholder('—'),

            TextColumn::make('stock_status')
                ->label('Наявність')
                ->getStateUsing(fn (Product $record): string => AdminAvailabilityPresenter::adminLabel($record))
                ->badge()
                ->color(fn (string $state): string => AdminAvailabilityPresenter::badgeColor($state))
                ->sortable(query: function (Builder $query, string $direction): Builder {
                    $netQty = AdminAvailabilityPresenter::netQtySql();
                    $minExpectedDate = AdminAvailabilityPresenter::earliestExpectedDateSql();

                    $priorityExpr = "CASE
                            WHEN {$netQty} > 0 THEN 0
                            WHEN {$minExpectedDate} IS NOT NULL THEN 1
                            ELSE 2
                        END";

                    return $query
                        ->orderByRaw("{$priorityExpr} {$direction}")
                        ->orderByRaw("{$netQty} DESC")
                        ->orderByRaw("{$minExpectedDate} ASC");
                }),

            self::lifecycleStatusColumn(),
        ];
    }

    /**
     * @param  list<string>  $toggleable
     * @return list<ImageColumn|TextColumn>
     */
    private static function photoNameSkuBrandCategoryColumns(array $toggleable): array
    {
        return [
            ImageColumn::make('first_image')
                ->label('Фото')
                ->state(fn (Product $record): ?string => self::firstImage($record))
                ->size(48)
                ->defaultImageUrl(fn () => 'data:image/svg+xml,'.rawurlencode(self::placeholderSvg(48)))
                ->extraImgAttributes(fn (Product $record): array => self::lightboxImgAttributes($record))
                ->toggleable(in_array('photo', $toggleable)),

            TextColumn::make('name')
                ->label('Назва')
                ->searchable()
                ->sortable()
                ->limit(50),

            TextColumn::make('sku')
                ->label('Артикул')
                ->searchable()
                ->sortable(),

            TextColumn::make('brand.name')
                ->label('Бренд')
                ->searchable(query: fn (Builder $query, string $search): Builder => $query->whereHas(
                    'brand',
                    fn (Builder $brandQuery): Builder => $brandQuery->where('name', 'like', '%'.addcslashes($search, '%_\\\\').'%'),
                ))
                ->sortable(query: fn (Builder $query, string $direction): Builder => $query->orderBy(
                    Brand::withoutWorkspaceScope()
                        ->select('name')
                        ->whereColumn('brands.id', 'products.brand_id')
                        ->whereColumn('brands.workspace_id', 'products.workspace_id')
                        ->limit(1),
                    $direction,
                ))
                ->toggleable(in_array('brand', $toggleable)),

            TextColumn::make('category.name')
                ->label(__('products.fields.b2b_category'))
                ->sortable()
                ->placeholder('—')
                ->formatStateUsing(fn (?string $state): string => filled($state) ? $state : '—')
                ->toggleable(in_array('category', $toggleable)),
        ];
    }

    private static function lifecycleStatusColumn(): TextColumn
    {
        return TextColumn::make('lifecycle_status')
            ->label('Статус')
            ->getStateUsing(fn (Product $record): string => self::productLifecycleLabel($record))
            ->badge()
            ->color(fn (string $state): string => self::productLifecycleColor($state))
            ->sortable(query: function (Builder $query, string $direction): Builder {
                return $query->orderBy('lifecycle_status', $direction)->orderBy('id', $direction);
            });
    }

    private static function dataStateColumn(): TextColumn
    {
        return TextColumn::make('data_state')
            ->label(__('products.columns.data_state'))
            ->getStateUsing(function (Product $record, ListProducts $livewire): string {
                $summary = $livewire->dataStateFor($record);
                $indicator = match (true) {
                    $summary->redIssueCount > 0 => ' 🔴'.$summary->redIssueCount,
                    $summary->yellowIssueCount > 0 => ' 🟡'.$summary->yellowIssueCount,
                    default => '',
                };

                return $summary->percentage.'%'.$indicator;
            })
            ->badge()
            ->color(fn (Product $record, ListProducts $livewire): string => match ($livewire->dataStateFor($record)->band) {
                'red' => 'danger',
                'yellow' => 'warning',
                default => 'success',
            })
            ->tooltip(function (Product $record, ListProducts $livewire): string {
                $missing = $livewire->dataStateFor($record)->missing;
                $detail = $missing === []
                    ? 'Усі відстежувані поля заповнені'
                    : 'Відсутні: '.implode(', ', $missing);

                return __('products.columns.data_state_tooltip_prefix')."\n".$detail;
            });
    }

    private static function syncChannelsColumn(): TextColumn
    {
        return TextColumn::make('sync_channels')
            ->label(__('product_channels.columns.channels'))
            ->getStateUsing(fn (Product $record): array => $record->syncChannelSelections
                ->map(fn (SyncConfigurationProductSelection $selection): ?string => $selection->syncConfiguration
                    ? app(ProductChannelSelectionService::class)->channelLabel($selection->syncConfiguration)
                    : null)
                ->filter()
                ->values()
                ->all())
            ->badge()
            ->placeholder('—');
    }

    private static function updatedAtColumn(): TextColumn
    {
        return TextColumn::make('updated_at')
            ->label(__('products.columns.updated_at'))
            ->dateTime('d.m.Y H:i')
            ->sortable();
    }

    /**
     * @param  list<string>  $toggleable
     * @return list<TextColumn>
     */
    private static function b2bCatalogHiddenColumns(array $toggleable): array
    {
        return [
            TextColumn::make('barcode_ean')
                ->label('EAN')
                ->searchable()
                ->sortable()
                ->placeholder('—')
                ->toggleable(in_array('barcode_ean', $toggleable), isToggledHiddenByDefault: true),

            TextColumn::make('rrp')
                ->label('РРЦ')
                ->getStateUsing(fn (Product $record): ?string => app(ProductPricingSummary::class)->formatRrp($record))
                ->placeholder('—')
                ->toggleable(in_array('rrp', $toggleable), isToggledHiddenByDefault: true)
                ->sortable(query: function (Builder $query, string $direction): Builder {
                    return $query->orderByRaw(
                        'COALESCE('.PricingSqlExpressions::maxRrpSqlForProduct('products.id').", 0) {$direction}"
                    );
                }),

            TextColumn::make('cost_price_summary')
                ->label('Собівартість')
                ->getStateUsing(fn (Product $record): ?string => app(ProductPricingSummary::class)->formatCostPrice($record))
                ->placeholder('—')
                ->visible(fn (): bool => self::canManageCurrentWorkspaceProductCost())
                ->toggleable(in_array('cost_price', $toggleable), isToggledHiddenByDefault: true)
                ->sortable(query: function (Builder $query, string $direction): Builder {
                    return $query->orderByRaw(
                        "(SELECT MIN(pv.cost_price)
                              FROM product_variants pv
                              WHERE pv.product_id = products.id
                              AND pv.is_active = 1
                              AND pv.cost_price IS NOT NULL) {$direction}"
                    );
                }),

            TextColumn::make('margin')
                ->label(fn (): HtmlString => MarginToggle::labelHtml(
                    Livewire::current()?->marginFormat ?? 'percent'
                ))
                ->getStateUsing(fn (Product $record): ?string => AdminProductMargin::formatted(
                    $record,
                    Livewire::current()?->marginFormat ?? 'percent'
                ))
                ->color(fn (Product $record): ?string => AdminProductMargin::isNegative($record) ? 'danger' : null)
                ->placeholder('—')
                ->visible(fn (): bool => self::canManageCurrentWorkspaceProductCost())
                ->toggleable(in_array('margin', $toggleable), isToggledHiddenByDefault: true)
                ->sortable(query: function (Builder $query, string $direction): Builder {
                    return $query->orderByRaw(
                        PricingSqlExpressions::adminMarginSortSql('products.id')." {$direction}"
                    );
                }),

            TextColumn::make('merchant_type')
                ->label('Внутрішня класифікація')
                ->searchable()
                ->sortable()
                ->placeholder('—')
                ->toggleable(in_array('merchant_type', $toggleable), isToggledHiddenByDefault: true),

            TextColumn::make('tags.name')
                ->label('Теги')
                ->placeholder('—')
                ->toggleable(in_array('tags', $toggleable), isToggledHiddenByDefault: true),
        ];
    }

    /**
     * @return list<SelectFilter|TernaryFilter>
     */
    private static function masterCatalogFilters(): array
    {
        return [
            SelectFilter::make('category_id')
                ->label(__('products.filters.b2b_categories'))
                ->relationship('category', 'name')
                ->multiple()
                ->preload(),

            SelectFilter::make('brand_id')
                ->label('Бренди')
                ->relationship('brand', 'name')
                ->multiple()
                ->preload(),

            ...self::missingFieldTernaryFilters(),

            SelectFilter::make('status')
                ->label('Статус')
                ->placeholder('Всі')
                ->options([
                    'working' => 'Чернетки й активні',
                    ProductLifecycleStatus::Draft->value => 'Тільки чернетки',
                    ProductLifecycleStatus::Active->value => 'Тільки активні',
                    ProductLifecycleStatus::Archived->value => 'Тільки архівні',
                ])
                ->default('working')
                ->query(function (Builder $query, array $data): Builder {
                    return match ($data['value'] ?? null) {
                        'working' => $query->whereIn('lifecycle_status', [
                            ProductLifecycleStatus::Draft->value,
                            ProductLifecycleStatus::Active->value,
                        ]),
                        ProductLifecycleStatus::Draft->value => $query->where('lifecycle_status', ProductLifecycleStatus::Draft->value),
                        ProductLifecycleStatus::Active->value => $query->where('lifecycle_status', ProductLifecycleStatus::Active->value),
                        ProductLifecycleStatus::Archived->value => $query->where('lifecycle_status', ProductLifecycleStatus::Archived->value),
                        default => $query,
                    };
                }),

            SelectFilter::make('tags')
                ->label('Теги')
                ->relationship('tags', 'name')
                ->multiple()
                ->searchable()
                ->preload(),

            SelectFilter::make('merchant_type')
                ->label('Внутрішня класифікація')
                ->options(fn (): array => Product::query()
                    ->distinct()
                    ->orderBy('merchant_type')
                    ->whereNotNull('merchant_type')
                    ->where('merchant_type', '!=', '')
                    ->pluck('merchant_type', 'merchant_type')
                    ->toArray())
                ->multiple(),

            SelectFilter::make('product_type_id')
                ->label(__('products.filters.product_type'))
                ->options(fn (): array => ProductType::withoutWorkspaceScope()
                    ->where('workspace_id', app(WorkspaceContext::class)->id())
                    ->orderBy('code')
                    ->get()
                    ->mapWithKeys(fn (ProductType $type): array => [
                        $type->id => self::productTypeDisplayLabel($type),
                    ])
                    ->all())
                ->multiple()
                ->searchable(),

            SelectFilter::make('sync_channel')
                ->label(__('product_channels.filter.label'))
                ->options(fn (): array => app(ProductChannelSelectionService::class)
                    ->channelOptions(app(WorkspaceContext::class)->current()))
                ->query(function (Builder $query, array $data): Builder {
                    $configurationId = $data['value'] ?? null;

                    if (! is_string($configurationId) || $configurationId === '') {
                        return $query;
                    }

                    return $query->whereIn(
                        'products.id',
                        SyncConfigurationProductSelection::withoutWorkspaceScope()
                            ->select('product_id')
                            ->where('workspace_id', app(WorkspaceContext::class)->id())
                            ->where('sync_configuration_id', $configurationId),
                    );
                }),

            TernaryFilter::make('deleted_in_magento')
                ->label(__('products.filters.deleted_in_magento'))
                ->queries(
                    true: fn (Builder $query): Builder => $query->where(function (Builder $inner): void {
                        $workspaceId = app(WorkspaceContext::class)->id();
                        $inner->whereIn('products.id', ExternalRecordLink::withoutWorkspaceScope()
                            ->select('product_id')
                            ->where('workspace_id', $workspaceId)
                            ->whereNotNull('product_id')
                            ->where('remote_catalog_presence', ExternalRecordLinkRemoteCatalogPresence::DeletedInRemote->value))
                            ->orWhereIn('products.id', ExternalRecordLink::withoutWorkspaceScope()
                                ->select('product_variants.product_id')
                                ->join('product_variants', 'product_variants.id', '=', 'external_record_links.product_variant_id')
                                ->where('external_record_links.workspace_id', $workspaceId)
                                ->whereNotNull('external_record_links.product_variant_id')
                                ->where('external_record_links.remote_catalog_presence', ExternalRecordLinkRemoteCatalogPresence::DeletedInRemote->value));
                    }),
                    false: fn (Builder $query): Builder => $query,
                    blank: fn (Builder $query): Builder => $query,
                ),
        ];
    }

    /**
     * @return list<SelectFilter|TernaryFilter>
     */
    private static function b2bCatalogFilters(): array
    {
        return [
            SelectFilter::make('category_id')
                ->label(__('products.filters.b2b_categories'))
                ->relationship('category', 'name')
                ->multiple()
                ->preload(),

            SelectFilter::make('brand_id')
                ->label('Бренди')
                ->relationship('brand', 'name')
                ->multiple()
                ->preload(),

            SelectFilter::make('status')
                ->label('Статус')
                ->placeholder('Всі')
                ->options([
                    'working' => 'Чернетки й активні',
                    ProductLifecycleStatus::Draft->value => 'Тільки чернетки',
                    ProductLifecycleStatus::Active->value => 'Тільки активні',
                    ProductLifecycleStatus::Archived->value => 'Тільки архівні',
                ])
                ->default('working')
                ->query(function (Builder $query, array $data): Builder {
                    return match ($data['value'] ?? null) {
                        'working' => $query->whereIn('lifecycle_status', [
                            ProductLifecycleStatus::Draft->value,
                            ProductLifecycleStatus::Active->value,
                        ]),
                        ProductLifecycleStatus::Draft->value => $query->where('lifecycle_status', ProductLifecycleStatus::Draft->value),
                        ProductLifecycleStatus::Active->value => $query->where('lifecycle_status', ProductLifecycleStatus::Active->value),
                        ProductLifecycleStatus::Archived->value => $query->where('lifecycle_status', ProductLifecycleStatus::Archived->value),
                        default => $query,
                    };
                }),

            SelectFilter::make('availability')
                ->label('Наявність')
                ->placeholder('Всі')
                ->options([
                    'in_stock' => AdminAvailabilityPresenter::BUCKET_IN_STOCK,
                    'expected' => AdminAvailabilityPresenter::BUCKET_EXPECTED,
                    'out_of_stock' => AdminAvailabilityPresenter::BUCKET_OUT_OF_STOCK,
                ])
                ->query(function (Builder $query, array $data): Builder {
                    $netQty = AdminAvailabilityPresenter::netQtySql();
                    $expectedDate = AdminAvailabilityPresenter::earliestExpectedDateSql();

                    return match ($data['value'] ?? null) {
                        'in_stock' => $query->whereRaw("{$netQty} > 0"),
                        'expected' => $query->whereRaw("{$netQty} <= 0")
                            ->whereRaw("{$expectedDate} IS NOT NULL"),
                        'out_of_stock' => $query->whereRaw("{$netQty} <= 0")
                            ->whereRaw("{$expectedDate} IS NULL"),
                        default => $query,
                    };
                }),

            SelectFilter::make('tags')
                ->label('Теги')
                ->relationship('tags', 'name')
                ->multiple()
                ->searchable()
                ->preload(),

            SelectFilter::make('merchant_type')
                ->label('Внутрішня класифікація')
                ->options(fn (): array => Product::query()
                    ->distinct()
                    ->orderBy('merchant_type')
                    ->whereNotNull('merchant_type')
                    ->where('merchant_type', '!=', '')
                    ->pluck('merchant_type', 'merchant_type')
                    ->toArray())
                ->multiple(),
        ];
    }

    /**
     * @return list<TernaryFilter>
     */
    private static function missingFieldTernaryFilters(): array
    {
        return [
            TernaryFilter::make('missing_name')
                ->label('Без назви')
                ->queries(
                    true: fn (Builder $query): Builder => $query->where(fn (Builder $inner): Builder => $inner
                        ->whereNull('products.name')
                        ->orWhere('products.name', '')),
                    false: fn (Builder $query): Builder => $query,
                    blank: fn (Builder $query): Builder => $query,
                ),

            TernaryFilter::make('missing_category')
                ->label(__('products.filters.missing_b2b_category'))
                ->queries(
                    true: fn (Builder $query): Builder => $query->whereNull('products.category_id'),
                    false: fn (Builder $query): Builder => $query,
                    blank: fn (Builder $query): Builder => $query,
                ),

            TernaryFilter::make('missing_brand')
                ->label('Без бренду')
                ->queries(
                    true: fn (Builder $query): Builder => $query->whereNull('products.brand_id'),
                    false: fn (Builder $query): Builder => $query,
                    blank: fn (Builder $query): Builder => $query,
                ),

            TernaryFilter::make('missing_description')
                ->label('Без опису')
                ->queries(
                    true: fn (Builder $query): Builder => $query->where(fn (Builder $inner): Builder => $inner
                        ->whereNull('products.description')
                        ->orWhere('products.description', '')),
                    false: fn (Builder $query): Builder => $query,
                    blank: fn (Builder $query): Builder => $query,
                ),
        ];
    }

    private static function productTypeDisplayLabel(?ProductType $type): string
    {
        if ($type === null) {
            return '—';
        }

        $labels = $type->localized_labels ?? [];

        return (string) ($labels['uk'] ?? $labels['en'] ?? $type->code ?? '—');
    }

    /**
     * @return list<BulkAction>
     */
    private static function tagBulkActions(): array
    {
        return [
            self::makeTagBulkAction(
                operation: TagBulkOperation::Add,
                name: 'add_tags',
                label: 'Додати теги',
                icon: 'heroicon-o-plus-circle',
                successTitle: 'Теги додано',
                failureTitle: 'Не вдалося додати теги',
            ),
            self::makeTagBulkAction(
                operation: TagBulkOperation::Remove,
                name: 'remove_tags',
                label: 'Видалити теги',
                icon: 'heroicon-o-minus-circle',
                successTitle: 'Теги видалено',
                failureTitle: 'Не вдалося видалити теги',
            ),
        ];
    }
}
