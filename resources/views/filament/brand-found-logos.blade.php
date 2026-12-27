@php($logos = value($logos, $getRecord()))
<div class="bp-brand-found">
    <div class="bp-brand-found-title">{{ __('brand_card.logos') }}</div>
    <p class="bp-brand-found-help">{{ __('brand_card.logos_help') }}</p>
    <div class="bp-brand-found-list">
        @foreach ($logos as $logo)
            <button type="button" class="bp-brand-found-logo" wire:key="found-logo-{{ $logo['id'] }}" wire:click="chooseFoundLogo('{{ $logo['id'] }}')" wire:loading.attr="disabled" wire:target="chooseFoundLogo">
                <span class="bp-brand-found-picture"><img src="{{ $logo['preview'] }}" alt="{{ __('brand_card.logo_from', ['site' => $logo['host']]) }}"></span>
                <span class="bp-brand-found-source">{{ $logo['host'] }}</span>
                <span>{{ $logo['format'] }}@if ($logo['format'] !== 'SVG'), {{ $logo['width'] }} × {{ $logo['height'] }}@endif</span>
                @if ($logo['format'] !== 'SVG' && max($logo['width'], $logo['height']) < 250)
                    <span class="bp-brand-found-small">{{ __('brand_card.logo_small') }}</span>
                @endif
                <span class="bp-brand-found-choose">{{ __('brand_card.logo_choose') }}</span>
            </button>
        @endforeach
    </div>
    <button type="button" class="bp-brand-found-none" wire:click="refuseFoundLogos">{{ __('brand_card.logo_none') }}</button>
</div>
