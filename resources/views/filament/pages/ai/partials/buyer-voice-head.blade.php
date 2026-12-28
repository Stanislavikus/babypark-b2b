{{-- State of the version and the tabs of both processes for buyers. --}}
@include('filament.pages.ai.partials.process-status', ['note' => __('buyer_voice.mode.now', ['mode' => __('buyer_voice.mode.'.$this->active()['mode'])])])

<x-filament::tabs>
    @foreach (['settings' => __('ai.keywords.tabs.settings'), 'test' => __('buyer_voice.tab_all'), 'versions' => __('ai.keywords.tabs.versions')] as $name => $label)
        <x-filament::tabs.item :active="$tab === $name" wire:click="$set('tab', '{{ $name }}')">{{ $label }}</x-filament::tabs.item>
    @endforeach
</x-filament::tabs>
