@use('App\Filament\Resources\BrandResource')
@use('App\Filament\Resources\BrandResource\Support\BrandLookupUi')
<div @class(['bp-brand-review', 'is-empty' => $brand === null, 'is-opened' => $isOpened]) x-on:keydown.escape.window="if ($el.classList.contains('is-opened') && ! document.querySelector('.fi-modal-open')) $wire.close()">
    @if ($brand !== null)
        {{-- Marks the row whose brand is open here. --}}
        <style>.bp-brand-row[wire\:key$="{{ $brand->id }}"] > td { background: color-mix(in oklab, var(--primary-500) 10%, transparent); }</style>
        <section aria-label="{{ __('brand_card.review') }}" wire:key="review-{{ $brand->id }}">
            <header class="bp-brand-review-top">
                <span>{{ __('brand_card.position', ['at' => $position, 'total' => $total]) }}</span>
                <x-filament::icon-button icon="heroicon-o-chevron-left" color="gray" wire:click="step(-1)" :label="__('brand_card.previous')" />
                <x-filament::icon-button icon="heroicon-o-chevron-right" color="gray" wire:click="step(1)" :label="__('brand_card.next')" />
                <x-filament::icon-button icon="heroicon-o-x-mark" color="gray" wire:click="close" :label="__('brand_card.close_review')" />
            </header>

            <div class="bp-brand-review-body">
                <div class="bp-brand-review-name">
                    <h2>{{ $brand->name }}</h2>
                    <span>
                        @if ($brand->products_count > 0)<a href="{{ BrandLookupUi::productsUrl($brand) }}">{{ __('brand_card.products', ['count' => $brand->products_count]) }}</a>@endif
                    </span>
                    <x-filament::button tag="a" color="gray" size="sm" icon="heroicon-m-arrow-top-right-on-square" :href="BrandResource::getUrl('edit', ['record' => $brand])" target="_blank">{{ __('brand_card.whole_card') }}</x-filament::button>
                </div>

                @if ($countryCode !== null)
                    <fieldset>
                        <legend><span>{{ __('brand_card.country') }}</span>@if ($isAgreed)<em>{{ __('brand_card.agreed') }}</em>@endif</legend>
                        <label class="bp-brand-option">
                            <x-filament::input.checkbox wire:model.live="country" />
                            <span class="bp-brand-option-text"><strong>{{ BrandLookupUi::country($countryCode) }}</strong></span>
                        </label>
                    </fieldset>
                @endif

                @if ($common->isNotEmpty() || $own->isNotEmpty())
                    <fieldset>
                        <legend>
                            <span>{{ __('brand_card.'.($common->count() + $own->count() > 1 && $own->isNotEmpty() ? 'sites' : 'website')) }}</span>
                            @if ($own->isNotEmpty())<em>{{ __('brand_card.sites_differ') }}</em>
                            @elseif ($common->count() > 1)<em class="is-doubtful">{{ __('brand_card.disagreed') }}</em>
                            @elseif ($isAgreed)<em>{{ __('brand_card.agreed') }}</em>@endif
                        </legend>
                        @foreach ($common as $source)
                            <div class="bp-brand-option" wire:key="site-{{ $source->id }}">
                                <label>
                                    @if ($common->count() > 1)
                                        <x-filament::input.radio wire:model.live="site" name="bp-brand-site" value="{{ $source->id }}" />
                                    @else
                                        <input type="checkbox" class="fi-checkbox-input" @checked($site === $source->id) wire:click="$set('site', @js($site === $source->id ? null : $source->id))">
                                    @endif
                                    <span class="bp-brand-option-text">
                                        <strong>{{ $source->address()?->text() }}</strong>
                                        <span>@if ($source->fits === false){{ __('brand_card.other_trade') }}: @endif{{ $source->note ?? __('brand_card.not_compared') }}@if ($own->isNotEmpty()) · {{ __('brand_card.all_categories') }}@endif</span>
                                    </span>
                                </label>
                                <x-filament::icon-button tag="a" icon="heroicon-o-arrow-top-right-on-square" color="gray" :href="$source->link()" target="_blank" rel="noopener noreferrer" :label="__('brand_card.open_site', ['site' => $source->address()?->text()])" />
                            </div>
                        @endforeach
                        @foreach ($own as $source)
                            <div class="bp-brand-option has-categories" wire:key="site-{{ $source->id }}">
                                <label>
                                    <x-filament::input.checkbox wire:model.live="categorySites.{{ $source->id }}" />
                                    <span class="bp-brand-option-text"><strong>{{ $source->address()?->text() }}</strong><span>{{ $source->note ?? __('brand_card.not_compared') }}</span></span>
                                </label>
                                <x-filament::icon-button tag="a" icon="heroicon-o-arrow-top-right-on-square" color="gray" :href="$source->link()" target="_blank" rel="noopener noreferrer" :label="__('brand_card.open_site', ['site' => $source->address()?->text()])" />
                                <details>
                                    @php($chosen = array_intersect_key($options, array_flip($categories[$source->id] ?? [])))
                                    <summary>{{ __('brand_card.source_categories') }}: {{ $chosen === [] ? __('brand_card.no_categories') : implode(', ', $chosen) }}</summary>
                                    @foreach ($options as $id => $path)
                                        <label class="bp-brand-check"><x-filament::input.checkbox wire:model.live="categories.{{ $source->id }}" value="{{ $id }}" /> {{ $path }}</label>
                                    @endforeach
                                </details>
                            </div>
                        @endforeach
                        <label class="bp-brand-check"><x-filament::input.checkbox wire:model.live="takesFacts" /> {{ __('brand_card.takes_facts_from_chosen') }}</label>
                        @if ($regionalSites->isNotEmpty() && $site !== null)
                            <label class="bp-brand-check"><x-filament::input.checkbox wire:model.live="regional" />
                                {{ __('brand_card.and_regional', ['sites' => $regionalSites->take(3)->map(static fn ($source) => $source->host)->implode(', ').($regionalSites->count() > 3 ? ' +'.($regionalSites->count() - 3) : '')]) }}</label>
                        @endif
                    </fieldset>
                @endif

                <fieldset>
                    <legend><span>{{ __('brand_card.logo') }}</span><a href="{{ BrandResource::getUrl('edit', ['record' => $brand]) }}">{{ __('brand_card.own_logo') }}</a></legend>
                    @if ($brand->logo_media_asset_id !== null)
                        <p class="bp-brand-review-note">{{ __('brand_card.already_filled') }}</p>
                    @endif
                    @foreach ($logos as $item)
                        <button type="button" class="bp-brand-logo" aria-pressed="{{ $logo === $item['id'] ? 'true' : 'false' }}" wire:key="logo-{{ $item['id'] }}"
                            aria-label="{{ __('brand_card.choose_logo', ['site' => $item['host'], 'format' => $item['format']]) }}" wire:click="$set('logo', @js($logo === $item['id'] ? null : $item['id']))">
                            <span class="bp-brand-logo-pair"><span><img src="{{ $item['preview'] }}" alt=""></span><span class="is-dark"><img src="{{ $item['preview'] }}" alt=""></span></span>
                            <span class="bp-brand-logo-foot">
                                <span>{{ $item['format'] }}@if ($item['format'] !== 'SVG'), {{ $item['width'] }} × {{ $item['height'] }}@if (max($item['width'], $item['height']) < 250). {{ __('brand_card.logo_small') }}@endif @endif</span>
                                <strong>{{ __('brand_card.'.($logo === $item['id'] ? 'logo_chosen' : 'logo_choose')) }}</strong>
                            </span>
                        </button>
                    @endforeach
                    @if ($logos === [] && $brand->logo_media_asset_id === null)
                        <p class="bp-brand-review-note">{{ __('brand_card.no_logo') }}</p>
                    @endif
                </fieldset>
            </div>

            <footer class="bp-brand-review-foot">
                <p>
                    {{ $saved === [] ? __('brand_card.nothing_chosen') : __('brand_card.will_save', ['parts' => implode(', ', $saved)]) }}
                    @if ($refused !== [])<br>{{ __('brand_card.will_refuse', ['parts' => implode(', ', array_map(static fn ($part) => is_string($part) ? $part : $part->address()?->text(), $refused))]) }}@endif
                    @if ($facts !== [])<br>{{ __('brand_card.facts_from', ['sites' => implode(', ', array_map(static fn ($source) => $source->address()?->text(), $facts))]) }}@endif
                </p>
                @error('save')<p class="bp-brand-review-error" role="alert">{{ $message }}</p>@enderror
                <div>
                    <x-filament::button wire:click="save" wire:target="save" :disabled="$saved === []">{{ __('brand_card.save_next') }}</x-filament::button>
                    <x-filament::button color="gray" wire:click="step(1)">{{ __('brand_card.skip') }}</x-filament::button>
                </div>
            </footer>
        </section>
    @endif
</div>
