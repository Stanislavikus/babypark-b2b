<x-filament-panels::page>
    @php
        $settings = $this->settings();
        $platform = $this->platform();
        $owner = $this->isPlatformOwner();
        $blockedBy = $this->blockedBy();
        ['id' => $workspaceId, 'name' => $workspaceName] = $this->currentWorkspace();
        $money = static fn (string $usd, int $decimals = 2): string => number_format((float) $usd, $decimals, '.', '');
        $cell = 'px-3 py-2 text-left align-top text-sm';
    @endphp

    <div class="flex flex-col gap-3 rounded-xl border border-gray-200 p-4 text-sm text-gray-700 dark:border-gray-700 dark:text-gray-200">
        <div class="flex flex-wrap items-center gap-3">
            <x-filament::badge :color="$blockedBy === null ? 'success' : 'gray'">
                {{ $blockedBy === null ? __('ai.status.enabled') : __('ai.status.disabled') }}
            </x-filament::badge>
            <span class="font-medium">{{ $workspaceName }}</span>
            <span>
                {{ $settings?->platform_limit_usd === null
                    ? __('ai.budget.closed')
                    : __('ai.budget.workspace', ['spent' => $money($this->spentOnPlatform($workspaceId), 4), 'limit' => $money($settings->platform_limit_usd)]) }}
            </span>
            @if ($settings?->budget_total_usd !== null)
                <span>{{ __('ai.budget.own', ['budget' => $money($settings->budget_total_usd)]) }}</span>
            @endif
        </div>
        @if ($owner)
            <div class="flex flex-wrap items-center gap-3">
                <x-filament::badge :color="$platform->is_enabled ? 'success' : 'gray'">
                    {{ $platform->is_enabled ? __('ai.status.enabled') : __('ai.status.disabled') }}
                </x-filament::badge>
                <span class="font-medium">{{ __('ai.budget.platform_name') }}</span>
                <span>
                    {{ $platform->budget_total_usd === null
                        ? __('ai.budget.not_set')
                        : __('ai.budget.platform', ['spent' => $money($this->spentOnPlatform(), 4), 'budget' => $money($platform->budget_total_usd)]) }}
                </span>
            </div>
        @endif
        @if ($blockedBy !== null)
            <p>{{ __('ai.budget.blocked', ['reason' => $blockedBy->message()]) }}</p>
        @endif
    </div>

    <x-filament::tabs>
        @foreach ($this->tabs() as $name)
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
                            @foreach (['time', 'task', 'model', 'tokens', 'cost', 'payer', 'result'] as $column)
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
                                <td class="{{ $cell }}">{{ $entry->isPaidByPlatform() ? __('ai.usage.platform') : __('ai.usage.workspace') }}</td>
                                <td class="{{ $cell }}">{{ $entry->failure?->message() ?? $entry->outcome->label() }}</td>
                            </tr>
                        @empty
                            <tr><td class="{{ $cell }}" colspan="7">{{ __('ai.usage.empty') }}</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </x-filament::section>
    @elseif ($tab === 'processes')
        <x-filament::section :description="__('ai.process.hint')" :heading="__('ai.tabs.processes')">
            <div class="overflow-x-auto">
                <table class="w-full">
                    <tbody>
                        @foreach ($this->processes() as $process => $page)
                            <tr class="border-t border-gray-200 dark:border-gray-700">
                                <td class="{{ $cell }}">
                                    <span class="block font-medium">{{ $loop->iteration }}. {{ __('ai.process.' . $process . '.name') }}</span>
                                    <span class="text-gray-600 dark:text-gray-400">{{ __('ai.process.' . $process . '.about') }}</span>
                                </td>
                                <td class="{{ $cell }}">
                                    <x-filament::badge :color="$page === null ? 'gray' : 'warning'">
                                        {{ $page === null ? __('ai.process.planned') : __(match ($process) { 'name' => 'ai.process.preview', 'keywords' => 'ai.process.demo', 'content' => 'ai.process.by_hand', 'category' => 'categories_page.state', default => 'ai.process.buyer_voice' }) }}
                                    </x-filament::badge>
                                </td>
                                <td class="{{ $cell }}">
                                    @if ($page !== null)
                                        <x-filament::link :href="$page::getUrl()">{{ __('ai.process.open') }}</x-filament::link>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </x-filament::section>
    @elseif ($tab === 'workspaces' && $owner)
        <x-filament::section>
            <p class="mb-3 text-sm text-gray-600 dark:text-gray-400">{{ __('ai.workspaces.hint') }}</p>
            <div class="overflow-x-auto">
                <table class="w-full">
                    <thead>
                        <tr>
                            @foreach (['name', 'state', 'limit', 'spent'] as $column)
                                <th class="{{ $cell }} font-medium">{{ __('ai.workspaces.' . $column) }}</th>
                            @endforeach
                            <th class="{{ $cell }}"></th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($this->workspaces() as $row)
                            <tr class="border-t border-gray-200 dark:border-gray-700" wire:key="workspace-{{ $row['id'] }}">
                                <td class="{{ $cell }}">{{ $row['name'] }}</td>
                                <td class="{{ $cell }}">{{ $row['enabled'] ? __('ai.status.enabled') : __('ai.status.disabled') }}</td>
                                <td class="{{ $cell }}">{{ $row['limit'] === null ? __('ai.workspaces.closed') : '$' . $money($row['limit']) }}</td>
                                <td class="{{ $cell }}">${{ $money($row['spent'], 4) }}</td>
                                <td class="{{ $cell }} whitespace-nowrap">{{ ($this->workspaceLimitAction)(['workspace' => $row['id']]) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </x-filament::section>
    @elseif (! $owner)
        <x-filament::section>
            <p class="mb-3 text-sm text-gray-600 dark:text-gray-400">{{ __('ai.connections.platform_hint') }}</p>
            <ul class="flex flex-col gap-2 text-sm">
                @forelse ($this->connections()->where('is_enabled', true) as $connection)
                    <li class="flex flex-wrap items-center gap-3">
                        <span class="font-medium">{{ config('ai_gateway.drivers.' . $connection->driver . '.label') }}</span>
                        <span>{{ $this->checkStatus($connection) }}</span>
                    </li>
                @empty
                    <li>{{ __('ai.connections.none_for_workspace') }}</li>
                @endforelse
            </ul>
        </x-filament::section>
    @else
        @forelse ($this->connections() as $connection)
            <x-filament::section :heading="$connection->label" :description="config('ai_gateway.drivers.' . $connection->driver . '.label')" wire:key="connection-{{ $connection->id }}">
                <div class="mb-4 flex flex-wrap items-center gap-3 text-sm">
                    <x-filament::badge :color="$connection->is_enabled ? 'success' : 'gray'">
                        {{ $connection->is_enabled ? __('ai.status.enabled') : __('ai.status.disabled') }}
                    </x-filament::badge>
                    <span>{{ __('ai.status.key_saved') }} · {{ $this->checkStatus($connection) }}</span>
                    @if ($connection->balance_usd !== null)
                        <span>{{ __('ai.status.balance', ['balance' => $money($connection->balance_usd)]) }}</span>
                    @endif
                    @if ($this->canCheck($connection))
                    <x-filament::link tag="button" wire:click="check('{{ $connection->id }}')">{{ $connection->providesModels() ? __('ai.actions.check') : __('ai.actions.check_data') }}</x-filament::link>
                    @endif
                    {{ ($this->replaceKeyAction)(['connection' => $connection->id]) }}
                    <x-filament::link tag="button" color="gray" wire:click="toggleConnection('{{ $connection->id }}', {{ $connection->is_enabled ? 'false' : 'true' }})">
                        {{ $connection->is_enabled ? __('ai.actions.disable') : __('ai.actions.enable') }}
                    </x-filament::link>
                </div>

                @if ($connection->providesModels())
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
                @else
                    <p class="text-sm text-gray-600 dark:text-gray-400">{{ $this->canCheck($connection) ? __('ai.connections.data_hint') : __('ai.connections.unchecked_hint') }}</p>
                @endif
            </x-filament::section>
        @empty
            <x-filament::section>
                <p class="text-sm text-gray-600 dark:text-gray-400">{{ __('ai.connections.empty') }}</p>
            </x-filament::section>
        @endforelse
    @endif
</x-filament-panels::page>
