<?php

namespace App\Filament\Resources\ProductResource\Pages;

use App\Filament\Resources\ProductResource;
use App\Models\Product;
use App\Services\Catalog\ProductListDataStateService;
use App\Services\Sync\ProductChannelSelectionService;
use App\Support\Catalog\ProductListDataStateSummary;
use App\Support\Workspace\WorkspaceContext;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Collection;
use Illuminate\Support\Js;
use Livewire\Attributes\Url;

class ListProducts extends ListRecords
{
    protected static string $resource = ProductResource::class;

    public function getTitle(): string|Htmlable
    {
        return __('products.navigation.all_products');
    }

    public function mount(): void
    {
        parent::mount();

        $key = Js::from(ProductResource::LIST_REFRESH_STORAGE_KEY);
        $this->js("(() => { const key = {$key}; const slot = '__babyparkProductsRefreshHandler'; if (window[slot]) { window.removeEventListener('storage', window[slot]); } window[slot] = (event) => { if (event.key === key) { window.location.reload(); } }; window.addEventListener('storage', window[slot]); })();");
    }

    #[Url(as: 'channel')]
    public ?string $channelContext = null;

    /** @var array<int, ProductListDataStateSummary>|null */
    protected ?array $listDataStates = null;

    protected ?string $listDataStatesToken = null;

    public function dataStateFor(Product $product): ProductListDataStateSummary
    {
        $pageRecords = $this->tablePageRecords();

        if ($this->listDataStatesToken !== $pageRecords['token']) {
            $this->listDataStates = app(ProductListDataStateService::class)
                ->summarizeForProducts($pageRecords['records']);
            $this->listDataStatesToken = $pageRecords['token'];
        }

        return $this->listDataStates[(int) $product->id];
    }

    /**
     * @return array{token: string, records: Collection<int, Product>}
     */
    private function tablePageRecords(): array
    {
        $records = $this->getTableRecords();
        $collection = $records instanceof Paginator
            ? collect($records->items())
            : Collection::make($records);

        return [
            'token' => $collection->pluck('id')->implode(','),
            'records' => $collection,
        ];
    }

    public function getSubheading(): string|Htmlable|null
    {
        if ($this->channelContext === null || $this->channelContext === '') {
            return null;
        }

        $label = app(ProductChannelSelectionService::class)->labelForConfiguration(
            app(WorkspaceContext::class)->current(),
            $this->channelContext,
        );

        return $label !== null
            ? __('product_channels.products_context', ['channel' => $label])
            : null;
    }

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->label('Створити товар')
                ->url(fn (): string => ProductResource::getUrl(
                    'create',
                    ProductResource::listContextParameters(),
                )),
            Action::make('review_texts')
                ->label(__('ai.texts.actions.review'))
                ->icon('heroicon-o-sparkles')
                ->color('gray')
                ->url(fn (): string => ProductResource::getUrl('texts'))
                ->badge(fn (): ?string => ReviewProductTexts::waiting())
                ->visible(fn (): bool => ReviewProductTexts::canAccess()),
            Action::make('import_products')
                ->label(__('product_import.action'))
                ->icon('heroicon-o-arrow-up-tray')
                ->url(fn (): string => ProductResource::getUrl('import'))
                ->visible(fn (): bool => ProductImport::canAccess()),
        ];
    }
}
