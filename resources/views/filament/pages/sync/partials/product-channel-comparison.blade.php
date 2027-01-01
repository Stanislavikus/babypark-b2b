<div class="space-y-2 text-sm" data-testid="product-channel-comparison">
  @if ($rows === [])
    <p>{{ __('product_channels.workbench.problems.nothing_to_accept') }}</p>
  @else
    <div class="max-h-80 overflow-auto rounded-lg border border-gray-200 dark:border-white/10">
      <table class="w-full text-left">
        <thead class="bg-gray-50 text-xs text-gray-600 dark:bg-white/5 dark:text-gray-300">
          <tr>
            <th class="px-3 py-2 font-medium">{{ __('product_channels.workbench.problems.columns.current') }}</th>
            <th class="px-3 py-2 font-medium">{{ __('product_channels.workbench.problems.columns.proposed') }}</th>
            <th class="px-3 py-2 font-medium">{{ __('product_channels.workbench.problems.columns.reason') }}</th>
            <th class="px-3 py-2 text-right font-medium">{{ __('product_channels.workbench.problems.columns.products') }}</th>
          </tr>
        </thead>
        <tbody class="divide-y divide-gray-100 dark:divide-white/5">
          @foreach ($rows as $row)
            <tr>
              <td class="px-3 py-2 text-gray-600 dark:text-gray-300">{{ $row['proposal']->currentLabel ?? __('product_channels.workbench.problems.empty_value') }}</td>
              <td class="px-3 py-2 font-medium text-gray-950 dark:text-white">{{ $row['proposal']->proposedLabel }}</td>
              <td class="px-3 py-2 text-gray-600 dark:text-gray-300">{{ $row['proposal']->reason }}</td>
              <td class="px-3 py-2 text-right tabular-nums">{{ $row['count'] }}</td>
            </tr>
          @endforeach
        </tbody>
      </table>
    </div>
  @endif

  @if ($withoutProposal > 0)
    <p class="text-xs text-gray-600 dark:text-gray-300">
      {{ trans_choice('product_channels.workbench.problems.without_proposal', $withoutProposal, ['count' => $withoutProposal]) }}
    </p>
  @endif
</div>
