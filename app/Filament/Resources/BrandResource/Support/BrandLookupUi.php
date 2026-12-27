<?php

namespace App\Filament\Resources\BrandResource\Support;

use App\Enums\BrandLookupState;
use App\Enums\BrandSourceState;
use App\Filament\Resources\BrandResource;
use App\Filament\Resources\BrandResource\Pages\EditBrand;
use App\Filament\Resources\BrandResource\Pages\ListBrands;
use App\Models\Brand;
use App\Models\BrandLookup;
use App\Services\Catalog\Brands\BrandAddress;
use App\Services\Catalog\Brands\BrandLookupService;
use App\Services\Catalog\Brands\BrandProposals;
use App\Support\Catalog\Countries;
use App\Support\Workspace\WorkspaceContext;
use Filament\Actions\Action;
use Filament\Forms\Components\Field;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\View;
use Filament\Tables\Filters\SelectFilter;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Component;

/** Screen parts of the search for data of a brand: notices, marks of proposed values, found logos. */
final class BrandLookupUi
{
    /** @return list<Callout> */
    public static function notices(): array
    {
        return [
            Callout::make(__('brand_card.searching'))
                ->info()
                ->icon('heroicon-o-arrow-path')
                ->description(__('brand_card.searching_help'))
                ->extraAttributes(['wire:poll.4s' => 'showFound'])
                ->visible(static fn (?Brand $record): bool => self::lookup($record)?->state->isWorking() ?? false),
            Callout::make(static fn (Component $livewire): string => __('brand_card.'.($livewire instanceof EditBrand && $livewire->proposed !== [] ? 'found' : 'found_rest')))
                ->warning()
                ->description(static fn (?Brand $record): string => self::summary($record))
                ->visible(static fn (Component $livewire, ?Brand $record): bool => $livewire instanceof EditBrand && self::summary($record) !== '')
                ->actions([
                    Action::make('accept_found')->label(__('brand_card.accept'))->button()->size('sm')
                        ->visible(static fn (Component $livewire): bool => $livewire instanceof EditBrand && $livewire->proposed !== [])
                        ->action(static fn (EditBrand $livewire) => $livewire->acceptFound()),
                    Action::make('refuse_found')->label(__('brand_card.refuse'))->button()->outlined()->color('gray')->size('sm')
                        ->visible(static fn (Component $livewire): bool => $livewire instanceof EditBrand && $livewire->proposed !== [])
                        ->action(static fn (EditBrand $livewire) => $livewire->refuseFound()),
                ]),
            Callout::make(static fn (?Brand $record): string => __('brand_card.'.(self::lookup($record)?->state === BrandLookupState::Failed ? 'failed' : 'not_found')))
                ->color('gray')
                ->icon('heroicon-o-information-circle')
                ->description(static fn (?Brand $record): string => self::lookup($record)?->failure?->message() ?? __('brand_card.not_found_help'))
                ->visible(static fn (?Brand $record): bool => in_array(self::lookup($record)?->state, [BrandLookupState::Failed, BrandLookupState::NotFound], true)),
        ];
    }

    /**
     * @template T of Field
     *
     * @param  T  $field
     * @return T
     */
    public static function proposed(Field $field): Field
    {
        $isProposed = static fn (Component $livewire, mixed $state): bool => $livewire instanceof EditBrand
            && isset($livewire->proposed[$field->getName()]) && $livewire->proposed[$field->getName()] === $state;

        return $field->live(onBlur: true)
            ->hint(static fn (Component $livewire, mixed $state): ?string => $isProposed($livewire, $state) ? __('brand_card.proposed') : null)
            ->hintColor('warning')
            ->hintIcon(static fn (Component $livewire, mixed $state): ?string => $isProposed($livewire, $state) ? 'heroicon-o-sparkles' : null);
    }

    public static function logos(): View
    {
        return View::make('filament.brand-found-logos')
            ->viewData(['logos' => static fn (?Brand $record): array => $record === null ? [] : BrandProposals::logos($record, self::lookup($record))])
            ->visible(static fn (Component $livewire, ?Brand $record): bool => $livewire instanceof EditBrand
                && $record !== null && BrandProposals::logos($record, self::lookup($record)) !== [])
            ->columnSpanFull();
    }

