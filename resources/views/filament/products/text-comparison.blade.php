@php
    /** @var \App\Models\ProductTextProposal $proposal */
    /** @var ?string $reason */
@endphp
<div class="grid gap-4 text-sm md:grid-cols-2">
    @foreach (['now' => $proposal->before, 'proposed' => $proposal->text] as $side => $text)
        <div class="min-w-0 rounded-lg border border-gray-200 p-4 dark:border-gray-700">
            <h3 class="mb-2 font-medium">{{ __('ai.texts.review.' . $side) }}</h3>
            @if (filled($text))
                <div class="prose prose-sm max-w-none dark:prose-invert">{{ str($text)->sanitizeHtml()->toHtmlString() }}</div>
                @if ($side === 'proposed' && $reason !== null)
                    <p class="mt-2 text-warning-700 dark:text-warning-400">{{ __('ai.texts.reasons.' . $reason) }}</p>
                @endif
            @else
                <p class="text-gray-500 dark:text-gray-400">
                    {{ $side === 'proposed' && $proposal->reason !== null ? __('ai.texts.reasons.' . $proposal->reason) : __('ai.texts.origin.none') }}
                </p>
            @endif
        </div>
    @endforeach
</div>
