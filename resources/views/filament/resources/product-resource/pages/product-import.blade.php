<x-filament-panels::page>
    <div class="mb-5 flex flex-wrap items-center justify-between gap-3">
        <p class="max-w-3xl text-sm text-gray-600 dark:text-gray-300">{{ __('product_import.closed_preview_notice') }}</p>
        <x-filament::button type="button" color="gray" icon="heroicon-o-arrow-down-tray" wire:click="downloadDemo">
            {{ __('product_import.download_demo') }}
        </x-filament::button>
    </div>

    @if ($completionMessage)
        <div class="mb-5 rounded-xl border border-success-300 bg-success-50 p-4 text-sm text-success-900 dark:border-success-700 dark:bg-success-950 dark:text-success-100" role="status">
            {{ $completionMessage }}
        </div>
    @endif

    <form wire:submit="finishPreview" class="space-y-6">
        {{ $this->form }}
    </form>
</x-filament-panels::page>
