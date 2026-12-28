@php($sites = value($sites, $getRecord()))
<div x-data="{ facts: true }" class="bp-brand-suggestions">
    @foreach ($sites as $site)
        <div class="bp-brand-suggestion" wire:key="found-site-{{ $site->id }}">
            {{ svg('heroicon-o-sparkles', 'bp-brand-sparkle') }}
            <div class="bp-brand-suggestion-text">
                <a href="{{ $site->link() }}" target="_blank" rel="noopener noreferrer"><strong>{{ $site->address()?->text() }}</strong></a>
                <span>@if ($site->fits === false){{ __('brand_card.other_trade') }}: @endif{{ $site->note ?? __('brand_card.not_saved') }}</span>
            </div>
            <x-filament::button size="sm" color="info" x-on:click="$wire.acceptFoundSite('{{ $site->id }}', facts)" wire:loading.attr="disabled">{{ __('brand_card.accept') }}</x-filament::button>
            <x-filament::icon-button icon="heroicon-o-x-mark" color="gray" wire:click="refuseFoundSite('{{ $site->id }}')" :label="__('brand_card.refuse_value', ['value' => $site->address()?->text()])" />
        </div>
    @endforeach
    <label class="bp-brand-check"><x-filament::input.checkbox x-model="facts" /> {{ __('brand_card.takes_facts_from_site') }}</label>
</div>
