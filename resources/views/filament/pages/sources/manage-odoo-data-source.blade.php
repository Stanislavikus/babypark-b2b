<x-filament-panels::page>
    @if (is_array($healthView))
        @include('filament.pages.sources.partials.odoo-health', ['health' => $healthView])
    @endif

    <p class="mb-4 text-sm text-gray-600 dark:text-gray-400">
        {{ __('odoo.connection.hints.read_only_user') }}
    </p>

    @if ($checkMessage)
        <div class="mb-4 rounded-lg border border-gray-200 bg-gray-50 p-4 text-sm dark:border-gray-700 dark:bg-gray-900">
            {{ $checkMessage }}
        </div>
    @endif

    <form wire:submit="saveAndVerify" class="space-y-6">
        {{ $this->form }}
    </form>
</x-filament-panels::page>