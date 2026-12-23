<div class="flex flex-wrap items-center gap-3 text-sm">
    <x-filament::badge color="warning">{{ $note }}</x-filament::badge>
    @if (count($levels) > 1)
        <label class="flex items-center gap-2">
            <span class="font-medium">{{ __('ai.keywords.level') }}</span>
            <x-filament::input.wrapper>
                <x-filament::input.select wire:model.live="level">
                    @foreach ($levels as $key => $name)
                        <option value="{{ $key }}">{{ $name }}</option>
                    @endforeach
                </x-filament::input.select>
            </x-filament::input.wrapper>
        </label>
    @else
        <span class="font-medium">{{ reset($levels) }}</span>
    @endif
    <span>{{ __('ai.keywords.in_force', ['version' => $activeName]) }}</span>
    @if ($draft !== null)
        <x-filament::badge color="gray">{{ __('ai.keywords.draft', ['number' => $draft->version]) }}</x-filament::badge>
    @endif
    <span class="text-gray-600 dark:text-gray-400">
        {{ $changes === [] ? __('ai.keywords.no_changes') : __('ai.keywords.changes', ['count' => count($changes)]) }}
    </span>
</div>
