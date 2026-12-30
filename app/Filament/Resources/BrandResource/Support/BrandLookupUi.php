<?php

namespace App\Filament\Resources\BrandResource\Support;

use App\Enums\BrandLookupState;
use App\Filament\Resources\BrandResource;
use App\Filament\Resources\BrandResource\Pages\EditBrand;
use App\Filament\Resources\BrandResource\Pages\ListBrands;
use App\Filament\Resources\ProductResource;
use App\Models\Brand;
use App\Models\BrandLookup;
use App\Services\Ai\AiCost;
use App\Services\Catalog\Brands\BrandAddress;
use App\Services\Catalog\Brands\BrandLookupService;
use App\Services\Catalog\Brands\BrandProposals;
use App\Services\Catalog\Brands\BrandSiteRules;
use App\Support\Catalog\Countries;
use App\Support\Workspace\WorkspaceContext;
use Filament\Actions\Action;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\View;
use Filament\Tables\Filters\SelectFilter;
use Illuminate\Contracts\View\View as BladeView;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\HtmlString;
use Livewire\Component;

/** Screen parts of the search for data of a brand: notices, marks of proposed values, found logos. */
final class BrandLookupUi
{
    /** @return list<Callout> */
    public static function notices(): array
    {
        return [
            Callout::make(__('brand_card.searching'))
                ->columnSpanFull()
                ->info()
                ->icon('heroicon-o-arrow-path')
                ->description(__('brand_card.searching_help'))
                ->extraAttributes(['wire:poll.4s' => 'showFound'])
                ->visible(static fn (?Brand $record): bool => self::lookup($record)?->state->isWorking() ?? false),
            Callout::make(static fn (?Brand $record): string => __('brand_card.'.(self::lookup($record)?->state === BrandLookupState::Failed ? 'failed' : 'not_found')))
                ->color('gray')
                ->icon('heroicon-o-information-circle')
                ->description(static fn (?Brand $record): string => self::lookup($record)?->failure?->message() ?? __('brand_card.not_found_help'))
                ->columnSpanFull()
                ->visible(static fn (?Brand $record): bool => in_array(self::lookup($record)?->state, [BrandLookupState::Failed, BrandLookupState::NotFound], true)),
        ];
    }

    /** The proposal stands beside an empty field and is written only by its own button. */
    public static function foundCountry(): View
    {
        $code = static fn (?Brand $record): ?string => $record === null ? null : BrandProposals::values($record, self::lookup($record))['country_code'] ?? null;

        return View::make('filament.brand-found-country')
            ->viewData(['code' => $code, 'agreed' => static fn (?Brand $record): bool => self::lookup($record)?->is_certain ?? false])
            ->visible(static fn (Component $livewire, ?Brand $record): bool => $livewire instanceof EditBrand && $code($record) !== null);
    }

    public static function foundSites(): View
    {
        $sites = static fn (?Brand $record): Collection => $record === null ? new Collection : BrandProposals::commonSites($record);

        return View::make('filament.brand-found-sites')
            ->viewData(['sites' => $sites])
            ->visible(static fn (Component $livewire, ?Brand $record): bool => $livewire instanceof EditBrand && $sites($record)->isNotEmpty());
    }

    public static function logos(): View
    {
        return View::make('filament.brand-found-logos')
            ->viewData(['logos' => static fn (?Brand $record): array => $record === null ? [] : BrandProposals::logos($record, self::lookup($record))])
            ->visible(static fn (Component $livewire, ?Brand $record): bool => $livewire instanceof EditBrand
                && $record !== null && BrandProposals::logos($record, self::lookup($record)) !== [])
            ->columnSpanFull();
    }

    /** @return list<Callout> */
    public static function listNotices(): array
    {
        $service = app(BrandLookupService::class);
        $certain = static fn (): int => $service->certain(app(WorkspaceContext::class)->current())->count();
        $working = static fn (): int => BrandLookup::query()->whereIn('state', [BrandLookupState::Waiting, BrandLookupState::Running])->count();

        return [
            Callout::make(static fn (): string => __('brand_card.list_working', ['count' => $working()]))
                ->info()
                ->icon('heroicon-o-arrow-path')
                ->extraAttributes(['wire:poll.5s' => 'lookupMoved'])
                ->visible(static fn (): bool => $working() > 0),
            Callout::make(static fn (): string => __('brand_card.list_agreed', ['count' => $certain()]))
                ->info()
                ->icon('heroicon-o-sparkles')
                ->extraAttributes(['class' => 'bp-brand-agreed'])
                ->visible(static fn (): bool => BrandResource::canManageCurrentWorkspaceProducts() && $certain() > 0)
                ->actions([
                    Action::make('accept_certain')->label(__('brand_card.accept_certain'))->button()->size('sm')
                        ->modalHeading(__('brand_card.accept_certain_heading'))
                        ->modalDescription(__('brand_card.accept_certain_help'))
                        ->modalContent(static fn (): BladeView => view('filament.brand-agreed', [
                            'brands' => $service->certain(app(WorkspaceContext::class)->current())->with('lookup')->orderBy('name')->get(),
                        ]))
                        ->modalSubmitActionLabel(static fn (): string => __('brand_card.save_many', ['count' => $certain()]))
                        ->action(static function (ListBrands $livewire) use ($service): void {
                            $keys = $service->acceptCertain(auth()->user(), app(WorkspaceContext::class)->current());
                            $livewire->decided($keys, __('brand_card.accepted_many', ['count' => count($keys)]));
                        }),
                ]),
        ];
    }

