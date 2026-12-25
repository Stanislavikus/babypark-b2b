@php($details = $groups === [] || $namesDetails ? [] : array_column($groups[0]->detailsForProduct($productId), 'label'))
@php($blocking = count(array_filter($groups, fn ($group): bool => $group->isBlocking)))

<div class="whitespace-normal px-3 py-3 text-left" data-testid="product-channel-problems-cell">
  @if ($groups === [])
    <span class="text-sm text-gray-500">
      {{ $awaitingCheck ? __('product_channels.workbench.problems.solved_awaiting_check') : '—' }}
    </span>
  @else
    <div class="flex flex-wrap items-center gap-1">
      @foreach (['blocking' => ['danger', $blocking], 'advice' => ['warning', count($groups) - $blocking]] as $level => [$color, $count])
        @if ($count > 0)
          <x-filament::badge :color="$color" :tooltip="__('product_channels.workbench.problems.'.$level)">
            {{ $count }}<span class="sr-only"> {{ __('product_channels.workbench.problems.'.$level) }}</span>
          </x-filament::badge>
        @endif
      @endforeach
      @if ($hasProposal)
        <x-filament::badge color="success">{{ __('product_channels.workbench.problems.has_proposal') }}</x-filament::badge>
      @endif
    </div>
    <p class="mt-1 text-xs text-gray-600 dark:text-gray-300">{{ $groups[0]->title }}@if ($details !== []): {{ implode(', ', array_slice($details, 0, 3)) }}@if (count($details) > 3) +{{ count($details) - 3 }}@endif @endif</p>
  @endif
</div>
