<div class="flex flex-wrap gap-2" role="group" aria-label="{{ __('buyer_voice.filter.title') }}">
    @foreach ($counts as $name => $count)
        @if ($name === 'all' || $count > 0 || $this->filter === $name)
            <x-filament::button size="sm" :color="$this->filter === $name ? 'primary' : 'gray'" wire:click="show('{{ $name }}')" :aria-pressed="$this->filter === $name ? 'true' : 'false'">
                {{ __('buyer_voice.filter.'.$name) }}: {{ $count }}
            </x-filament::button>
        @endif
    @endforeach
</div>
