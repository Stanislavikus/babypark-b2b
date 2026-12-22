<x-filament-panels::page>
    @if ($this->rows() === [])
        <x-filament::section>
            <p class="text-sm text-gray-600 dark:text-gray-400">{{ __('odoo.brands.empty') }}</p>
        </x-filament::section>
    @else
        <form wire:submit="save" class="space-y-6">
            {{ $this->form }}

            @if ($this->userCanManage())
                <x-filament::button type="submit">{{ __('odoo.brands.actions.save') }}</x-filament::button>
            @endif
        </form>

        @if ($this->hasProductsWithNotBrands())
            {{ $this->table }}
        @endif
    @endif
</x-filament-panels::page>
