@php
  $panelState = $readinessPanelState;
  $cards = [
    ['key' => 'all', 'filter' => null, 'label' => __('product_channels.workbench.readiness.cards.all'), 'count' => $readinessTotalInChannel],
    ['key' => 'ready', 'filter' => 'ready', 'label' => __('product_channels.workbench.readiness.cards.ready'), 'count' => $readinessReadyCount],
    ['key' => 'warning', 'filter' => 'warning', 'label' => __('product_channels.workbench.readiness.cards.warning'), 'count' => $readinessWarningCount],
    ['key' => 'blocked', 'filter' => 'blocked', 'label' => __('product_channels.workbench.readiness.cards.blocked'), 'count' => $readinessBlockedCount],
    ['key' => 'not_checked', 'filter' => 'not_checked', 'label' => __('product_channels.workbench.readiness.cards.not_checked'), 'count' => $readinessNotCheckedCount],
  ];
  $filterLabels = [
    'ready' => __('product_channels.workbench.readiness.outcomes.ready'),
    'warning' => __('product_channels.workbench.readiness.outcomes.warning'),
    'blocked' => __('product_channels.workbench.readiness.outcomes.blocked'),
    'not_checked' => __('product_channels.workbench.readiness.outcomes.not_checked'),
    'needs_attention' => __('product_channels.workbench.readiness.filters.needs_attention'),
  ];
@endphp

<div
  class="space-y-3 rounded-xl border border-gray-200 px-3 py-3 dark:border-white/10"
  data-testid="product-channel-readiness-panel"
  {!! $readinessPollActive ? 'wire:poll.3s="refreshChannelStateFromPoll"' : '' !!}
