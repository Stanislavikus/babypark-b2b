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
    </div>

    <p class="text-sm text-gray-600 dark:text-gray-300">
        {{ __('odoo.health.counters', [
            'queued' => $health['queued'] ?? 0,
            'dismissed' => $health['dismissed'] ?? 0,
            'conflicts' => $health['conflicts'] ?? 0,
        ]) }}
    </p>

    @foreach ($health['key_warnings'] ?? [] as $warning)
        <div class="rounded-lg border border-amber-300 bg-amber-50 p-3 text-sm text-amber-900 dark:border-amber-700 dark:bg-amber-950 dark:text-amber-100">
            {{ __('odoo.health.key_warning.' . $warning) }}
        </div>
    @endforeach

    @foreach ($health['scopes'] ?? [] as $scope => $scopeHealth)
        @if (($scopeHealth['state'] ?? '') === 'auth_failed')
            <div class="rounded-lg border border-red-300 bg-red-50 p-3 text-sm dark:border-red-800 dark:bg-red-950">
                {{ __('odoo.health.banners.auth_failed') }}
            </div>
        @endif
        @if (! empty($scopeHealth['failing_since']))
            <div class="rounded-lg border border-red-300 bg-red-50 p-3 text-sm dark:border-red-800 dark:bg-red-950">
                {{ __('odoo.health.banners.failing_hours') }}
            </div>
        @endif
        @if (($scopeHealth['state'] ?? '') === 'reconcile_shrink_suspected')
            <div class="rounded-lg border border-amber-400 bg-amber-50 p-3 text-sm dark:border-amber-700 dark:bg-amber-950">
                <p>{{ __('odoo.health.shrink.body') }}</p>
                <x-filament::button class="mt-2" size="sm" wire:click="acknowledgeShrink">
                    {{ __('odoo.health.shrink.confirm') }}
                </x-filament::button>
            </div>
        @endif
    @endforeach
</div>