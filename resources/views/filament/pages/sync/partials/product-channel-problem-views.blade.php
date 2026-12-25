<div class="space-y-2" data-testid="product-channel-problem-views">
  <div class="flex">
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
  </div>

  @if ($this->isProblemView())
    @if ($problemGroups === [])
      <p class="rounded-xl border border-gray-200 px-3 py-3 text-sm text-gray-700 dark:border-white/10 dark:text-gray-200">
        {{ __('product_channels.workbench.problems.none') }}
      </p>
    @else
      @php($open = $this->openProblem())
      <div class="overflow-hidden rounded-xl border border-gray-200 bg-white dark:border-white/10 dark:bg-gray-900">
        <div class="flex items-end gap-3 border-b border-gray-200 px-3 py-2 text-xs text-gray-500 dark:border-white/10 dark:text-gray-400">
          <p class="min-w-0 flex-1">
            <span class="block text-sm font-medium text-gray-950 dark:text-white">{{ __('product_channels.workbench.problems.choose_heading') }}</span>
            {{ __('product_channels.workbench.problems.choose_hint') }}
          </p>
          <span class="w-20 text-right">{{ __('product_channels.workbench.problems.columns.products') }}</span>
          <span class="w-28 text-right">{{ __('product_channels.workbench.problems.columns.with_value') }}</span>
        </div>
        <ul
          class="max-h-72 divide-y divide-gray-100 overflow-y-auto dark:divide-white/5"
          role="radiogroup"
          aria-label="{{ __('product_channels.workbench.problems.choose_heading') }}"
          data-testid="product-channel-problem-list"
        >
          @foreach ($problemGroups as $group)
            @php($isOpen = $problemFilter === $group['key'])
            <li wire:key="problem-{{ $group['key'] }}" role="presentation">
              <button
                type="button"
                role="radio"
                aria-checked="{{ $isOpen ? 'true' : 'false' }}"
                wire:click="setProblemFilter(@js($group['key']))"
                @class([
                  'flex w-full items-center gap-3 px-3 py-2 text-left text-sm text-gray-950 dark:text-white',
                  'bg-primary-50 font-medium dark:bg-primary-500/10' => $isOpen,
                  'hover:bg-gray-50 dark:hover:bg-white/5' => ! $isOpen,
                ])
                data-testid="product-channel-problem-row"
              >
                <span
                  @class([
                    'size-4 shrink-0 rounded-full bg-white dark:bg-gray-900',
                    'border-[5px] border-primary-600' => $isOpen,
                    'border border-gray-300 dark:border-white/30' => ! $isOpen,
                  ])
                ></span>
                <span class="min-w-0 flex-1">
                  {{ $group['title'] }}
                  <span @class(['ml-1 text-xs font-normal', 'text-danger-600 dark:text-danger-400' => $group['blocking'], 'text-gray-500 dark:text-gray-400' => ! $group['blocking']])>
                    {{ __('product_channels.workbench.problems.'.($group['blocking'] ? 'blocking' : 'advice')) }}
                  </span>
                </span>
                <span class="w-20 text-right font-semibold tabular-nums">{{ $group['count'] }}</span>
                <span class="w-28 text-right tabular-nums text-gray-600 dark:text-gray-300">{{ $group['proposals'] > 0 ? $group['proposals'] : '—' }}</span>
              </button>
            </li>
          @endforeach
        </ul>

        @if ($open !== null)
          <div
            class="flex flex-wrap items-center justify-between gap-3 border-t border-gray-200 bg-gray-50 px-3 py-3 dark:border-white/10 dark:bg-white/5"
            data-testid="product-channel-open-problem"
          >
            <div class="min-w-0 flex-1 basis-72 text-sm">
              <p class="font-medium text-gray-950 dark:text-white">{{ $open['title'] }}</p>
              <p class="text-gray-600 dark:text-gray-300">
                {{ __('product_channels.workbench.problems.'.($open['proposals'] > 0 ? 'next_with_value' : 'next_without_value'), ['proposals' => $open['proposals'], 'count' => $open['count']]) }}
              </p>
            </div>
            @if ($open['proposals'] > 0)
              {{ $this->acceptShownProposalsAction }}
            @elseif ($open['action_url'] !== null)
              <x-filament::button tag="a" size="sm" color="gray" :href="$open['action_url']">{{ $open['action_label'] }}</x-filament::button>
            @endif
          </div>
        @endif
      </div>
    @endif
  @endif
</div>
