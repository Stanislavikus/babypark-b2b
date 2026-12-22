<x-filament-panels::page>
    @php
        $settings = $this->settings();
        $cell = 'px-3 py-2 text-left align-top text-sm';
    @endphp

    <div class="flex flex-wrap items-center gap-3 rounded-xl border border-gray-200 p-4 dark:border-gray-700">
        <x-filament::badge :color="$settings?->is_enabled ? 'success' : 'gray'">
            {{ $settings?->is_enabled ? __('ai.status.enabled') : __('ai.status.disabled') }}
        </x-filament::badge>
        <span class="text-sm text-gray-700 dark:text-gray-200">
            {{ $settings?->budget_total_usd === null
                ? __('ai.budget.not_set')
                : __('ai.budget.spent', ['spent' => number_format((float) $this->spent(), 4, '.', ''), 'budget' => number_format((float) $settings->budget_total_usd, 2, '.', '')]) }}
        </span>
    </div>

    <x-filament::tabs>
        @foreach (['connections', 'usage'] as $name)
            <x-filament::tabs.item :active="$tab === $name" wire:click="$set('tab', '{{ $name }}')">
                {{ __('ai.tabs.' . $name) }}
            </x-filament::tabs.item>
        @endforeach
    </x-filament::tabs>

    @if ($tab === 'usage')
        <x-filament::section>
            <p class="mb-3 text-sm text-gray-600 dark:text-gray-400">{{ __('ai.usage.hint') }}</p>
            <div class="overflow-x-auto">
                <table class="w-full">
                    <thead>
                        <tr>
                            @foreach (['time', 'task', 'model', 'tokens', 'cost', 'result'] as $column)
                                <th class="{{ $cell }} font-medium">{{ __('ai.usage.' . $column) }}</th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($this->usage() as $entry)
                            <tr class="border-t border-gray-200 dark:border-gray-700">
                                <td class="{{ $cell }}">{{ $entry->created_at->timezone('Europe/Kyiv')->format('d.m.Y H:i') }}</td>
                                <td class="{{ $cell }}">{{ __('ai.task.' . $entry->task) }}</td>
                                <td class="{{ $cell }}">{{ $entry->model_id }}</td>
                                <td class="{{ $cell }}">{{ $entry->input_tokens }} / {{ $entry->output_tokens }}</td>
                                <td class="{{ $cell }}">${{ $entry->cost_usd }}</td>
                                <td class="{{ $cell }}">{{ $entry->failure?->message() ?? $entry->outcome->label() }}</td>
                            </tr>
                        @empty
                            <tr><td class="{{ $cell }}" colspan="6">{{ __('ai.usage.empty') }}</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </x-filament::section>
    @else
        @forelse ($this->connections() as $connection)
            <x-filament::section :heading="$connection->label" :description="config('ai_gateway.drivers.' . $connection->driver . '.label')" wire:key="connection-{{ $connection->id }}">
                <div class="mb-4 flex flex-wrap items-center gap-3 text-sm">
                    <x-filament::badge :color="$connection->is_enabled ? 'success' : 'gray'">
                        {{ $connection->is_enabled ? __('ai.status.enabled') : __('ai.status.disabled') }}
                    </x-filament::badge>
                    <span>{{ __('ai.status.key_saved') }} · {{ $this->checkStatus($connection) }}</span>
                    <x-filament::link tag="button" wire:click="check('{{ $connection->id }}')">{{ __('ai.actions.check') }}</x-filament::link>
                    {{ ($this->replaceKeyAction)(['connection' => $connection->id]) }}
                    <x-filament::link tag="button" color="gray" wire:click="toggleConnection('{{ $connection->id }}', {{ $connection->is_enabled ? 'false' : 'true' }})">
                        {{ $connection->is_enabled ? __('ai.actions.disable') : __('ai.actions.enable') }}
                    </x-filament::link>
                </div>

                <div class="overflow-x-auto">
                    <table class="w-full">
                        <thead>
                            <tr>
                                <th class="{{ $cell }} font-medium">{{ __('ai.models.name') }}</th>
                                <th class="{{ $cell }} font-medium">{{ __('ai.models.price') }}</th>
                                <th class="{{ $cell }} font-medium">{{ __('ai.models.state') }}</th>
                                <th class="{{ $cell }}"></th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($this->modelsOf($connection) as $model)
                                <tr class="border-t border-gray-200 dark:border-gray-700" wire:key="model-{{ $model->id }}">
                                    <td class="{{ $cell }}">
                                        {{ $model->display_name }}
                                        <div class="text-xs text-gray-500">{{ $model->model_id }}</div>
                                    </td>
                                    <td class="{{ $cell }}">
                                        {{ $model->hasPrice() ? '$' . (float) $model->input_price_per_mtok . ' / $' . (float) $model->output_price_per_mtok : __('ai.models.no_price') }}
                                    </td>
                                    <td class="{{ $cell }}">{{ $model->is_enabled ? __('ai.status.enabled') : __('ai.status.disabled') }}</td>
                                    <td class="{{ $cell }}">
                                        <div class="flex flex-wrap gap-3">
                                            {{ ($this->configureModelAction)(['model' => $model->id]) }}
                                            @if ($model->is_enabled)
                                                {{ ($this->testModelAction)(['model' => $model->id]) }}
                                            @endif
                                        </div>
                                    </td>
                                </tr>
                            @empty
                                <tr><td class="{{ $cell }}" colspan="4">{{ __('ai.models.empty') }}</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>

                <div class="mt-3 flex flex-wrap gap-3 text-sm">
                    <x-filament::link tag="button" color="gray" wire:click="$toggle('showAllModels')">
                        {{ $showAllModels ? __('ai.models.show_main') : __('ai.models.show_all') }}
                    </x-filament::link>
                    {{ ($this->addModelAction)(['connection' => $connection->id]) }}
                </div>
            </x-filament::section>
        @empty
            <x-filament::section>
                <p class="text-sm text-gray-600 dark:text-gray-400">{{ __('ai.connections.empty') }}</p>
            </x-filament::section>
        @endforelse
    @endif
</x-filament-panels::page>
