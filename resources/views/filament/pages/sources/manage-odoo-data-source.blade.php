<x-filament-panels::page>
    @if (is_array($healthView))
        @include('filament.pages.sources.partials.odoo-health', ['health' => $healthView])
    @endif

    @php($held = $this->heldStatuses())
    @if ($held !== [])
        <x-filament::section :heading="__('odoo.held.title')" :description="__('odoo.held.hint')" class="mb-4">
            <x-slot name="afterHeader">
                <x-filament::button size="sm" color="gray" wire:click="recheckHeld">{{ __('odoo.held.recheck') }}</x-filament::button>
            </x-slot>
            @foreach ($held as $reason => $group)
                <details class="text-sm" wire:key="held-{{ $reason }}">
                    <summary class="cursor-pointer">{{ __('odoo.product.skipped.' . $reason) }}: {{ $group['count'] }}</summary>
                    <ul class="my-2 list-disc ps-6">
                        @foreach ($group['products'] as $id => $name)
                            <li><x-filament::link :href="\App\Filament\Resources\ProductResource::getUrl('edit', ['record' => $id])">{{ $name }}</x-filament::link></li>
                        @endforeach
                    </ul>
                </details>
            @endforeach
        </x-filament::section>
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