    public static function listNotice(): Callout
    {
        $count = static fn (BrandLookupState ...$states): int => BrandLookup::query()->whereIn('state', $states)->count();
        $certain = static fn (): int => $count(BrandLookupState::Certain);
        $open = static fn (): int => $count(BrandLookupState::Doubtful, BrandLookupState::ChooseLogo);
        $working = static fn (): int => $count(BrandLookupState::Waiting, BrandLookupState::Running);

        return Callout::make(static fn (): string => $working() > 0
            ? __('brand_card.list_working', ['count' => $working()])
            : __('brand_card.list_found', ['count' => $certain() + $open()]))
            ->color(static fn (): string => $working() > 0 ? 'info' : 'warning')
            ->icon(static fn (): string => $working() > 0 ? 'heroicon-o-arrow-path' : 'heroicon-o-sparkles')
            ->description(static fn (): string => __('brand_card.list_help'))
            ->extraAttributes(static fn (): array => $working() > 0 ? ['wire:poll.5s' => ''] : [])
            ->visible(static fn (): bool => BrandResource::canManageCurrentWorkspaceProducts() && $certain() + $open() + $working() > 0)
            ->actions([
                Action::make('accept_certain')->label(static fn (): string => __('brand_card.accept_certain', ['count' => $certain()]))->button()->size('sm')
                    ->visible(static fn (): bool => $certain() > 0)
                    ->action(static function (): void {
                        $accepted = app(BrandLookupService::class)->acceptCertain(auth()->user(), app(WorkspaceContext::class)->current());
                        Notification::make()->title(__('brand_card.accepted_many', ['count' => $accepted]))->success()->send();
                    }),
                Action::make('show_open')->label(static fn (): string => __('brand_card.show_open', ['count' => $open()]))->button()->outlined()->color('gray')->size('sm')
                    ->visible(static fn (): bool => $open() > 0)
                    ->action(static function (ListBrands $livewire): void {
                        $livewire->tableFilters['data_state']['values'] = [BrandLookupState::Doubtful->value, BrandLookupState::ChooseLogo->value];
                        $livewire->getTableFiltersForm()->fill($livewire->tableFilters);
                        $livewire->resetPage();
                    }),
            ]);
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

    public static function stateLabel(Brand $brand): string
    {
        $state = $brand->lookup?->state;

        return $state === null || $state === BrandLookupState::Settled
            ? __('brand_card.'.(self::isFilled($brand) ? 'filled' : 'not_filled'))
            : $state->label();
    }

    public static function stateColor(Brand $brand): string
    {
        $state = $brand->lookup?->state;

        return $state === null || $state === BrandLookupState::Settled ? (self::isFilled($brand) ? 'success' : 'gray') : $state->color();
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
            : __('brand_card.confirm', ['count' => $brands, 'cost' => number_format(max(0.01, (float) $cost), 2, '.', '')]);
    }

    private static function isFilled(Brand $brand): bool
    {
        return $brand->country_code !== null && $brand->website_url !== null;
    }

    private static function lookup(?Brand $brand): ?BrandLookup
    {
        return $brand === null ? null : BrandProposals::of($brand);
    }

    /** «Країна, сайт, варіанти логотипа: 3, джерела: 2» or an empty text. */
    private static function summary(?Brand $brand): string
    {
        $lookup = self::lookup($brand);
        if ($brand === null || $lookup === null || $lookup->state->isWorking()) {
            return '';
        }
        $values = BrandProposals::values($brand, $lookup);
        $logos = count(BrandProposals::logos($brand, $lookup));
        $sources = $brand->sources()->where('state', BrandSourceState::Proposed)->count();
        $parts = array_filter([
            isset($values['country_code']) ? __('brand_card.part.country') : null,
            isset($values['website_url']) ? __('brand_card.part.website') : null,
            $logos > 0 ? __('brand_card.part.logos', ['count' => $logos]) : null,
            $sources > 0 ? __('brand_card.part.sources', ['count' => $sources]) : null,
        ]);

        return $parts === [] ? '' : __('brand_card.found_help', ['parts' => implode(', ', $parts)]);
    }
}
