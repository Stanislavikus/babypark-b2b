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

      if ($productsWithProposals > 0) {
        array_unshift($problems, [
          'id' => 'figure-proposals',
          'click' => "setProblemFilter('proposals')",
          'active' => $problemFilter === 'proposals',
          'light' => null,
          'title' => null,
          'label' => \Illuminate\Support\Str::ucfirst(__('product_channels.workbench.problems.has_proposal')),
          'count' => $productsWithProposals,
        ]);
      }

      // A shop may miss dozens of characteristics; the worst come first and an open one is never hidden.
      $visible = 12;
      $hidden = count($problems) - $visible;
      $openIsHidden = collect($problems)->skip($visible)->contains('active', true);
    @endphp
    <div class="flex flex-wrap gap-2" x-data="{ all: @js($openIsHidden) }" data-testid="product-channel-readiness-cards">
      @foreach ([...$figures, null, ...$problems] as $place => $figure)
        @if ($figure === null)
          @if ($problems !== [])
            <span class="mx-1 w-px self-stretch bg-gray-200 dark:bg-white/10" aria-hidden="true"></span>
          @endif
          @continue
        @endif
        <button
          type="button"
          wire:click="{{ $figure['click'] }}"
          aria-pressed="{{ $figure['active'] ? 'true' : 'false' }}"
          @if ($place > count($figures) + $visible) x-show="all" x-cloak @endif
          @if ($figure['title'] !== null) title="{{ $figure['title'] }}" @endif
          @class([
            'rounded-lg border px-3 py-2 text-left text-xs transition',
            'border-primary-500 bg-primary-50 text-primary-900 dark:bg-primary-500/10 dark:text-primary-100' => $figure['active'],
            'border-gray-200 bg-white text-gray-800 hover:border-gray-300 dark:border-white/10 dark:bg-gray-900 dark:text-gray-100' => ! $figure['active'],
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
      @if ($hidden > 0)
        <button
          type="button"
          x-show="! all"
          x-on:click="all = true"
          class="self-center px-2 text-xs text-primary-600 underline dark:text-primary-400"
          data-testid="product-channel-more-problems"
        >
          {{ __('product_channels.workbench.problems.more', ['count' => $hidden]) }}
        </button>
      @endif
    </div>
  @endif

  @if ($awaitingCheckCount > 0)
    <p class="text-xs text-gray-700 dark:text-gray-200" data-testid="product-channel-awaiting-check">
      {{ trans_choice('product_channels.workbench.problems.awaiting_check', $awaitingCheckCount, ['count' => $awaitingCheckCount]) }}
    </p>
  @endif
</div>
