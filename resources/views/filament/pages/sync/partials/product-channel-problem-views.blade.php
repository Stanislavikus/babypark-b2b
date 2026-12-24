<div class="space-y-2" data-testid="product-channel-problem-views">
  <div class="flex flex-wrap items-center justify-between gap-2">
    <div class="inline-flex rounded-lg border border-gray-200 bg-white p-0.5 dark:border-white/10 dark:bg-gray-900" role="tablist">
      @foreach (['products', 'problems'] as $view)
        <button
          type="button"
          role="tab"
          aria-selected="{{ $workbenchView === $view ? 'true' : 'false' }}"
          wire:click="setWorkbenchView(@js($view))"
          @class([
            'rounded-md px-3 py-1.5 text-sm font-medium transition',
            'bg-primary-50 text-primary-900 dark:bg-primary-500/10 dark:text-primary-100' => $workbenchView === $view,
            'text-gray-600 hover:text-gray-950 dark:text-gray-300 dark:hover:text-white' => $workbenchView !== $view,
          ])
          data-testid="product-channel-view-{{ $view }}"
        >
          {{ __('product_channels.workbench.problems.views.'.$view) }}
        </button>
      @endforeach
    </div>

    @if ($this->isProblemView() && ($this->openProblem()['proposals'] ?? 0) > 0)
      {{ $this->acceptShownProposalsAction }}
    @endif
  </div>

  @if ($this->isProblemView())
    @if ($problemGroups === [])
      <p class="rounded-xl border border-gray-200 px-3 py-3 text-sm text-gray-700 dark:border-white/10 dark:text-gray-200">
        {{ __('product_channels.workbench.problems.none') }}
      </p>
    @else
      <ul
        class="max-h-72 divide-y divide-gray-100 overflow-y-auto rounded-xl border border-gray-200 bg-white dark:divide-white/5 dark:border-white/10 dark:bg-gray-900"
        data-testid="product-channel-problem-list"
      >
        @foreach ($problemGroups as $group)
          <li
            wire:key="problem-{{ $group['key'] }}"
            @class(['flex flex-wrap items-center gap-x-3 gap-y-1 px-3', 'bg-primary-50 dark:bg-primary-500/10' => $problemFilter === $group['key']])
          >
            <button
              type="button"
              wire:click="setProblemFilter(@js($group['key']))"
              class="flex min-w-0 flex-1 items-center gap-3 py-2 text-left text-sm text-gray-950 dark:text-white"
              aria-pressed="{{ $problemFilter === $group['key'] ? 'true' : 'false' }}"
              data-testid="product-channel-problem-row"
            >
              <span
                @class(['size-2 shrink-0 rounded-full', 'bg-danger-500' => $group['blocking'], 'bg-warning-500' => ! $group['blocking']])
                title="{{ __('product_channels.workbench.problems.'.($group['blocking'] ? 'blocking' : 'advice')) }}"
              ></span>
              <span class="min-w-0 flex-1">{{ $group['title'] }}</span>
              @if ($group['proposals'] > 0)
                <span class="text-xs text-success-700 dark:text-success-400">
                  {{ __('product_channels.workbench.problems.with_proposal', ['count' => $group['proposals']]) }}
                </span>
              @endif
              <span class="w-12 text-right font-semibold tabular-nums">{{ $group['count'] }}</span>
            </button>
            @if ($group['action_url'] !== null)
              <a href="{{ $group['action_url'] }}" class="text-xs text-primary-600 underline dark:text-primary-400">{{ $group['action_label'] }}</a>
            @endif
          </li>
        @endforeach
      </ul>
    @endif
  @endif
</div>
