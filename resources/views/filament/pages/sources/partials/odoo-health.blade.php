@php
    $chipKey = 'odoo.health.chip.' . ($health['chip'] ?? 'never_started');
@endphp

<div class="mb-6 space-y-3 rounded-xl border border-gray-200 p-4 dark:border-gray-700">
    <div class="flex flex-wrap items-center gap-2">
        <span class="rounded-full bg-gray-100 px-3 py-1 text-sm font-medium dark:bg-gray-800">
            {{ __($chipKey) }}
        </span>
        @if (! empty($health['last_success']))
            <span class="text-sm text-gray-600 dark:text-gray-300">
                {{ __('odoo.health.last_success', ['at' => $health['last_success']]) }}
            </span>
        @endif
        @if (! empty($health['next_read']))
            <span class="text-sm text-gray-600 dark:text-gray-300">
                {{ __('odoo.health.next_read', ['at' => $health['next_read']]) }}
            </span>
        @endif
        @if (($health['can_manage'] ?? false) && ($health['can_read_now'] ?? false))
            <x-filament::button size="sm" color="gray" wire:click="dispatchReadNow">
                {{ __('odoo.health.read_now.action') }}
            </x-filament::button>
            <x-filament::button
                size="sm"
                color="gray"
                wire:click="dispatchReadFromStart"
                wire:confirm="{{ __('odoo.health.read_from_start.confirm') }}"
            >
                {{ __('odoo.health.read_from_start.action') }}
            </x-filament::button>
        @endif
    </div>

    <p class="text-sm text-gray-600 dark:text-gray-300">
        {{ __('odoo.health.counters', [
            'queued' => $health['queued'] ?? 0,
            'dismissed' => $health['dismissed'] ?? 0,
            'conflicts' => $health['conflicts'] ?? 0,
        ]) }}
    </p>

    @if (! empty($health['key_warning']))
        <div class="rounded-lg border border-amber-300 bg-amber-50 p-3 text-sm text-amber-900 dark:border-amber-700 dark:bg-amber-950 dark:text-amber-100">
            {{ __('odoo.health.key_warning.' . $health['key_warning']) }}
        </div>
    @endif

    @if (! empty($health['failing_hours']) && (int) $health['failing_hours'] >= 3)
        <div class="rounded-lg border border-red-300 bg-red-50 p-3 text-sm dark:border-red-800 dark:bg-red-950">
            {{ __('odoo.health.banners.failing_hours', ['hours' => (int) $health['failing_hours']]) }}
        </div>
    @endif

    @if (! empty($health['silent_hours']))
        <div class="rounded-lg border border-red-300 bg-red-50 p-3 text-sm dark:border-red-800 dark:bg-red-950">
            {{ __('odoo.health.banners.silent_hours', ['hours' => (int) $health['silent_hours']]) }}
        </div>
    @endif

    @if (! empty($health['waiting_names']))
        <div class="rounded-lg border border-amber-400 bg-amber-50 p-3 text-sm dark:border-amber-700 dark:bg-amber-950">
            <p>{{ __('odoo.health.banners.waiting_names', ['count' => count($health['waiting_names'])]) }}</p>
            <ul class="mt-2 list-disc ps-5">
                @foreach (array_slice($health['waiting_names'], 0, 5, true) as $productId => $name)
                    <li><x-filament::link :href="\App\Filament\Resources\ProductResource::getUrl('view', ['record' => $productId])">{{ $name }}</x-filament::link></li>
                @endforeach
            </ul>
        </div>
    @endif

    @foreach ($health['scopes'] ?? [] as $scope => $scopeHealth)
        @if (! empty($scopeHealth['import_behind']))
            <div class="rounded-lg border border-red-300 bg-red-50 p-3 text-sm dark:border-red-800 dark:bg-red-950">
                {{ __('odoo.health.banners.import_behind') }}
            </div>
        @endif
        @if (! empty($scopeHealth['read_scope_limit_reached']) && $scope === \App\Services\Sources\Odoo\OdooProductReader::SCOPE_TEMPLATE)
            <div class="rounded-lg border border-blue-300 bg-blue-50 p-3 text-sm text-blue-900 dark:border-blue-700 dark:bg-blue-950 dark:text-blue-100">
                {{ __('odoo.health.banners.read_scope_limit_reached') }}
            </div>
        @endif
        @if (($scopeHealth['state'] ?? '') === 'auth_failed')
            <div class="rounded-lg border border-red-300 bg-red-50 p-3 text-sm dark:border-red-800 dark:bg-red-950">
                {{ __('odoo.health.banners.auth_failed') }}
            </div>
        @endif
        @if (($scopeHealth['state'] ?? '') === 'reconcile_shrink_suspected')
            <div class="rounded-lg border border-amber-400 bg-amber-50 p-3 text-sm dark:border-amber-700 dark:bg-amber-950">
                <p>
                    @if (! empty($health['shrink_percent']))
                        {{ __('odoo.health.shrink.body_percent', ['percent' => $health['shrink_percent']]) }}
                    @else
                        {{ __('odoo.health.shrink.body') }}
                    @endif
                </p>
                @if ($health['can_manage'] ?? false)
                    <x-filament::button class="mt-2" size="sm" wire:click="acknowledgeShrink">
                        {{ __('odoo.health.shrink.confirm') }}
                    </x-filament::button>
                @endif
            </div>
        @endif
    @endforeach
</div>