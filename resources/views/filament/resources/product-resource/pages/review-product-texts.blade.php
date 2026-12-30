<x-filament-panels::page>
    @php $run = $this->runs()->first(); @endphp
    @if ($run !== null)
        <div class="flex flex-wrap items-center gap-x-4 gap-y-1 rounded-lg border border-gray-200 bg-white p-3 text-sm dark:border-gray-700 dark:bg-gray-900" role="status">
            <span class="font-medium">{{ $this->nameOf($run) }}</span>
            @if ($run->finished_at === null)
                <span>{{ __('ai.texts.review.running', ['done' => $run->products - count($run->pending_ids), 'all' => $run->products]) }}</span>
            @else
                <span>{{ __('ai.texts.review.finished') }}</span>
            @endif
            <span>{{ __('ai.texts.review.cost', ['cost' => number_format((float) $run->cost_usd, 2, '.', '')]) }}</span>
            @if ($run->failure !== null)
                <span class="text-danger-600 dark:text-danger-400">{{ $run->failure->message() }}</span>
            @endif
        </div>
    @endif

    {{ $this->table }}
</x-filament-panels::page>
