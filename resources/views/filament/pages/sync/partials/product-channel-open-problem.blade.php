@php($details = $this->openProblemDetails())
@php($chosen = collect($details)->firstWhere('label', $problemDetail))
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
      {{ __('product_channels.workbench.problems.'.match (true) {
        $open['proposals'] > 0 => 'next_with_value',
        $details !== [] => 'next_with_details',
        default => 'next_without_value',
      }, ['proposals' => $open['proposals'], 'count' => $open['count']]) }}
    </p>
  </div>
  @if (count($details) > 1)
    <x-filament::input.wrapper class="w-full sm:w-72">
      <x-filament::input.select
        wire:model.live="problemDetail"
        aria-label="{{ __('product_channels.workbench.problems.any_detail') }}"
        data-testid="product-channel-problem-detail"
      >
        <option value="">{{ __('product_channels.workbench.problems.any_detail') }}</option>
        @foreach ($details as $detail)
          <option value="{{ $detail->label }}">{{ $detail->label }} ({{ count($detail->productIds) }})</option>
        @endforeach
      </x-filament::input.select>
    </x-filament::input.wrapper>
  @endif
  @php($link = $chosen ?? (count($details) === 1 ? $details[0] : null))
  @if ($open['proposals'] > 0)
    {{ $this->acceptShownProposalsAction }}
  @elseif ($link?->actionUrl !== null)
    <x-filament::button tag="a" size="sm" color="gray" :href="$link->actionUrl">{{ $link->actionLabel }}</x-filament::button>
  @endif
</div>
