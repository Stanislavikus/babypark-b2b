@php
  $selectedCount = count($this->getSelectedTableRecords());
@endphp

@if ($this->canRemoteCatalogImport() && $selectedCount > 0)
  <div
    class="flex flex-wrap items-center gap-3 rounded-lg border border-gray-200 bg-white px-3 py-2 text-sm dark:border-white/10 dark:bg-gray-900"
    data-testid="remote-catalog-import-bulk-bar"
  >
    <span>{{ __('product_channels.remote_catalog.import.bulk.selected', ['count' => $selectedCount]) }}</span>
    <x-filament::button size="sm" wire:click="openRemoteCatalogImportFromTableSelection" data-testid="remote-catalog-import-bulk-run">
      {{ __('product_channels.remote_catalog.import.bulk.import_selected') }}
    </x-filament::button>
    <button type="button" class="text-primary-600 underline dark:text-primary-400" wire:click="deselectAllTableRecords">
      {{ __('product_channels.remote_catalog.import.bulk.clear_selection') }}
    </button>
  </div>
@endif
