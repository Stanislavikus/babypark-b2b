@if ($this->canRemoteCatalogImport() && $this->remoteCatalogCreatableCount() > 0)
  <div
    class="flex flex-wrap items-center gap-2 rounded-xl border border-primary-200 bg-primary-50 px-3 py-3 text-sm text-primary-950 dark:border-primary-500/30 dark:bg-primary-500/10 dark:text-primary-50"
    data-testid="remote-catalog-import-banner"
  >
    <span>
      {{ trans_choice('product_channels.remote_catalog.import.banner.line', $this->remoteCatalogCreatableCount(), ['count' => $this->remoteCatalogCreatableCount()]) }}
    </span>
    <span
      class="cursor-help text-primary-700 dark:text-primary-200"
      title="{{ __('product_channels.remote_catalog.import.banner.tooltip') }}"
      aria-label="{{ __('product_channels.remote_catalog.import.banner.tooltip') }}"
    >ⓘ</span>
    <x-filament::button
      size="sm"
      class="ms-auto"
      wire:click="importAllCreatableFromFilteredTable"
      data-testid="remote-catalog-import-all"
    >
      {{ trans_choice('product_channels.remote_catalog.import.banner.import_all', $this->remoteCatalogCreatableCount(), ['count' => $this->remoteCatalogCreatableCount()]) }}
    </x-filament::button>
  </div>
@endif
