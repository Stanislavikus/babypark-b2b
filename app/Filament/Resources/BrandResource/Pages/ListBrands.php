<?php

namespace App\Filament\Resources\BrandResource\Pages;

use App\Enums\BrandLookupState;
use App\Filament\Resources\BrandResource;
use App\Filament\Resources\BrandResource\Livewire\BrandReview;
use App\Filament\Resources\BrandResource\Support\BrandLookupUi;
use App\Models\Brand;
use App\Services\Catalog\Brands\BrandLookupService;
use App\Support\Workspace\WorkspaceContext;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Livewire as LivewireComponent;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Js;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;

class ListBrands extends ListRecords
{
    protected static string $resource = BrandResource::class;

    /** @var list<string> the last decisions, while they can be taken back */
    #[Locked]
    public array $undo = [];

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
        return $schema->components([
            ...BrandLookupUi::listNotices(),
            Group::make([
                Group::make(parent::content($schema)->getComponents(withHidden: true)),
                LivewireComponent::make(BrandReview::class)->key('brand-review')
                    ->visible(static fn (): bool => BrandResource::canManageCurrentWorkspaceProducts()),
            ])->extraAttributes(['class' => 'bp-brand-workspace']),
        ]);
    }

    public function getTabs(): array
    {
        $open = static fn (Builder $query): Builder => $query->whereHas('lookup', static fn (Builder $lookup): Builder => $lookup->whereIn('state', BrandLookupState::open()));
        $noLogo = static fn (Builder $query): Builder => $query->where('is_active', true)->whereNull('logo_media_asset_id');

        return [
            'open' => Tab::make(__('brand_card.tab_open'))->badge(static fn (): int => $open(Brand::query())->count())->modifyQueryUsing($open),
            'logo' => Tab::make(__('brand_card.tab_logo'))->badge(static fn (): int => $noLogo(Brand::query())->count())->modifyQueryUsing($noLogo),
            'all' => Tab::make(__('brand_card.tab_all'))->badge(static fn (): int => Brand::query()->count()),
        ];
    }

    public function getDefaultActiveTab(): string|int|null
    {
        return Brand::query()->whereHas('lookup', static fn (Builder $lookup): Builder => $lookup->whereIn('state', BrandLookupState::open()))->exists() ? 'open' : 'all';
    }

    public function lookupMoved(): void
    {
        $this->dispatch('brand-review-refresh');
    }

    #[On('brand-reviewed')]
    public function reviewed(string $key, string $name): void
    {
        $this->decided([$key], __('brand_card.saved_one', ['name' => $name]));
    }

    /** @param list<string> $keys */
    public function decided(array $keys, string $title): void
    {
        $this->undo = $keys;
        $this->dispatch('brand-review-refresh');
        Notification::make('brand-decided')->title($title)->success()->seconds(12)
            ->actions($keys === [] ? [] : [Action::make('take_back')->label(__('brand_card.take_back'))->link()->dispatch('brand-take-back')->close()])
            ->send();
    }

    #[On('brand-take-back')]
    public function takeBack(): void
    {
        $restored = app(BrandLookupService::class)->takeBack(auth()->user(), app(WorkspaceContext::class)->current(), $this->undo);
        $this->undo = [];
        $this->dispatch('brand-review-refresh');
        $restored > 0
            ? Notification::make()->title(__('brand_card.taken_back', ['count' => $restored]))->success()->send()
            : Notification::make()->title(__('brand_card.not_taken_back'))->warning()->send();
    }

    private function waiting(): Builder
    {
        return app(BrandLookupService::class)->waitingForSearch(app(WorkspaceContext::class)->current());
    }
}
