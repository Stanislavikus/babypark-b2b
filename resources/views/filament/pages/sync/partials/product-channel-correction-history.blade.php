@php($correction = $this->openedCorrection())
<div class="space-y-3 text-sm" data-testid="product-channel-correction-history">
  @if ($correction === null)
    <ul class="divide-y divide-gray-100 dark:divide-white/5">
      @forelse ($this->corrections() as $item)
        <li class="flex flex-wrap items-center gap-x-3 gap-y-1 py-3" wire:key="correction-{{ $item->id }}">
          <div class="min-w-0 flex-1 basis-72">
            <p class="font-medium text-gray-950 dark:text-white">{{ $this->correctionText($item) }}</p>
            <p class="text-xs text-gray-500 dark:text-gray-400">
              {{ $item->created_at->timezone(config('app.timezone'))->format('d.m.Y H:i') }}@if ($item->user !== null) · {{ $item->user->name }}@endif
            </p>
          </div>
          @if ($item->undone_at !== null)
            <x-filament::badge color="gray">{{ __('product_channels.workbench.corrections.was_undone') }}</x-filament::badge>
          @endif
          <x-filament::link tag="button" size="sm" wire:click="openCorrection('{{ $item->id }}')">{{ __('product_channels.workbench.corrections.view') }}</x-filament::link>
        </li>
      @empty
        <li class="py-3 text-gray-600 dark:text-gray-300">{{ __('product_channels.workbench.corrections.empty') }}</li>
      @endforelse
    </ul>
  @else
    @php($result = $this->correctionResult($correction))
    @php($worse = $result['worse'] ?? [])
    @php($page = $this->correctionChanges($correction, $worse))
    <div class="flex flex-wrap items-center gap-x-3 gap-y-2">
      <x-filament::link tag="button" size="sm" icon="heroicon-m-arrow-left" wire:click="openCorrection(null)">{{ __('product_channels.workbench.corrections.all') }}</x-filament::link>
      <p class="min-w-0 flex-1 basis-72 font-medium text-gray-950 dark:text-white">{{ $this->correctionText($correction) }}</p>
      @if ($correction->undone_at !== null)
        <x-filament::badge color="gray">{{ __('product_channels.workbench.corrections.was_undone') }}</x-filament::badge>
      @elseif ($this->canManageSelection)
        <x-filament::button
          size="sm"
          color="gray"
          wire:click="undoChosenCorrectionChanges"
          x-bind:disabled="$wire.chosenCorrectionChanges.length === 0"
        >{{ __('product_channels.workbench.corrections.undo_chosen') }}</x-filament::button>
        <x-filament::button
          size="sm"
          color="danger"
          wire:click="undoCorrection('{{ $correction->id }}')"
          wire:confirm="{{ __('product_channels.workbench.corrections.undo_confirm') }}"
        >{{ __('product_channels.workbench.corrections.undo_all') }}</x-filament::button>
      @endif
    </div>
    @if ($worse !== [])
      <p class="flex flex-wrap items-center gap-2 text-danger-600 dark:text-danger-400">
        {{ __('product_channels.workbench.corrections.worse', ['count' => count($worse)]) }}
        <x-filament::link tag="button" size="sm" wire:click="openCorrection('{{ $correction->id }}', {{ $this->correctionOnlyWorse ? 'false' : 'true' }})">
          {{ __('product_channels.workbench.corrections.'.($this->correctionOnlyWorse ? 'show_all' : 'show_worse')) }}
        </x-filament::link>
      </p>
    @endif
    <div class="overflow-x-auto rounded-lg border border-gray-200 dark:border-white/10">
      <table class="w-full text-left">
        <thead class="bg-gray-50 text-xs text-gray-600 dark:bg-white/5 dark:text-gray-300">
          <tr>
            <th class="w-8 px-3 py-2"><span class="sr-only">{{ __('product_channels.workbench.corrections.choose') }}</span></th>
            <th class="px-3 py-2 font-medium">{{ __('product_channels.workbench.corrections.what') }}</th>
            <th class="px-3 py-2 font-medium">{{ __('product_channels.workbench.corrections.before') }}</th>
            <th class="px-3 py-2 font-medium">{{ __('product_channels.workbench.corrections.after') }}</th>
            <th class="px-3 py-2"><span class="sr-only">{{ __('product_channels.workbench.corrections.undo') }}</span></th>
          </tr>
        </thead>
        @foreach ($page['changes'] as $key => $changes)
          @php($first = $changes->first())
          @php($open = $changes->whereNull('undone_at'))
          <tbody class="border-t border-gray-200 dark:border-white/10" wire:key="correction-group-{{ $key }}">
            <tr class="bg-gray-50/60 dark:bg-white/5">
              <td colspan="4" class="px-3 py-2">
                @if ($first->product_id !== null)
                  <span class="font-medium text-gray-950 dark:text-white">{{ $first->product?->name }}</span>
                  <span class="text-xs text-gray-500 dark:text-gray-400">{{ $first->product?->sku }}</span>
                  @if (in_array((int) $first->product_id, $worse, true))
                    <span class="ml-1 text-xs text-danger-600 dark:text-danger-400">{{ __('product_channels.workbench.corrections.is_worse') }}</span>
                  @endif
                @else
                  <span class="font-medium text-gray-950 dark:text-white">{{ __('product_channels.workbench.corrections.rule_of', ['category' => $first->category?->name]) }}</span>
                  @if (($skus = $page['worseSkus'][$first->category_id] ?? []) !== [])
                    <span class="block text-xs text-danger-600 dark:text-danger-400">{{ __('product_channels.workbench.corrections.worse', ['count' => count($skus)]) }}: {{ implode(', ', array_slice($skus, 0, 10)) }}@if (count($skus) > 10)…@endif</span>
                  @endif
                @endif
              </td>
              <td class="px-3 py-2 text-right">
                @if ($this->canManageSelection && $first->product_id !== null && $open->count() > 1)
                  <x-filament::link tag="button" size="xs" wire:click="undoCorrectionOfProduct({{ $first->product_id }})">{{ __('product_channels.workbench.corrections.undo_product') }}</x-filament::link>
                @endif
              </td>
            </tr>
            @foreach ($changes as $change)
              <tr wire:key="correction-change-{{ $change->id }}" @class(['align-top', 'text-gray-400 dark:text-gray-500' => $change->undone_at !== null])>
                <td class="px-3 py-2">
                  @if ($this->canManageSelection && $change->undone_at === null)
                    <x-filament::input.checkbox wire:model="chosenCorrectionChanges" value="{{ $change->id }}" aria-label="{{ __('product_channels.workbench.corrections.choose') }}" />
                  @endif
                </td>
                <td class="px-3 py-2">
                  {{ __('product_channels.workbench.corrections.fields.'.$change->field->value) }}
                  @if (filled($change->reason))
                    <span class="block text-xs text-gray-500 dark:text-gray-400">{{ $change->reason }}</span>
                  @endif
                </td>
                <td class="px-3 py-2">{{ $change->before_label ?? __('product_channels.workbench.corrections.no_decision') }}</td>
                <td class="px-3 py-2">{{ $change->after_label ?? __('product_channels.workbench.corrections.no_decision') }}</td>
                <td class="px-3 py-2 text-right">
                  @if ($change->undone_at !== null)
                    <span class="text-xs">{{ __('product_channels.workbench.corrections.was_undone') }}</span>
                  @elseif ($this->canManageSelection)
                    <x-filament::link tag="button" size="xs" wire:click="undoCorrectionChange('{{ $change->id }}')">{{ __('product_channels.workbench.corrections.undo') }}</x-filament::link>
                  @endif
                </td>
              </tr>
            @endforeach
          </tbody>
        @endforeach
      </table>
    </div>
    @if ($page['hasMore'])
      <x-filament::button size="sm" color="gray" wire:click="showMoreCorrectionChanges">{{ __('product_channels.workbench.corrections.more') }}</x-filament::button>
    @endif
  @endif
</div>
