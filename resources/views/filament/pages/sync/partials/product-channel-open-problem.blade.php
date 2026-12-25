<div
  class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-gray-200 bg-white px-3 py-3 dark:border-white/10 dark:bg-gray-900"
  data-testid="product-channel-open-problem"
>
  <div class="min-w-0 flex-1 basis-72 text-sm">
    <p class="font-medium text-gray-950 dark:text-white">
      {{ $open['title'] }}
      <span @class(['ml-1 text-xs font-normal', 'text-danger-600 dark:text-danger-400' => $open['blocking'], 'text-gray-500 dark:text-gray-400' => ! $open['blocking']])>
        {{ __('product_channels.workbench.problems.'.($open['blocking'] ? 'blocking' : 'advice')) }}
      </span>
    </p>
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
