@php($decisions = $this->openLevelDecisions())
<div
  class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-gray-200 bg-white px-3 py-3 dark:border-white/10 dark:bg-gray-900"
  data-testid="product-channel-open-level"
>
  <div class="min-w-0 flex-1 basis-72 text-sm">
    <p class="font-medium text-gray-950 dark:text-white">{{ __('product_channels.workbench.corrections.levels.'.$level->value) }}</p>
    <p class="text-gray-600 dark:text-gray-300">{{ __('product_channels.workbench.corrections.levels.'.$level->value.'_next') }}</p>
  </div>
  @if (count($decisions) > 1)
    <x-filament::input.wrapper class="w-full sm:w-96">
      <x-filament::input.select
        wire:model.live="problemDetail"
        aria-label="{{ __('product_channels.workbench.corrections.all_decisions') }}"
        data-testid="product-channel-decision"
      >
        <option value="">{{ __('product_channels.workbench.corrections.all_decisions') }}</option>
        @foreach ($decisions as $key => $decision)
          <option value="{{ $key }}">{{ __('product_channels.workbench.corrections.fields.'.$decision['proposal']->kind->value) }}: {{ $decision['proposal']->proposedLabel }} ({{ $decision['count'] }})</option>
        @endforeach
      </x-filament::input.select>
    </x-filament::input.wrapper>
  @endif
  @if ($decisions !== [])
    {{ $this->acceptShownProposalsAction }}
  @endif
</div>
