@php $state = $report->state($field); @endphp
<div class="flex flex-wrap items-center gap-3 border-t border-gray-200 pt-4 dark:border-gray-700">
    @if ($state === 'new' || $state === 'other')
        <x-filament::button wire:click="accept">{{ __('buyer_voice.panel.'.($state === 'new' ? 'accept' : 'accept_other')) }}</x-filament::button>
    @elseif ($state === 'person' && $report->prepared($field, $language) !== '')
        <x-filament::button color="gray" wire:click="accept" wire:confirm="{{ __('buyer_voice.panel.replace_confirm') }}">{{ __('buyer_voice.panel.replace') }}</x-filament::button>
    @endif
    <span class="text-gray-600 dark:text-gray-400">{{ __('buyer_voice.panel.state.'.$state) }}</span>
</div>
