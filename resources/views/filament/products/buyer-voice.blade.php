@php
    /** @var \App\Services\Ai\BuyerVoice\BuyerVoiceReport $report */
    /** @var array<string, array<string, string>> $texts field => language => HTML */
    /** @var array<string, array<string, \App\Enums\LocalizedValueOrigin|null>> $origins */
    use App\Enums\LocalizedValueOrigin;
    use App\Models\BuyerVoiceInsight;

    $insight = $report->insight;
    $answered = $report->work?->answered() ?? [];
    $unanswered = $report->work?->unanswered() ?? [];
    $obstacle = $report->obstacle();
@endphp
<div
    class="space-y-5 text-sm text-gray-700 dark:text-gray-200"
    x-data="{ language: @js($report->languages[0]) }"
    @if ($report->isWaiting()) wire:poll.10s @endif
>
    @if (count($report->languages) > 1)
        <div class="flex gap-1" role="group" aria-label="{{ __('buyer_voice.language') }}">
            @foreach ($report->languages as $language)
                <button
                    type="button"
                    class="rounded-md px-2 py-1 text-xs font-medium uppercase"
                    x-on:click="language = @js($language)"
                    x-bind:aria-pressed="language === @js($language)"
                    x-bind:class="language === @js($language) ? 'bg-primary-600 text-white' : 'bg-gray-100 text-gray-600 dark:bg-gray-800 dark:text-gray-300'"
                >{{ $language }}</button>
            @endforeach
        </div>
    @endif

    <div class="grid gap-3 md:grid-cols-2">
        @foreach ($texts as $field => $byLanguage)
            <div class="rounded-lg border border-gray-200 p-3 dark:border-gray-700">
                <div class="font-medium">{{ __('buyer_voice.texts.'.$field) }}</div>
                @foreach ($report->languages as $language)
                    <div lang="{{ $language }}" x-show="language === @js($language)" @if (! $loop->first) x-cloak @endif>
                        @if (filled($byLanguage[$language] ?? null))
                            <div class="fi-prose mt-2 max-w-none">{{ str($byLanguage[$language])->sanitizeHtml()->toHtmlString() }}</div>
                            <div class="mt-2 text-xs text-gray-500 dark:text-gray-400" lang="{{ app()->getLocale() }}">
                                {{ __($origins[$field][$language] === LocalizedValueOrigin::AiAccepted ? 'buyer_voice.texts.by_ai' : 'buyer_voice.texts.by_person') }}
                            </div>
                        @else
                            <p class="mt-2 text-gray-500 dark:text-gray-400">{{ __(in_array($field.'.'.$language, $report->work?->emptied ?? [], true) ? 'buyer_voice.texts.emptied' : 'buyer_voice.texts.empty') }}</p>
                        @endif
                    </div>
                @endforeach
            </div>
        @endforeach
    </div>

    @if ($report->isWaiting())
        <div class="rounded-lg border border-gray-200 bg-gray-50 p-3 dark:border-gray-700 dark:bg-gray-900" role="status">
            {{ __('buyer_voice.waiting') }}
        </div>
    @elseif ($report->work?->failure !== null)
        <div class="rounded-lg border border-danger-200 bg-danger-50 p-3 text-danger-700 dark:border-danger-800 dark:bg-danger-950 dark:text-danger-300" role="alert">
            {{ $report->work->failure->message() }}
        </div>
    @elseif ($report->emptyReason() !== null)
        <p class="text-gray-500 dark:text-gray-400">{{ __('buyer_voice.empty.'.$report->emptyReason()) }}</p>
    @endif

    @if ($insight !== null)
        <div class="flex flex-wrap items-center justify-between gap-3">
            <p>
                {{ __('buyer_voice.counts', ['reviews' => $insight->reviews, 'shops' => $insight->shops]) }}
                @if ($report->foundTitle !== null)
                    <span class="text-gray-500 dark:text-gray-400">· {{ __('buyer_voice.found_as', ['title' => $report->foundTitle]) }}</span>
                @endif
            </p>
        </div>

        @if ($unanswered !== [])
            <div class="rounded-lg border border-warning-300 bg-warning-50 p-3 dark:border-warning-800 dark:bg-warning-950">
                <div class="font-medium">{{ __('buyer_voice.missing') }}</div>
                <ul class="mt-2 space-y-1">
                    @foreach ($unanswered as $item)
                        <li>
                            @if ($item['missing'] !== '')
                                <span class="font-medium">{{ $item['missing'] }}</span> ·
                            @endif
                            @include('filament.products.buyer-voice-text', ['texts' => $item['question']])
                        </li>
                    @endforeach
                </ul>
            </div>
        @endif

        <div class="grid gap-5 md:grid-cols-2">
            @foreach ([true, false] as $isLike)
                <div>
                    <div class="font-medium">{{ __($isLike ? 'buyer_voice.likes' : 'buyer_voice.complaints') }}</div>
                    <ul class="mt-2 space-y-2">
                        @forelse ($report->themes($isLike) as $theme)
                            <li class="flex items-start justify-between gap-3">
                                <span>
                                    @include('filament.products.buyer-voice-text', ['texts' => $theme['texts']])
                                    @if ($theme['is_safety'])
                                        <span class="block text-xs text-warning-700 dark:text-warning-400">{{ __('buyer_voice.safety_theme') }}</span>
                                    @endif
                                    @if (($theme['quotes'] ?? []) !== [])
                                        <details class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                                            <summary class="cursor-pointer">{{ __('buyer_voice.proof') }}</summary>
                                            <ul class="mt-1 space-y-1">
                                                @foreach ($theme['quotes'] as $quote)
                                                    <li>«{{ $quote }}»</li>
                                                @endforeach
                                            </ul>
                                        </details>
                                    @endif
                                </span>
                                <span class="shrink-0 whitespace-nowrap text-xs text-gray-500 dark:text-gray-400">
                                    {{ __('buyer_voice.repeated', ['count' => count($theme['reviews']), 'all' => $insight->reviews]) }}
                                </span>
                            </li>
                        @empty
                            <li class="text-gray-500 dark:text-gray-400">{{ __('buyer_voice.nothing_said') }}</li>
                        @endforelse
                    </ul>
                </div>
            @endforeach
        </div>

        @if ($answered !== [])
            <div>
                <div class="font-medium">{{ __('buyer_voice.questions') }}</div>
                <dl class="mt-2 space-y-3">
                    @foreach ($answered as $item)
                        <div>
                            <dt class="font-medium">@include('filament.products.buyer-voice-text', ['texts' => $item['question']])</dt>
                            <dd class="mt-0.5">
                                @include('filament.products.buyer-voice-text', ['texts' => array_replace(array_fill_keys($report->languages, __('buyer_voice.not_translated')), $item['answer'])])
                                <div class="text-xs text-gray-500 dark:text-gray-400">
                                    {{ __('buyer_voice.answer_from', ['fields' => implode(', ', $item['facts'])]) }}
                                    @if ($item['is_safety'])
                                        · <span class="text-warning-700 dark:text-warning-400">{{ __('buyer_voice.safety') }}</span>
                                    @endif
                                </div>
                            </dd>
                        </div>
                    @endforeach
                </dl>
            </div>
        @endif

        <p class="text-xs text-gray-500 dark:text-gray-400">
            {{ __('buyer_voice.not_published') }}
            @if ($obstacle !== null)
                {{ __('buyer_voice.obstacle.'.$obstacle, ['reviews' => BuyerVoiceInsight::MIN_REVIEWS, 'repeats' => BuyerVoiceInsight::MIN_REPEATS]) }}
            @endif
        </p>
    @endif

    @if ($report->reviews->isNotEmpty())
        <details>
            <summary class="cursor-pointer font-medium text-primary-600 dark:text-primary-400">{{ __('buyer_voice.originals', ['count' => $report->reviews->count()]) }}</summary>
            <ul class="mt-2 divide-y divide-gray-100 dark:divide-gray-800">
                @foreach ($report->reviews as $review)
                    <li class="py-2">
                        <div class="text-xs text-gray-500 dark:text-gray-400">
                            {{ $review->source_name ?? __('buyer_voice.unknown_shop') }}
                            @if ($review->rating !== null)
                                · {{ (float) $review->rating }}/{{ (float) ($review->rating_max ?? 5) }}
                            @endif
                        </div>
                        <div>{{ $review->text }}</div>
                    </li>
                @endforeach
            </ul>
        </details>
    @endif
</div>
