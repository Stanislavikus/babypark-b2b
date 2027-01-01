@php
    $plan = $this->applyPlanSnapshot ?? [];
    $progress = $this->applyStatus['progress'] ?? [];
    $status = $this->applyStatus['status'] ?? 'none';
    $notApplied = $plan['not_applied_field_codes'] ?? [];
@endphp

<div
    class="mt-6 space-y-4 rounded-xl border border-gray-200 bg-white p-4 dark:border-gray-700 dark:bg-gray-900"
    wire:init="refreshApplyPlan(); refreshApplyState()"
    @if ($this->applyIsRunning()) wire:poll.3s="refreshApplyState" @endif
>
    <h3 class="text-base font-semibold text-gray-950 dark:text-white">{{ __('product_import.apply.section_title') }}</h3>
    <p class="text-sm text-gray-600 dark:text-gray-300">{{ __('product_import.apply.section_help') }}</p>

    @if ($plan !== [])
        <ul class="space-y-1 text-sm text-gray-800 dark:text-gray-200">
            @foreach ([
                'fill' => $plan['will_fill'] ?? 0,
                'questions' => $plan['questions'] ?? 0,
                'held' => $plan['held_values'] ?? 0,
                'foreign' => $plan['foreign'] ?? 0,
                'uncertain' => $plan['skip_uncertain'] ?? 0,
                ($this->creates_new ? 'create' : 'create_off') => $plan['will_create'] ?? 0,
                'errors' => $plan['skip_errors'] ?? 0,
                'no_sku' => $plan['skip_no_sku'] ?? 0,
                'sku_exists' => $plan['skip_sku_exists'] ?? 0,
                'file_dup' => $plan['skip_file_duplicate'] ?? 0,
                'brand' => $this->creates_new ? ($plan['brand_unresolved'] ?? 0) : 0,
                'category' => $this->creates_new ? ($plan['category_unresolved'] ?? 0) : 0,
            ] as $kind => $count)
                @if ($count > 0)
                    <li>{{ __('product_import.apply.plan.'.$kind, ['count' => $count]) }}</li>
                @endif
            @endforeach
        </ul>
        @if ($notApplied !== [])
            <p class="text-xs text-gray-600 dark:text-gray-400">
                {{ __('product_import.apply.not_applied', ['fields' => implode(', ', $notApplied)]) }}
            </p>
        @endif
    @endif

    @if (($plan['will_create'] ?? 0) > 0)
        <label class="flex items-start gap-2 text-sm text-gray-800 dark:text-gray-200">
            <input type="checkbox" class="mt-1 rounded border-gray-300 text-primary-600 shadow-sm focus:ring-primary-500 dark:border-gray-600 dark:bg-gray-800" wire:model.live="creates_new" @disabled($this->applyIsRunning() || $this->applyIsDone())>
            <span>{{ __('product_import.apply.creates_new', ['count' => $plan['will_create']]) }}</span>
        </label>
    @endif

    <label class="flex items-start gap-2 text-sm text-gray-800 dark:text-gray-200">
        <input
            type="checkbox"
            class="mt-1 rounded border-gray-300 text-primary-600 shadow-sm focus:ring-primary-500 dark:border-gray-600 dark:bg-gray-800"
            wire:model.live="confirm_apply_catalog"
            @disabled($this->applyIsRunning() || $this->applyIsDone())
        >
        <span>{{ __('product_import.apply.confirm') }}</span>
    </label>

    <div class="flex flex-wrap items-center gap-3">
        <x-filament::button
            type="button"
            color="primary"
            wire:click="startApplyCatalog"
            :disabled="! $this->canStartApplyCatalog()"
        >
            {{ __('product_import.apply.action') }}
        </x-filament::button>

        @if ($this->applyIsDone())
            <x-filament::button type="button" color="gray" wire:click="downloadApplyReport">
                {{ __('product_import.apply.download_report') }}
            </x-filament::button>
            <x-filament::link :href="$this->applyCatalogProductListUrl()">
                {{ __('product_import.apply.open_products') }}
            </x-filament::link>
        @endif
    </div>

    @if ($status === 'running')
        <p class="text-sm text-primary-800 dark:text-primary-200" role="status">
            {{ __('product_import.apply.progress', [
                'processed' => $progress['processed'] ?? 0,
                'total' => $progress['total'] ?? 0,
                'created' => $progress['created'] ?? 0,
                'filled' => $progress['filled'] ?? 0,
                'asked' => $progress['asked'] ?? 0,
                'skipped' => $progress['skipped'] ?? 0,
                'warnings' => $progress['warnings'] ?? 0,
            ]) }}
        </p>
    @elseif ($status === 'done')
        <p class="text-sm text-success-800 dark:text-success-200" role="status">
            {{ __('product_import.apply.done', [
                'created' => $progress['created'] ?? 0,
                'filled' => $progress['filled'] ?? 0,
                'asked' => $progress['asked'] ?? 0,
                'skipped' => $progress['skipped'] ?? 0,
                'warnings' => $progress['warnings'] ?? 0,
            ]) }}
        </p>
    @elseif ($status === 'failed')
        <p class="text-sm text-danger-800 dark:text-danger-200" role="status">
            @if (! empty($this->applyStatus['interrupted']))
                {{ __('product_import.apply.status.interrupted') }}
            @else
                {{ __('product_import.apply.failed') }}
            @endif
        </p>
    @endif
</div>