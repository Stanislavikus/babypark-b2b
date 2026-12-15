@php
  $run = $remoteCatalogImportRunStatus;
  $progress = is_array($run['progress'] ?? null) ? $run['progress'] : [];
  $processed = (int) ($progress['processed'] ?? 0);
  $total = (int) ($progress['total'] ?? 0);
  $rows = is_array($run['rows'] ?? null) ? $run['rows'] : [];
@endphp

<h2 class="text-lg font-semibold">{{ __('product_channels.remote_catalog.import.progress.heading') }}</h2>
<p class="mt-1 text-sm" data-testid="remote-catalog-import-progress-label">
  {{ trans_choice('product_channels.remote_catalog.import.progress.line', $processed, ['processed' => $processed, 'total' => $total]) }}
</p>

<div class="mt-3 overflow-x-auto">
  <table class="min-w-full text-sm" data-testid="remote-catalog-import-result-table">
    <thead>
      <tr class="text-left">
        <th class="p-2">{{ __('product_channels.remote_catalog.import.progress.col_product') }}</th>
        <th class="p-2">{{ __('product_channels.remote_catalog.import.progress.col_sku') }}</th>
        <th class="p-2">{{ __('product_channels.remote_catalog.import.progress.col_result') }}</th>
        <th class="p-2"></th>
      </tr>
    </thead>
    <tbody>
      @foreach ($rows as $row)
        <tr class="border-t border-gray-100 dark:border-white/10">
          <td class="p-2">{{ $row['name'] ?? '—' }}</td>
          <td class="p-2">{{ $row['sku'] ?? '—' }}</td>
          <td class="p-2">
            @if (is_string($row['message_key'] ?? null))
              {{ __($row['message_key'], is_array($row['message_replace'] ?? null) ? $row['message_replace'] : []) }}
            @endif
          </td>
          <td class="p-2">
            @if (filled($row['product_id'] ?? null))
              <a href="{{ \App\Filament\Resources\ProductResource::getUrl('view', ['record' => $row['product_id']]) }}" class="text-primary-600 underline dark:text-primary-400">
                {{ __('product_channels.remote_catalog.import.progress.open_product') }}
              </a>
            @endif
          </td>
        </tr>
      @endforeach
    </tbody>
  </table>
</div>

@if (($run['status'] ?? '') === 'done' || ($run['status'] ?? '') === 'failed')
  <div class="mt-4 flex justify-end">
    <x-filament::button wire:click="finishRemoteCatalogImportWizard" data-testid="remote-catalog-import-done">
      {{ __('product_channels.remote_catalog.import.progress.done') }}
    </x-filament::button>
  </div>
@endif
