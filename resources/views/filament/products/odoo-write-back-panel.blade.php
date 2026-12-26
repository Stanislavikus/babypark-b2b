@php
    /** @var array<string, mixed> $model */
@endphp
<div class="space-y-4 text-sm">
    <div>
        <div class="font-medium text-gray-700 dark:text-gray-200">{{ __('odoo.product.fields.known_odoo_name') }}</div>
        <div class="mt-1 text-gray-900 dark:text-gray-100">{{ $model['odoo_name'] ?? __('odoo.product.empty_value') }}</div>
    </div>

    <div>
        <div class="font-medium text-gray-700 dark:text-gray-200">{{ __('odoo.product.fields.last_categories_sent') }}</div>
        <pre class="mt-1 whitespace-pre-wrap rounded-md border border-gray-200 bg-gray-50 p-3 text-xs dark:border-gray-700 dark:bg-gray-900">{{ $model['last_categories_text'] ?? __('odoo.product.empty_value') }}</pre>
    </div>

    @if ($model['operations'] !== [])
        <div>
            <div class="mb-2 font-medium text-gray-700 dark:text-gray-200">{{ __('odoo.product.fields.recent_operations') }}</div>
            <div class="overflow-x-auto rounded-md border border-gray-200 dark:border-gray-700">
                <table class="min-w-full divide-y divide-gray-200 text-left text-xs dark:divide-gray-700">
                    <thead class="bg-gray-50 dark:bg-gray-900">
                    <tr>
                        <th class="px-3 py-2">{{ __('odoo.product.table.time') }}</th>
                        <th class="px-3 py-2">{{ __('odoo.product.table.operation') }}</th>
                        <th class="px-3 py-2">{{ __('odoo.product.table.result') }}</th>
                        <th class="px-3 py-2">{{ __('odoo.product.table.reason') }}</th>
                    </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100 dark:divide-gray-800">
                    @foreach ($model['operations'] as $row)
                        <tr>
                            <td class="px-3 py-2 whitespace-nowrap">{{ $row['requested_at'] }}</td>
                            <td class="px-3 py-2">{{ $row['operation'] }}</td>
                            <td class="px-3 py-2">{{ $row['status'] }}</td>
                            <td class="px-3 py-2">{{ $row['reason'] ?? '—' }}</td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    @endif

    <div class="flex flex-wrap gap-2">
        @if ($model['can_retry_name'] ?? false)
            <x-filament::button size="sm" color="gray" wire:click="retryOdooNameWriteBack">
                {{ __('odoo.product.actions.retry_name') }}
            </x-filament::button>
        @endif
        @if ($model['can_retry_status'] ?? false)
            <x-filament::button size="sm" color="gray" wire:click="retryOdooStatusWriteBack">
                {{ __('odoo.product.actions.retry_status') }}
            </x-filament::button>
        @endif
    </div>
</div>