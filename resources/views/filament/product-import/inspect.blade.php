<div class="space-y-2">
    <x-filament::button type="button" icon="heroicon-o-magnifying-glass" wire:click="inspectSource" wire:loading.attr="disabled" wire:target="inspectSource,data.source_file" :disabled="blank($this->data['source_file'] ?? null)">
        {{ __('product_import.inspect_source') }}
    </x-filament::button>
    @if ($this->sourceFileName !== '')
        <p class="text-sm text-gray-600 dark:text-gray-300">{{ __('product_import.checked_file', ['name' => $this->sourceFileName]) }}</p>
    @endif
    <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('product_import.file_safety_note') }}</p>
</div>
