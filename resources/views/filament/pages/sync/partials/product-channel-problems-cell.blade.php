@php($blocking = count(array_filter($groups, fn ($group): bool => $group->isBlocking)))

<div class="whitespace-normal px-3 py-3 text-left" data-testid="product-channel-problems-cell">
  @if ($groups === [])
    <span class="text-sm text-gray-500">
      {{ $awaitingCheck ? __('product_channels.workbench.problems.solved_awaiting_check') : '—' }}
    </span>
  @else
    <div class="flex flex-wrap items-center gap-1">
      <x-filament::badge :color="$blocking > 0 ? 'danger' : 'warning'">
        {{ trans_choice('product_channels.workbench.problems.count', count($groups), ['count' => count($groups)]) }}
      </x-filament::badge>
      @if ($hasProposal)
        <x-filament::badge color="success">{{ __('product_channels.workbench.problems.has_proposal') }}</x-filament::badge>
      @endif
    </div>
    <p class="mt-1 text-xs text-gray-600 dark:text-gray-300">{{ $groups[0]->title }}</p>
  @endif
</div>
