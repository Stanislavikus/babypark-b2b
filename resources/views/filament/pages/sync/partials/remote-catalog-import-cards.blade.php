@php
  $cards = [
    ['key' => 'all', 'filter' => null, 'label' => __('product_channels.remote_catalog.import.cards.all'), 'caption' => __('product_channels.remote_catalog.import.cards.all_caption'), 'count' => $remoteCatalogTotal],
    ['key' => 'linked', 'filter' => 'linked', 'label' => __('product_channels.remote_catalog.import.cards.linked'), 'caption' => __('product_channels.remote_catalog.import.cards.linked_caption'), 'count' => $linkedRemoteCount],
    ['key' => 'needs_action', 'filter' => 'needs_action', 'label' => __('product_channels.remote_catalog.import.cards.needs_action'), 'caption' => __('product_channels.remote_catalog.import.cards.needs_action_caption'), 'count' => $remoteOnlyCount],
  ];
@endphp

<div class="flex flex-wrap gap-2" data-testid="remote-catalog-import-cards">
  @foreach ($cards as $card)
    @php
      $active = ($card['filter'] === null && ($remoteCatalogImportCardFilter === null || $remoteCatalogImportCardFilter === ''))
        || $remoteCatalogImportCardFilter === $card['filter'];
    @endphp
    <button
      type="button"
      wire:click="setRemoteCatalogImportCardFilter(@js($card['filter']))"
      @class([
        'rounded-lg border px-3 py-2 text-left text-xs transition',
        'border-primary-500 bg-primary-50 text-primary-900 dark:bg-primary-500/10 dark:text-primary-100' => $active,
        'border-gray-200 bg-white text-gray-800 hover:border-gray-300 dark:border-white/10 dark:bg-gray-900 dark:text-gray-100' => ! $active,
      ])
      data-testid="remote-catalog-import-card-{{ $card['key'] }}"
    >
      <div class="font-medium">{{ $card['label'] }}</div>
      <div class="text-lg font-semibold tabular-nums">{{ $card['count'] }}</div>
      <div class="text-[11px] text-gray-600 dark:text-gray-300">{{ $card['caption'] }}</div>
    </button>
  @endforeach
</div>
