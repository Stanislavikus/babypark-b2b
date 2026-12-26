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
        data-testid="product-channel-open-preview"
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
    @php
      $lights = ['ready' => 'bg-success-500', 'warning' => 'bg-warning-500', 'blocked' => 'bg-danger-500', 'not_checked' => 'bg-gray-400'];
      // A light background only where there is something to look at: a zero stays plain.
      $plain = 'border-gray-200 bg-white hover:border-gray-300 dark:border-white/10 dark:bg-gray-900';
      $tints = [
        'bg-success-500' => 'border-success-200 bg-success-50 hover:border-success-300 dark:border-success-500/30 dark:bg-success-500/10',
        'bg-warning-500' => 'border-warning-200 bg-warning-50 hover:border-warning-300 dark:border-warning-500/30 dark:bg-warning-500/10',
        'bg-danger-500' => 'border-danger-200 bg-danger-50 hover:border-danger-300 dark:border-danger-500/30 dark:bg-danger-500/10',
        'bg-gray-400' => 'border-gray-300 bg-gray-100 hover:border-gray-400 dark:border-white/20 dark:bg-white/10',
      ];
      $figures = [];

      foreach ($cards as $card) {
        $figures[] = [
          'id' => 'readiness-card-'.$card['key'],
          'click' => 'setReadinessFilter('.\Illuminate\Support\Js::from($card['filter']).')',
          'active' => $card['filter'] === null ? blank($readinessFilter) && blank($problemFilter) : $readinessFilter === $card['filter'],
          'light' => $lights[$card['key']] ?? null,
          'title' => null,
          'label' => $card['label'],
          'count' => $card['count'],
        ];
      }

      $problems = array_map(fn (array $group): array => [
        'id' => 'problem',
        'click' => 'setProblemFilter('.\Illuminate\Support\Js::from($group['key']).')',
        'active' => $problemFilter === $group['key'],
        'light' => $group['blocking'] ? 'bg-danger-500' : 'bg-warning-500',
        'title' => __('product_channels.workbench.problems.'.($group['blocking'] ? 'blocking' : 'advice')),
        'label' => $group['title'],
        'count' => $group['count'],
      ], $problemGroups);

      $levels = array_sum($correctionLevels) === 0 ? [] : array_map(fn (string $level, string $light): array => [
        'id' => 'level-'.$level,
        'click' => 'setProblemFilter('.\Illuminate\Support\Js::from('level:'.$level).')',
        'active' => $problemFilter === 'level:'.$level,
        'light' => $light,
        'title' => __('product_channels.workbench.corrections.levels.'.$level.'_hint'),
        'label' => __('product_channels.workbench.corrections.levels.'.$level),
        'count' => $correctionLevels[$level] ?? 0,
      ], ['exact', 'confirm', 'individual'], ['bg-success-500', 'bg-warning-500', 'bg-danger-500']);
    @endphp
    {{-- One question, one row: in what state the products are, what is wrong with them, and what the platform can correct. --}}
    @foreach (['statuses' => $figures, 'problems' => $problems, 'corrections' => $levels] as $row => $items)
      @continue($items === [])
      <div data-testid="product-channel-row-{{ $row }}">
        <p class="mb-1 text-xs font-medium text-gray-500 dark:text-gray-400">{{ __('product_channels.workbench.problems.rows.'.$row) }}</p>
        <div class="flex flex-wrap items-center gap-2">
          @foreach ($items as $figure)
            <button
              type="button"
              wire:click="{{ $figure['click'] }}"
              aria-pressed="{{ $figure['active'] ? 'true' : 'false' }}"
              @if ($figure['title'] !== null) title="{{ $figure['title'] }}" @endif
              @class([
                'rounded-lg border px-3 py-2 text-left text-xs transition',
                'border-gray-900 bg-white text-gray-950 ring-1 ring-gray-900 dark:border-white dark:bg-gray-900 dark:text-white dark:ring-white' => $figure['active'],
                'text-gray-800 dark:text-gray-100' => ! $figure['active'],
                $figure['light'] !== null && $figure['count'] > 0 ? $tints[$figure['light']] : $plain => ! $figure['active'],
              ])
              data-testid="product-channel-{{ $figure['id'] }}"
            >
              <span class="flex items-center gap-1.5 font-medium">
                @if ($figure['light'] !== null)
                  <span class="size-2 shrink-0 rounded-full {{ $figure['light'] }}" aria-hidden="true"></span>
                @endif
                {{ $figure['label'] }}
              </span>
              <span class="block text-lg font-semibold tabular-nums">{{ $figure['count'] }}</span>
              @if ($figure['title'] !== null)
                <span class="sr-only">{{ $figure['title'] }}</span>
              @endif
            </button>
          @endforeach
          @if ($row === 'corrections' && $this->fixExactAction->isVisible())
            {{ $this->fixExactAction }}
          @endif
        </div>
      </div>
    @endforeach
  @endif

  @if ($selectedProductCount > 0 && ($lastCorrection !== null || $this->corrections()->isNotEmpty()))
    <div class="flex flex-wrap items-center gap-x-3 gap-y-1 border-t border-gray-200 pt-3 text-sm text-gray-700 dark:border-white/10 dark:text-gray-200" data-testid="product-channel-last-correction">
      @if ($lastCorrection !== null)
        <span>{{ $lastCorrection['text'] }} <span class="text-xs text-gray-500 dark:text-gray-400">{{ $lastCorrection['time'] }}</span></span>
        @if (! $lastCorrection['checked'])
          <span class="text-xs text-gray-500 dark:text-gray-400">{{ __('product_channels.workbench.corrections.check_pending') }}</span>
        @else
          <span class="text-xs text-gray-600 dark:text-gray-300">{{ __('product_channels.workbench.corrections.after_check', ['ready' => $lastCorrection['ready']]) }}</span>
          @if ($lastCorrection['worse'] > 0)
            <x-filament::badge color="danger">{{ __('product_channels.workbench.corrections.worse', ['count' => $lastCorrection['worse']]) }}</x-filament::badge>
          @endif
        @endif
        <x-filament::link tag="button" size="sm" wire:click="showCorrection('{{ $lastCorrection['id'] }}')">{{ __('product_channels.workbench.corrections.view') }}</x-filament::link>
        @if ($canManageSelection)
          <x-filament::link
            tag="button"
            size="sm"
            color="gray"
            wire:click="undoCorrection('{{ $lastCorrection['id'] }}')"
            wire:confirm="{{ __('product_channels.workbench.corrections.undo_confirm') }}"
          >{{ __('product_channels.workbench.corrections.undo') }}</x-filament::link>
        @endif
      @endif
      <span class="ml-auto">{{ $this->correctionHistoryAction }}</span>
    </div>
  @endif

  @if ($awaitingCheckCount > 0 && ! $readinessPollActive)
    <p class="text-xs text-gray-700 dark:text-gray-200" data-testid="product-channel-awaiting-check">
      {{ trans_choice('product_channels.workbench.problems.awaiting_check', $awaitingCheckCount, ['count' => $awaitingCheckCount]) }}
    </p>
  @endif
</div>
