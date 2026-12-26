<?php

namespace App\Filament\Tables;

use App\Enums\ProductLifecycleStatus;
use App\Filament\Resources\ProductResource;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\SyncConfigurationProductSelection;
use App\Services\Sync\ProductChannelIntakeRuleService;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/** The catalog without the products a channel already has, to tick what should enter the channel. */
final class ChannelProductPickerTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->query(fn (Table $table): Builder => self::query($table->getArguments()))
            ->columns([
                ImageColumn::make('picker_image')
                    ->label(__('product_channels.workbench.columns.image'))
                    ->state(fn (Product $record): ?string => ProductResource::firstImage($record))
                    ->size(44)
                    ->defaultImageUrl(fn (): string => 'data:image/svg+xml,'.rawurlencode(ProductResource::placeholderSvg(44))),
                TextColumn::make('sku')
                    ->label(__('product_channels.workbench.columns.sku'))
                    ->searchable(query: fn (Builder $query, string $search): Builder => self::searchSku($query, $search))
                    ->sortable()
                    ->placeholder('—'),
                TextColumn::make('name')
                    ->label(__('product_channels.workbench.columns.name'))
                    ->searchable()
                    ->sortable()
                    ->wrap(),
                TextColumn::make('category.name')
                    ->label(__('product_channels.workbench.columns.category'))
                    ->placeholder('—'),
                TextColumn::make('brand.name')
                    ->label(__('product_channels.workbench.columns.provider_brand'))
                    ->searchable()
                    ->placeholder('—'),
                TextColumn::make('created_at')
                    ->label(__('product_channels.workbench.add_products.created_at'))
                    ->date('d.m.Y')
                    ->sortable(),
            ])
            ->filters([
                SelectFilter::make('category_id')
                    ->label(__('product_channels.workbench.columns.category'))
                    ->multiple()
                    ->searchable()
                    ->options(fn (Table $table): array => self::names(Category::withoutWorkspaceScope(), $table->getArguments()))
                    ->query(fn (Builder $query, array $data, Table $table): Builder => ($data['values'] ?? []) === []
                        ? $query
                        : $query->whereIntegerInRaw('products.category_id', app(ProductChannelIntakeRuleService::class)
                            ->withSubcategories((string) $table->getArguments()['workspace'], array_map('intval', $data['values'])))),
                SelectFilter::make('brand_id')
                    ->label(__('product_channels.workbench.columns.provider_brand'))
                    ->multiple()
                    ->searchable()
                    ->options(fn (Table $table): array => self::names(Brand::withoutWorkspaceScope(), $table->getArguments())),
            ], layout: FiltersLayout::AboveContent)
            ->deferFilters(false)
            ->filtersFormColumns(2)
            ->searchPlaceholder(__('product_channels.workbench.search_placeholder'))
            ->defaultSort('created_at', 'desc')
            ->paginated([10, 25, 50])
            ->emptyStateHeading(__('product_channels.workbench.add_products.no_search_results'));
    }

    /** @param  array{workspace: string, configuration: ?string}  $arguments */
    private static function query(array $arguments): Builder
    {
        return Product::withoutWorkspaceScope()
            ->with(['brand', 'category'])
            ->where('products.workspace_id', $arguments['workspace'])
            ->where('products.lifecycle_status', '!=', ProductLifecycleStatus::Archived->value)
            ->when($arguments['configuration'] !== null, fn (Builder $query): Builder => $query->whereNotIn(
                'products.id',
                SyncConfigurationProductSelection::withoutWorkspaceScope()
                    ->where('workspace_id', $arguments['workspace'])
                    ->where('sync_configuration_id', $arguments['configuration'])
                    ->select('product_id'),
            ));
    }

    private static function searchSku(Builder $query, string $search): Builder
    {
        $like = '%'.addcslashes(trim($search), '%_\\').'%';

        return $query->where(fn (Builder $inner): Builder => $inner
            ->where('products.sku', 'like', $like)
            ->orWhereHas('variants', fn (Builder $variants): Builder => $variants->where('is_active', true)->where('sku', 'like', $like)));
    }

    /**
     * @param  array{workspace: string, configuration: ?string}  $arguments
     * @return array<int|string, string>
     */
    private static function names(Builder $query, array $arguments): array
    {
        return $query->where('workspace_id', $arguments['workspace'])->orderBy('name')->pluck('name', 'id')->all();
    }
}
