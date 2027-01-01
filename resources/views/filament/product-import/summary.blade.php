<div class="space-y-4">
    <div class="grid grid-cols-1 gap-3 sm:grid-cols-3">
        <div class="rounded-xl border border-success-300 bg-success-50 p-4 dark:border-success-700 dark:bg-success-950">
            <p class="text-sm text-success-800 dark:text-success-200">{{ __('product_import.ready_rows') }}</p>
            <p class="mt-1 text-2xl font-semibold text-success-950 dark:text-white">{{ $summary['ready'] ?? 0 }}</p>
        </div>
        <div class="rounded-xl border border-danger-300 bg-danger-50 p-4 dark:border-danger-700 dark:bg-danger-950">
            <p class="text-sm text-danger-800 dark:text-danger-200">{{ __('product_import.error_rows') }}</p>
            <p class="mt-1 text-2xl font-semibold text-danger-950 dark:text-white">{{ $summary['errors'] ?? 0 }}</p>
        </div>
        <div class="rounded-xl border border-warning-300 bg-warning-50 p-4 dark:border-warning-700 dark:bg-warning-950">
            <p class="text-sm text-warning-800 dark:text-warning-200">{{ __('product_import.warning_rows') }}</p>
            <p class="mt-1 text-2xl font-semibold text-warning-950 dark:text-white">{{ $summary['warnings'] ?? 0 }}</p>
        </div>
    </div>
    <p class="rounded-xl border border-primary-200 bg-primary-50 p-4 text-sm text-primary-900 dark:border-primary-800 dark:bg-primary-950 dark:text-primary-100">{{ __('product_import.no_catalog_write') }}</p>
    @if (! empty($summary['metrics']))
        <dl class="grid grid-cols-1 gap-2 text-xs text-gray-600 dark:text-gray-300 sm:grid-cols-2">
            <div><dt class="inline font-medium">{{ __('product_import.metrics.parse_time') }}:</dt> <dd class="inline">{{ $summary['metrics']['elapsed_ms'] ?? 0 }} ms</dd></div>
            <div><dt class="inline font-medium">{{ __('product_import.metrics.peak_memory') }}:</dt> <dd class="inline">{{ number_format(($summary['metrics']['peak_memory_bytes'] ?? 0) / 1048576, 1) }} MiB</dd></div>
            <div><dt class="inline font-medium">{{ __('product_import.metrics.browser_payload') }}:</dt> <dd class="inline">{{ number_format(($summary['browser_payload_bytes'] ?? 0) / 1024, 1) }} KiB</dd></div>
            <div><dt class="inline font-medium">{{ __('product_import.metrics.rows') }}:</dt> <dd class="inline">{{ $summary['total'] ?? 0 }}</dd></div>
        </dl>
    @endif
</div>
