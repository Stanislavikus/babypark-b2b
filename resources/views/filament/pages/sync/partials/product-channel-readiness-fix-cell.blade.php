@php
  $row = $row ?? null;
@endphp

<div class="whitespace-normal break-words">
@if ($row === null)
  <span class="text-sm text-gray-500">—</span>
@elseif (($row['outcome_label'] ?? '') === __('sync_preview.outcomes.ready'))
  <span class="text-sm text-gray-500">—</span>
@else
  @php
    $findings = $row['findings'] ?? [];
    $extraCount = max(0, count($findings) - 1);
  @endphp

  @if ($findings === [])
    <span class="text-sm text-gray-800 dark:text-gray-100">
      {{ is_string($row['attention_summary'] ?? null) && $row['attention_summary'] !== '' ? $row['attention_summary'] : '—' }}
    </span>
  @else
    <div class="space-y-1">
      @include('filament.pages.sync.partials.product-channel-readiness-finding', [
        'finding' => $findings[0],
        'compact' => true,
      ])

      @if ($extraCount > 0)
        <p class="text-xs text-gray-500 dark:text-gray-400">
          {{ __('product_channels.workbench.readiness.more_findings', ['count' => $extraCount]) }}
        </p>
      @endif
    </div>
  @endif
@endif
</div>
