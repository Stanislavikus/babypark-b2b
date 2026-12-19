@if ($this->parseMetrics !== [])
<div class="space-y-4">
    <div class="flex flex-wrap items-center gap-3">
        <x-filament::input.wrapper class="min-w-64 flex-1">
            <x-filament::input
                type="search"
                aria-label="{{ __('product_import.search') }}"
                placeholder="{{ __('product_import.search') }}"
                wire:model.live.debounce.400ms="gridSearch"
            />
        </x-filament::input.wrapper>
        <x-filament::button type="button" color="{{ $this->errorsOnly ? 'danger' : 'gray' }}" icon="heroicon-o-exclamation-triangle" wire:click="toggleErrorsOnly">
            {{ $this->errorsOnly ? __('product_import.show_all_rows') : __('product_import.show_error_rows') }}
        </x-filament::button>
        <x-filament::button type="button" color="gray" icon="heroicon-o-document-arrow-down" wire:click="downloadReport">
            {{ __('product_import.download_report') }}
        </x-filament::button>
    </div>

    <div class="grid grid-cols-1 gap-3 rounded-xl border border-gray-200 bg-gray-50 p-3 dark:border-gray-700 dark:bg-gray-900 sm:grid-cols-[minmax(12rem,1fr)_minmax(12rem,1fr)_auto]">
        <label class="text-sm">
            <span class="mb-1 block font-medium">{{ __('product_import.bulk_column') }}</span>
            <x-filament::input.wrapper>
                <x-filament::input.select wire:model="bulkColumn">
                    @foreach ($this->gridColumns() as $column)
                        @if (str_starts_with($column['field'] ?? '', 'col_'))
                            <option value="{{ $column['field'] }}">{{ $column['title'] }}</option>
                        @endif
                    @endforeach
                </x-filament::input.select>
            </x-filament::input.wrapper>
        </label>
        <label class="text-sm">
            <span class="mb-1 block font-medium">{{ __('product_import.bulk_find') }}</span>
            <x-filament::input.wrapper>
                <x-filament::input type="text" wire:model="bulkFind" />
            </x-filament::input.wrapper>
        </label>
        <label class="text-sm">
            <span class="mb-1 block font-medium">{{ __('product_import.bulk_replace') }}</span>
            <x-filament::input.wrapper>
                <x-filament::input type="text" wire:model="bulkReplacement" />
            </x-filament::input.wrapper>
        </label>
        <div class="sm:col-span-3 sm:flex sm:justify-end">
            <x-filament::button type="button" color="gray" wire:click="bulkReplace">{{ __('product_import.bulk_apply') }}</x-filament::button>
        </div>
    </div>

    <div
        x-data="productImportGrid($wire, @js($this->gridColumns()), @js(app()->getLocale()), @js(__('product_import.grid')))"
        x-init="init()"
        class="product-import-grid overflow-hidden rounded-xl border border-gray-200 bg-white dark:border-gray-700 dark:bg-gray-950"
        wire:ignore
    >
        <div
            x-cloak
            x-show="hasEditError"
            role="alert"
            class="m-3 rounded-lg border border-danger-300 bg-danger-50 px-3 py-2 text-sm text-danger-700 dark:border-danger-700 dark:bg-danger-950 dark:text-danger-200"
        >
            <span x-text="labels.edit_failed"></span>
        </div>
        <div x-ref="table"></div>
    </div>

    <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('product_import.originals_immutable') }}</p>
</div>
@endif