>
  @if ($panelState === \App\Enums\ProductChannelWorkbenchPanelState::NeverChecked->value)
    <div>
      <p class="text-sm font-medium text-gray-950 dark:text-white">
        {{ __('product_channels.workbench.readiness.states.never_checked_title') }}
      </p>
      <p class="mt-1 text-xs text-gray-600 dark:text-gray-300">
        {{ __('product_channels.workbench.readiness.states.never_checked_body') }}
      </p>
    </div>
  @elseif (in_array($panelState, [\App\Enums\ProductChannelWorkbenchPanelState::PreviewQueued->value, \App\Enums\ProductChannelWorkbenchPanelState::PreviewRunning->value], true))
    <p class="text-sm text-gray-700 dark:text-gray-200">
      {{ __('product_channels.workbench.readiness.states.preview_running') }}
    </p>
  @elseif ($panelState === \App\Enums\ProductChannelWorkbenchPanelState::PreviewFailed->value)
    <p class="text-sm text-danger-600 dark:text-danger-400">
      {{ __('product_channels.workbench.readiness.states.preview_failed') }}
    </p>
  @elseif ($panelState === \App\Enums\ProductChannelWorkbenchPanelState::PreviewStale->value)
    <div class="rounded-lg border border-warning-300 bg-warning-50 px-3 py-2 text-sm text-warning-900 dark:border-warning-500/40 dark:bg-warning-500/10 dark:text-warning-100">
      {{ __('product_channels.workbench.readiness.states.stale_banner', ['time' => $readinessCompletedAtLabel ?? '—']) }}
    </div>
  @elseif (in_array($panelState, [\App\Enums\ProductChannelWorkbenchPanelState::LiveQueued->value, \App\Enums\ProductChannelWorkbenchPanelState::LiveRunning->value], true))
    <p class="text-sm text-gray-700 dark:text-gray-200">
      {{ __('product_channels.workbench.readiness.states.live_running') }}
    </p>
  @elseif ($panelState === \App\Enums\ProductChannelWorkbenchPanelState::LiveCompleted->value && $liveCompletedAtLabel !== null)
    <p class="text-sm text-gray-700 dark:text-gray-200">
      {{ __('product_channels.workbench.readiness.states.live_completed', [
        'time' => $liveCompletedAtLabel,
        'synced' => $liveSynchronizedCount ?? 0,
        'not_applied' => $liveNotAppliedCount ?? 0,
        'attention' => $liveNeedsAttentionCount ?? 0,
      ]) }}
      @if ($canOpenExecution && $selectedProductCount > 0)
        <a
          href="{{ \App\Filament\Pages\Sync\ManageAdobeProductsExportPreview::getUrl(['account' => $accountId]) }}"
          class="ml-1 text-primary-600 underline dark:text-primary-400"
        >
          {{ __('product_channels.workbench.readiness.detail_report') }}
        </a>
      @endif
    </p>
  @endif

  <div class="flex flex-wrap items-center gap-2 text-xs text-gray-600 dark:text-gray-300">
    @if ($readinessCompletedAtLabel !== null && $panelState !== \App\Enums\ProductChannelWorkbenchPanelState::NeverChecked->value)
      <span>{{ __('product_channels.workbench.readiness.checked_at', ['time' => $readinessCompletedAtLabel]) }}</span>
    @endif
    @if ($canOpenExecution && $selectedProductCount > 0)
      <a
        href="{{ \App\Filament\Pages\Sync\ManageAdobeProductsExportPreview::getUrl(['account' => $accountId]) }}"
        class="text-primary-600 underline dark:text-primary-400"
      >
        {{ __('product_channels.workbench.readiness.detail_report') }}
      </a>
    @endif
  </div>

  @if ($readinessFilter !== null && $readinessFilter !== '' && isset($filterLabels[$readinessFilter]))
    <p class="text-xs text-gray-600 dark:text-gray-300" data-testid="product-channel-readiness-filter-indicator">
      {{ __('product_channels.workbench.readiness.filter.active', ['label' => $filterLabels[$readinessFilter]]) }}
      <button
        type="button"
        wire:click="clearReadinessFilter"
        class="ml-1 text-primary-600 underline dark:text-primary-400"
        data-testid="product-channel-readiness-filter-reset"
      >
        {{ __('product_channels.workbench.readiness.filter.reset') }}
      </button>
    </p>
  @endif

  @if (($readinessReadyAwaitingTrustCount ?? 0) > 0)
    <p class="text-xs text-gray-700 dark:text-gray-200" data-testid="product-channel-readiness-trust-count">
      {{ __('product_channels.workbench.readiness.trust_pending_count', ['count' => $readinessReadyAwaitingTrustCount]) }}
    </p>
  @endif

  @if (($canAccessLiveTransfer ?? false) && ! ($readinessCanTransfer ?? true) && ! ($readinessPollActive ?? false) && filled($transferDisabledReasonText ?? null))
    <p class="text-xs text-gray-600 dark:text-gray-300" data-testid="product-channel-transfer-disabled-reason">
      {{ $transferDisabledReasonText }}
    </p>
  @endif

  @if ($selectedProductCount > 0)
    <div class="flex flex-wrap gap-2" data-testid="product-channel-readiness-cards">
      @foreach ($cards as $card)
        @php
          $active = $card['filter'] === null
            ? blank($readinessFilter) && blank($problemFilter) && $workbenchView === 'products'
            : $readinessFilter === $card['filter'];
        @endphp
        <button
          type="button"
          wire:click="setReadinessFilter(@js($card['filter']))"
          @class([
            'rounded-lg border px-3 py-2 text-left text-xs transition',
            'border-primary-500 bg-primary-50 text-primary-900 dark:bg-primary-500/10 dark:text-primary-100' => $active,
            'border-gray-200 bg-white text-gray-800 hover:border-gray-300 dark:border-white/10 dark:bg-gray-900 dark:text-gray-100' => ! $active,
          ])
          data-testid="product-channel-readiness-card-{{ $card['key'] }}"
        >
          <div class="font-medium">{{ $card['label'] }}</div>
          <div class="text-lg font-semibold tabular-nums">{{ $card['count'] }}</div>
        </button>
      @endforeach
      @foreach ($problemFigures as $figure => $count)
        @continue($count === 0)
        <button
          type="button"
          wire:click="showFigure(@js($figure))"
          @class([
            'rounded-lg border px-3 py-2 text-left text-xs transition',
            'border-primary-500 bg-primary-50 text-primary-900 dark:bg-primary-500/10 dark:text-primary-100' => $problemFilter === $figure,
            'border-gray-200 bg-white text-gray-800 hover:border-gray-300 dark:border-white/10 dark:bg-gray-900 dark:text-gray-100' => $problemFilter !== $figure,
          ])
          data-testid="product-channel-figure-{{ str_replace(':', '-', $figure) }}"
        >
          <div class="font-medium">{{ __('product_channels.workbench.problems.figures.'.str_replace('kind:', '', $figure)) }}</div>
          <div class="text-lg font-semibold tabular-nums">{{ $count }}</div>
        </button>
      @endforeach
    </div>
  @endif

  @if ($awaitingCheckCount > 0)
    <p class="text-xs text-gray-700 dark:text-gray-200" data-testid="product-channel-awaiting-check">
      {{ trans_choice('product_channels.workbench.problems.awaiting_check', $awaitingCheckCount, ['count' => $awaitingCheckCount]) }}
    </p>
  @endif
</div>
