@php
  $wizard = $remoteCatalogImportWizard;
  $selectionCount = count($remoteCatalogImportSelection);
  $preview = $remoteCatalogImportPreview;
  $creatableCount = (int) ($preview['creatable_count'] ?? $selectionCount);
  $skippedExists = (int) ($preview['skipped_exists_count'] ?? 0);
  $run = $remoteCatalogImportRunStatus;
  $progress = is_array($run['progress'] ?? null) ? $run['progress'] : [];
@endphp

@if ($wizard !== 'closed')
  <div
    class="fixed inset-0 z-50 flex items-center justify-center bg-gray-950/50 p-4"
    data-testid="remote-catalog-import-wizard"
    @if ($this->remoteCatalogImportPollActive()) wire:poll.2s="refreshRemoteCatalogImportRunStatus" @endif
  >
    <div class="max-h-[90vh] w-full max-w-3xl overflow-y-auto rounded-xl border border-gray-200 bg-white p-4 shadow-xl dark:border-white/10 dark:bg-gray-900">
      @if ($wizard === 'dialog')
        <h2 class="text-lg font-semibold text-gray-950 dark:text-white">{{ __('product_channels.remote_catalog.import.dialog.heading') }}</h2>
        <p class="mt-2 text-sm text-gray-700 dark:text-gray-200">
          {{ trans_choice('product_channels.remote_catalog.import.dialog.selected', $selectionCount, ['count' => $selectionCount]) }}
        </p>
        <p class="mt-1 text-sm text-gray-700 dark:text-gray-200">
          {{ trans_choice('product_channels.remote_catalog.import.dialog.creatable', $creatableCount, ['count' => $creatableCount]) }}
        </p>
        @if ($skippedExists > 0)
          <p class="mt-1 text-sm text-gray-600 dark:text-gray-300">
            {{ trans_choice('product_channels.remote_catalog.import.dialog.skipped_exists', $skippedExists, ['count' => $skippedExists]) }}
          </p>
        @endif
        <div class="mt-4 space-y-2 text-sm" data-testid="remote-catalog-import-dialog-fields">
          <p class="font-medium">{{ __('product_channels.remote_catalog.import.dialog.fields_heading') }}</p>
          <label class="flex items-center gap-2"><input type="checkbox" checked disabled /> {{ __('product_channels.remote_catalog.import.dialog.field_core') }}</label>
          <label class="flex items-center gap-2 opacity-60"><input type="checkbox" disabled /> {{ __('product_channels.remote_catalog.import.dialog.field_description') }} <span class="text-xs">{{ __('product_channels.remote_catalog.import.dialog.soon') }}</span></label>
          <label class="flex items-center gap-2 opacity-60"><input type="checkbox" disabled /> {{ __('product_channels.remote_catalog.import.dialog.field_attributes') }} <span class="text-xs">{{ __('product_channels.remote_catalog.import.dialog.soon') }}</span></label>
          <label class="flex items-center gap-2 opacity-60">
            <input type="checkbox" disabled />
            {{ __('product_channels.remote_catalog.import.dialog.field_photos') }}
            <span class="text-xs">{{ __('product_channels.remote_catalog.import.dialog.soon') }}</span>
            <span class="cursor-help" title="{{ __('product_channels.remote_catalog.import.dialog.photos_tooltip') }}">ⓘ</span>
          </label>
        </div>
        <p class="mt-3 text-xs text-gray-600 dark:text-gray-300">
          {{ __('product_channels.remote_catalog.import.dialog.note') }}
          <span class="cursor-help" title="{{ __('product_channels.remote_catalog.import.dialog.note_tooltip') }}">ⓘ</span>
        </p>
        <div class="mt-4 flex flex-wrap justify-end gap-2">
          <x-filament::button color="gray" wire:click="openRemoteCatalogImportPreview">{{ __('product_channels.remote_catalog.import.dialog.preview') }}</x-filament::button>
          <x-filament::button color="gray" wire:click="finishRemoteCatalogImportWizard">{{ __('product_channels.remote_catalog.import.dialog.cancel') }}</x-filament::button>
          <x-filament::button wire:click="startRemoteCatalogImport">{{ trans_choice('product_channels.remote_catalog.import.dialog.submit', $creatableCount, ['count' => $creatableCount]) }}</x-filament::button>
        </div>
      @elseif ($wizard === 'preview')
        <h2 class="text-lg font-semibold">{{ __('product_channels.remote_catalog.import.preview.heading') }}</h2>
        <p class="mt-1 text-sm">{{ __('product_channels.remote_catalog.import.preview.no_write') }} <span title="{{ __('product_channels.remote_catalog.import.preview.sku_hint') }}">ⓘ</span></p>
        <div class="mt-3 overflow-x-auto">
          <table class="min-w-full text-sm">
            <thead><tr class="text-left"><th class="p-2">{{ __('product_channels.remote_catalog.import.preview.col_remote') }}</th><th class="p-2">{{ __('product_channels.remote_catalog.import.preview.col_action') }}</th><th class="p-2">{{ __('product_channels.remote_catalog.import.preview.col_check') }}</th></tr></thead>
            <tbody>
              @foreach (($preview['creatable'] ?? []) as $row)
                <tr class="border-t border-gray-100 dark:border-white/10">
                  <td class="p-2">{{ $row['name'] }}<div class="text-xs text-gray-500">{{ $row['sku'] }}</div></td>
                  <td class="p-2">{{ __('product_channels.remote_catalog.import.preview.action_create') }}</td>
                  <td class="p-2">
                    {{ __('product_channels.remote_catalog.import.preview.check_sku_new') }}
                    @if ($row['brand_unresolved'] ?? false)
                      <div class="text-xs text-gray-500">{{ __('product_channels.remote_catalog.import.preview.check_brand_missing') }}</div>
                    @endif
                  </td>
                </tr>
              @endforeach
            </tbody>
          </table>
        </div>
        @if (($preview['skipped_exists'] ?? []) !== [])
          <p class="mt-3 text-sm text-gray-600">{{ trans_choice('product_channels.remote_catalog.import.preview.skipped_exists_list', $skippedExists, ['count' => $skippedExists]) }}</p>
        @endif
        <p class="mt-2 text-xs text-gray-600">{{ __('product_channels.remote_catalog.import.preview.refresh_note') }}</p>
        <div class="mt-4 flex justify-end gap-2">
          <x-filament::button color="gray" wire:click="backFromRemoteCatalogImportPreview">{{ __('product_channels.remote_catalog.import.preview.back') }}</x-filament::button>
          <x-filament::button wire:click="startRemoteCatalogImport">{{ trans_choice('product_channels.remote_catalog.import.dialog.submit', $creatableCount, ['count' => $creatableCount]) }}</x-filament::button>
        </div>
      @elseif (in_array($wizard, ['running', 'done'], true))
        @include('filament.pages.sync.partials.remote-catalog-import-progress')
      @endif
    </div>
  </div>
@endif
