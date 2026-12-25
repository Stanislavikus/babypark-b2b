<div class="divide-y divide-gray-100 text-sm dark:divide-white/5" data-testid="product-channel-product-problems">
  @foreach ($groups as $group)
    @php($proposal = $proposals[$group->kind->value] ?? null)
    @php($details = $group->detailsForProduct((int) $product->id))
    <section class="space-y-2 py-3 first:pt-0" wire:key="product-problem-{{ $product->id }}-{{ $group->key }}">
      <div class="flex items-start gap-3">
        <span @class(['mt-1.5 size-2 shrink-0 rounded-full', 'bg-danger-500' => $group->isBlocking, 'bg-warning-500' => ! $group->isBlocking])></span>
        <div class="min-w-0 flex-1">
          <p class="font-medium text-gray-950 dark:text-white">{{ $group->title }}</p>
          <p class="text-xs text-gray-500 dark:text-gray-400">
            {{ __('product_channels.workbench.problems.'.($group->isBlocking ? 'blocking' : 'advice')) }}
          </p>
        </div>
        @if ($proposal === null && in_array($group->kind, [\App\Enums\ProductChannelProblemKind::Characteristic, \App\Enums\ProductChannelProblemKind::Photo, \App\Enums\ProductChannelProblemKind::Content], true))
          <x-filament::button
            tag="a"
            size="xs"
            color="gray"
            :href="\App\Filament\Resources\ProductResource::getUrl('edit', ['record' => $product])"
          >
            {{ __('product_channels.workbench.problems.fill_in_card') }}
          </x-filament::button>
        @endif
      </div>

      @if ($details !== [])
        <ul class="ml-5 flex flex-wrap gap-1">
          @foreach ($details as $detail)
            <li class="rounded-md bg-gray-100 px-2 py-1 text-xs text-gray-700 dark:bg-white/10 dark:text-gray-200">
              {{ $detail->label }}
              @if ($detail->actionUrl !== null)
                <a href="{{ $detail->actionUrl }}" class="ml-1 text-primary-600 underline dark:text-primary-400">{{ $detail->actionLabel }}</a>
              @endif
            </li>
          @endforeach
        </ul>
      @endif

      @if ($proposal !== null)
        <dl class="ml-5 grid grid-cols-[7rem_1fr] gap-x-3 gap-y-1 rounded-lg bg-gray-50 px-3 py-2 dark:bg-white/5">
          <dt class="text-gray-500 dark:text-gray-400">{{ __('product_channels.workbench.problems.columns.current') }}</dt>
          <dd>{{ $proposal->currentLabel ?? __('product_channels.workbench.problems.empty_value') }}</dd>
          <dt class="text-gray-500 dark:text-gray-400">{{ __('product_channels.workbench.problems.columns.proposed') }}</dt>
          <dd class="font-medium text-gray-950 dark:text-white">{{ $proposal->proposedLabel }}</dd>
          <dt class="text-gray-500 dark:text-gray-400">{{ __('product_channels.workbench.problems.columns.reason') }}</dt>
          <dd>{{ $proposal->reason }}</dd>
        </dl>
        @if ($canManage)
          <div class="ml-5">
            <x-filament::button
              size="xs"
              wire:click="acceptProductProposal({{ $product->id }}, '{{ $group->kind->value }}')"
              data-testid="product-channel-accept-{{ $group->kind->value }}"
            >
              {{ __('product_channels.workbench.problems.accept_one') }}
            </x-filament::button>
          </div>
        @endif
      @endif
    </section>
  @endforeach

  @if ($groups === [])
    <p>{{ __('product_channels.workbench.problems.none_for_product') }}</p>
  @endif

  @if ($variantFindings !== [])
    <section class="space-y-1 py-3">
      <p class="font-medium text-gray-950 dark:text-white">{{ __('product_channels.workbench.problems.variants') }}</p>
      <ul class="space-y-1 text-xs text-gray-600 dark:text-gray-300">
        @foreach ($variantFindings as $finding)
          <li>{{ $finding['variant_context'] }}: {{ $finding['summary'] }}@if (filled($finding['field_context'] ?? null)) · {{ $finding['field_context'] }}@endif</li>
        @endforeach
      </ul>
    </section>
  @endif
</div>
