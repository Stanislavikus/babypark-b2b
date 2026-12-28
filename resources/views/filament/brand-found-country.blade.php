@php($code = value($code, $getRecord()))
<div class="bp-brand-suggestion">
    {{ svg('heroicon-o-sparkles', 'bp-brand-sparkle') }}
    <div class="bp-brand-suggestion-text">
        <strong>{{ \App\Filament\Resources\BrandResource\Support\BrandLookupUi::country($code) }}</strong>
        <span>{{ __('brand_card.'.(value($agreed, $getRecord()) ? 'both_country' : 'not_saved')) }}</span>
    </div>
    <x-filament::button size="sm" color="info" wire:click="acceptFoundCountry" wire:loading.attr="disabled">{{ __('brand_card.accept') }}</x-filament::button>
    <x-filament::icon-button icon="heroicon-o-x-mark" color="gray" wire:click="refuseFoundCountry" :label="__('brand_card.refuse_value', ['value' => \App\Support\Catalog\Countries::name($code)])" />
</div>