    public static function filter(): SelectFilter
    {
        return SelectFilter::make('data_state')
            ->label(__('brand_card.data_column'))
            ->multiple()
            ->options(collect(BrandLookupState::cases())->reject(static fn (BrandLookupState $state): bool => $state === BrandLookupState::Settled || $state === BrandLookupState::Running)
                ->mapWithKeys(static fn (BrandLookupState $state): array => [$state->value => $state->label()])->all())
            ->query(static fn (Builder $query, array $data): Builder => $query->when($data['values'] ?? [], static fn (Builder $query, array $states): Builder => $query
                ->whereHas('lookup', static fn (Builder $lookup): Builder => $lookup->whereIn('state', $states))));
    }

    public static function countryFilter(): SelectFilter
    {
        return SelectFilter::make('country_code')
            ->label(__('brand_card.country_column'))
            ->multiple()
            ->options(static fn (): array => array_intersect_key(self::countries(), Brand::query()->whereNotNull('country_code')->distinct()->pluck('country_code', 'country_code')->all()));
    }

    public static function isOpen(Brand $brand): bool
    {
        return in_array($brand->lookup?->state, BrandLookupState::open(), true);
    }

    /** The saved value, or the found one marked as not saved yet. */
    public static function shown(Brand $brand, string $field): HtmlString
    {
        $write = static fn (string $value): string => e($field === 'country_code' ? self::country($value) : self::site($value));
        if (filled($brand->{$field})) {
            return new HtmlString($field === 'country_code' ? $write($brand->{$field})
                : '<a href="'.e($brand->{$field}).'" target="_blank" rel="noopener noreferrer" class="bp-brand-site-link" x-on:click.stop>'.$write($brand->{$field}).'</a>');
        }
        $lookup = $brand->lookup;
        $found = $lookup?->state->isWorking() !== false || $lookup->hasRefused($field, (string) $lookup->{$field}) ? null : $lookup->{$field};

        return new HtmlString(blank($found) ? '<span class="bp-brand-empty">—</span>'
            : '<span class="bp-brand-proposed" title="'.e(__('brand_card.proposed_not_saved')).'">'.svg('heroicon-o-sparkles')->toHtml().$write($found).'</span>');
    }

    /** Which site a product gets and why, so that nobody fills it in product after product. */
    public static function siteForProduct(mixed $brandId, mixed $categoryId): ?HtmlString
    {
        $brand = blank($brandId) ? null : Brand::query()->find($brandId);
        $site = $brand === null ? null : BrandSiteRules::load((string) $brand->workspace_id, [(string) $brand->id])->forBuyers($brand, blank($categoryId) ? null : (int) $categoryId);
        if ($site === null) {
            return null;
        }
        $why = $site['category'] === null ? __('brand_card.product_site_common') : __('brand_card.product_site_category', ['category' => $site['category']->nameFor(app()->getLocale())]);

        return new HtmlString(e(__('brand_card.product_site')).': <a href="'.e($site['url']).'" target="_blank" rel="noopener noreferrer" class="bp-brand-site-link">'.e(self::site($site['url'])).'</a>, '.e($why));
    }

    public static function productsUrl(Brand $brand): string
    {
        return ProductResource::getUrl('index', ['filters' => ['brand_id' => ['value' => $brand->id]]]);
    }

    public static function stateLabel(Brand $brand): string
    {
        $state = $brand->lookup?->state;

        return $state === null || $state === BrandLookupState::Settled
            ? __('brand_card.'.(match (true) {
                ! self::isFilled($brand) => 'not_filled',
                $brand->logo_media_asset_id === null => 'add_logo',
                default => 'filled',
            }))
            : $state->label();
    }

    public static function stateColor(Brand $brand): string
    {
        $state = $brand->lookup?->state;

        return $state === null || $state === BrandLookupState::Settled ? (self::isFilled($brand) && $brand->logo_media_asset_id !== null ? 'success' : 'gray') : $state->color();
    }

    /** @return array<string, string> */
    public static function countries(): array
    {
        $options = Countries::options();

        return array_combine(array_keys($options), array_map(self::country(...), array_keys($options)));
    }

    public static function country(string $code): string
    {
        return Countries::flag($code).' '.Countries::name($code);
    }

    public static function site(string $url): string
    {
        return BrandAddress::parse($url)?->text() ?? $url;
    }

    public static function price(int $brands): string
    {
        $cost = app(BrandLookupService::class)->estimate(app(WorkspaceContext::class)->current(), $brands);

        return $cost === null
            ? __('brand_card.no_model')
            : __('brand_card.confirm', ['count' => $brands, 'cost' => max('0.01', AiCost::shown((string) $cost))]);
    }

    private static function isFilled(Brand $brand): bool
    {
        return $brand->country_code !== null && $brand->website_url !== null;
    }

    private static function lookup(?Brand $brand): ?BrandLookup
    {
        return $brand === null ? null : BrandProposals::of($brand);
    }
}
