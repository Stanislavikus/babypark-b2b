@use('App\Enums\BuyerVoiceStatus')
@use('App\Enums\LocalizedProductField')
{{-- Two rows of the card: what is ready, what waits for a person, and the way in. --}}
@php
    /** @var \App\Services\Ai\BuyerVoice\BuyerVoiceReport $report */
    $language = $report->languages[0];
    $open = fn (string $action): string => "mountAction('{$action}', {}, { schemaComponent: 'form.product_buyer_voice_actions' })";
    $summaryState = $report->state(LocalizedProductField::BuyerSummary);
    $faqState = $report->state(LocalizedProductField::Faq);
    $asks = count($report->summary?->having(BuyerVoiceStatus::Asks) ?? []) + count($report->summary?->lost ?? []);
    $color = ['same' => 'success', 'person' => 'success', 'new' => 'warning', 'other' => 'warning', 'none' => 'gray'];
    // The short summary when the text begins with it, otherwise the beginning of the list.
    $excerpt = function (LocalizedProductField $field) use ($report, $language): string {
        $html = $report->text($field, $language) ?: $report->prepared($field, $language);
        $html = str($html)->before('<h3>')->toString() ?: $html;

        return str(html_entity_decode(strip_tags(str_replace(['</p>', '</h3>', '</li>'], ' ', $html))))->squish()->limit(220)->toString();
    };
    $missing = array_slice(array_values(array_unique(array_filter(array_column($report->questions?->having(BuyerVoiceStatus::Missing) ?? [], 'missing')))), 0, 3);
@endphp
<div class="text-sm text-gray-950 dark:text-white" @if ($report->isWaiting()) wire:poll.10s @endif>
    @if ($report->isWaiting())
        <p class="mb-3 rounded-lg border border-gray-200 bg-gray-50 p-3 dark:border-gray-700 dark:bg-gray-900" role="status">{{ __('buyer_voice.waiting') }}</p>
    @elseif ($report->work?->failure !== null)
        <p class="mb-3 rounded-lg border border-danger-200 bg-danger-50 p-3 text-danger-700 dark:border-danger-800 dark:bg-danger-950 dark:text-danger-300" role="alert">{{ $report->work->failure->message() }}</p>
    @endif

    <div class="divide-y divide-gray-200 rounded-xl border border-gray-200 dark:divide-gray-700 dark:border-gray-700">
        <div class="px-4 py-3.5">
            <div class="flex flex-wrap items-center gap-2.5">
                <span class="font-medium">{{ __('buyer_voice.texts.buyer_summary') }}</span>
                <x-filament::badge :color="$color[$summaryState]">{{ __('buyer_voice.card.'.$summaryState) }}</x-filament::badge>
                @if ($asks > 0)
                    <x-filament::badge color="warning">{{ __('buyer_voice.card.asks', ['count' => $asks]) }}</x-filament::badge>
                @endif
                <button type="button" class="ml-auto font-medium text-primary-600 hover:underline dark:text-primary-400" wire:click="{{ $open('buyer_summary_panel') }}">{{ __('buyer_voice.card.open') }}</button>
            </div>
            <p class="pt-1 {{ $excerpt(LocalizedProductField::BuyerSummary) === '' ? 'text-gray-600 dark:text-gray-400' : '' }}">
                {{ $excerpt(LocalizedProductField::BuyerSummary) ?: ($report->obstacleText() ?? ($report->emptyReason() === null ? '' : __('buyer_voice.empty.'.$report->emptyReason()))) }}
            </p>
        </div>
        <div class="px-4 py-3.5">
            <div class="flex flex-wrap items-center gap-2.5">
                <span class="font-medium">{{ __('buyer_voice.texts.faq') }}</span>
                <x-filament::badge :color="$color[$faqState]">{{ $report->has(BuyerVoiceStatus::Shown) > 0 ? __('buyer_voice.card.answers', ['count' => $report->has(BuyerVoiceStatus::Shown)]) : __('buyer_voice.card.'.$faqState) }}</x-filament::badge>
                @if ($report->has(BuyerVoiceStatus::Asks) > 0)
                    <x-filament::badge color="warning">{{ __('buyer_voice.card.asks', ['count' => $report->has(BuyerVoiceStatus::Asks)]) }}</x-filament::badge>
                @endif
                @foreach ($missing as $name)
                    <x-filament::badge color="danger">{{ __('buyer_voice.card.missing', ['field' => $name]) }}</x-filament::badge>
                @endforeach
                <button type="button" class="ml-auto font-medium text-primary-600 hover:underline dark:text-primary-400" wire:click="{{ $open('buyer_faq_panel') }}">{{ __('buyer_voice.card.open') }}</button>
            </div>
            <p class="pt-1">{{ implode(' ', array_map(fn (array $item): string => $item['question'][$language] ?? reset($item['question']), array_slice($report->questions?->having(BuyerVoiceStatus::Shown) ?? [], 0, 3))) }}</p>
        </div>
    </div>
    <p class="pt-3 text-gray-600 dark:text-gray-400">
        @if ($report->summary !== null)
            {{ __('buyer_voice.card.sources', ['reviews' => $report->summary->insight->reviews, 'shops' => $report->summary->insight->shops, 'date' => $report->summary->insight->created_at?->format('d.m.Y')]) }}
        @endif
        {{ __('buyer_voice.not_published') }}
    </p>
</div>
