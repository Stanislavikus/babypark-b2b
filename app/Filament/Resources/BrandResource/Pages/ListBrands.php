<?php

namespace App\Filament\Resources\BrandResource\Pages;

use App\Filament\Resources\BrandResource;
use App\Filament\Resources\BrandResource\Support\BrandLookupUi;
use App\Services\Catalog\Brands\BrandLookupService;
use App\Support\Workspace\WorkspaceContext;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Js;

class ListBrands extends ListRecords
{
    protected static string $resource = BrandResource::class;

    public function mount(): void
    {
        parent::mount();

        $this->installCrossTabRefreshListener();
    }

    private function installCrossTabRefreshListener(): void
    {
        $key = Js::from(BrandResource::LIST_REFRESH_STORAGE_KEY);

        $this->js("(() => { const key = {$key}; const slot = '__babyparkBrandsRefreshHandler'; if (window[slot]) { window.removeEventListener('storage', window[slot]); } window[slot] = (event) => { if (event.key === key) { window.location.reload(); } }; window.addEventListener('storage', window[slot]); })();");
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('find_brands_data')
                ->label(fn (): string => __('brand_card.find_many', ['count' => $this->waiting()->count()]))
                ->icon('heroicon-o-sparkles')
                ->color('gray')
                ->visible(fn (): bool => BrandResource::canManageCurrentWorkspaceProducts() && $this->waiting()->exists())
                ->requiresConfirmation()
                ->modalHeading(__('brand_card.find_many_heading'))
                ->modalDescription(fn (): string => BrandLookupUi::price($this->waiting()->count()))
                ->action(function (): void {
                    $taken = app(BrandLookupService::class)->start(auth()->user(), app(WorkspaceContext::class)->current(), $this->waiting()->get());
                    Notification::make()->title(__('brand_card.started', ['count' => $taken]))->success()->send();
                }),
            CreateAction::make(),
        ];
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([BrandLookupUi::listNotice(), ...parent::content($schema)->getComponents(withHidden: true)]);
    }

    private function waiting(): Builder
    {
        return app(BrandLookupService::class)->waitingForSearch(app(WorkspaceContext::class)->current());
    }
}
