@if ($pages > 1)
    <div class="flex items-center justify-end gap-3 pt-3 text-sm">
        <x-filament::button size="sm" color="gray" :disabled="$this->page <= 1" wire:click="$set('page', {{ $this->page - 1 }})">{{ __('buyer_voice.previous') }}</x-filament::button>
        <span>{{ $this->page }} / {{ $pages }}</span>
        <x-filament::button size="sm" color="gray" :disabled="$this->page >= $pages" wire:click="$set('page', {{ $this->page + 1 }})">{{ __('buyer_voice.next') }}</x-filament::button>
    </div>
@endif
