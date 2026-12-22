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

        <div class="flex flex-wrap gap-3">
            <x-filament::button type="submit" color="primary">
                {{ __('odoo.connection.actions.save_and_verify') }}
            </x-filament::button>

            @if ($dataSourceId)
                <x-filament::button type="button" color="gray" wire:click="$set('replacingKey', true)">
                    {{ __('odoo.connection.actions.replace_key') }}
                </x-filament::button>
            @endif
        </div>
    </form>

    @if ($dataSourceId)
        <div class="mt-6 flex flex-wrap gap-3">
            <x-filament::button type="button" color="gray" wire:click="saveAndVerifyWriteKey">
                {{ __('odoo.write.actions.verify_write') }}
            </x-filament::button>
        </div>
    @endif

    @if ($replacingKey)
        <div class="mt-6 space-y-3 rounded-lg border p-4 dark:border-gray-700">
            <x-filament::input.wrapper>
                <x-filament::input
                    type="password"
                    wire:model="replacementKey"
                    :placeholder="__('odoo.connection.fields.api_key')"
                />
            </x-filament::input.wrapper>
            <x-filament::button wire:click="submitReplaceKey">
                {{ __('odoo.connection.actions.replace_key_submit') }}
            </x-filament::button>
        </div>
    @endif
</x-filament-panels::page>