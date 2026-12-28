@use('App\Enums\BuyerVoiceStatus')
@php
    $summary = $report->summary;
    $link = 'font-medium text-primary-600 hover:underline dark:text-primary-400';
    $box = 'rounded-xl border border-warning-300 bg-warning-50 p-4 dark:border-warning-800 dark:bg-warning-950';
    $in = fn (array $texts): string => $texts[$language] ?? (string) (reset($texts) ?: '');
@endphp
<div class="flex flex-col gap-5 text-sm text-gray-950 dark:text-white">
    @include('livewire.buyer-voice.languages')

    @if ($summary === null)
        <p>{{ __('buyer_voice.empty.'.($report->emptyReason() ?? 'not_found')) }}</p>
    @else
        @if ($summary->lost !== [])
            <section class="{{ $box }}">
                <h3 class="font-semibold">{{ __('buyer_voice.panel.lost') }}</h3>
                <ul class="my-2 list-disc pl-5">
                    @foreach ($summary->lost as $decision)
                        <li>{{ $decision->texts === null ? implode(' · ', array_slice($decision->quotes ?? [], 0, 2)) : $in($decision->texts['texts'] ?? []) }}: {{ __($decision->is_shown ? 'buyer_voice.panel.was_shown' : 'buyer_voice.panel.was_hidden') }}</li>
                    @endforeach
                </ul>
                <x-filament::button size="sm" color="gray" wire:click="forgetLost">{{ __('buyer_voice.panel.lost_seen') }}</x-filament::button>
            </section>
        @endif

        @foreach ($summary->having(BuyerVoiceStatus::Asks) as $item)
            <section class="{{ $box }} flex flex-col gap-2.5" wire:key="asks-{{ $item['key'] }}">
                <h3 class="font-semibold">{{ __('buyer_voice.panel.asks', ['topic' => \App\Services\Ai\BuyerVoice\BuyerVoiceDecisions::topicLabel($item['topic'])]) }}</h3>
                <p>{{ $in($item['texts']) }}. {{ __('buyer_voice.panel.mentions', ['count' => $item['count']]) }}</p>
                <ul class="text-gray-600 dark:text-gray-400">
                    @foreach (array_slice($item['quotes'], 0, 3) as $quote)
                        <li>«{{ $quote }}»</li>
                    @endforeach
                </ul>
                <div class="flex flex-wrap gap-2">
                    <x-filament::button size="sm" color="gray" wire:click="decide('{{ $item['key'] }}', true)">{{ __('buyer_voice.panel.show') }}</x-filament::button>
                    <x-filament::button size="sm" color="gray" wire:click="decide('{{ $item['key'] }}', false)">{{ __('buyer_voice.panel.hide') }}</x-filament::button>
                    <x-filament::button size="sm" color="gray" wire:click="hideTopic({{ \Illuminate\Support\Js::from($item['topic']) }})" :tooltip="__('buyer_voice.panel.never_hint')">{{ __('buyer_voice.topics.never') }}</x-filament::button>
                </div>
            </section>
        @endforeach

        @php $short = $summary->isReady() ? $summary->short($language) : ''; @endphp
        <section class="flex flex-col gap-2 rounded-xl border border-gray-200 p-4 dark:border-gray-700">
            <div class="flex items-center gap-2.5">
                <h3 class="font-semibold">{{ __('ai.reviews.block.short') }}</h3>
                <x-filament::badge :color="$short === '' ? 'gray' : 'success'">{{ __($short === '' ? 'buyer_voice.panel.no_summary' : 'buyer_voice.panel.ready') }}</x-filament::badge>
            </div>
            <p>{{ $short !== '' ? $short : $report->obstacleText() }}</p>
            <p class="text-gray-600 dark:text-gray-400">{{ __('buyer_voice.panel.short_hint') }}</p>
        </section>

        @foreach ([true, false] as $isLike)
            @php $items = array_filter($summary->statements, fn (array $item): bool => $item['is_like'] === $isLike && $item['status'] !== BuyerVoiceStatus::Asks); @endphp
            <section>
                <h3 class="pb-1 text-base font-semibold">{{ __($isLike ? 'buyer_voice.likes' : 'buyer_voice.complaints') }}</h3>
                @forelse ($items as $item)
                    @php $isShown = $item['status'] === BuyerVoiceStatus::Shown; @endphp
                    <div class="border-t border-gray-100 py-3 dark:border-gray-800" wire:key="statement-{{ $item['key'] }}">
                        <div class="flex items-start justify-between gap-3">
                            <span class="{{ $isShown ? '' : 'text-gray-500 dark:text-gray-400' }}">
                                {{ $in($item['texts']) }}
                                @unless ($isShown)
                                    <span class="block text-xs">{{ $item['status']->label() }}</span>
                                @endunless
                            </span>
                            <button
                                type="button"
                                wire:click="toggle('{{ $item['key'] }}')"
                                aria-expanded="{{ $open === $item['key'] ? 'true' : 'false' }}"
                                class="shrink-0 rounded-md bg-warning-50 px-2 py-1 text-xs font-medium text-warning-700 ring-1 ring-inset ring-warning-600/20 dark:bg-warning-950 dark:text-warning-400"
                            >{{ __('buyer_voice.panel.mentions', ['count' => $item['count']]) }}</button>
                        </div>
                        @if ($open === $item['key'])
                            <ul class="mt-2.5 rounded-lg bg-gray-100 p-3 dark:bg-gray-800">
                                @foreach ($item['quotes'] as $quote)
                                    <li>«{{ $quote }}»</li>
                                @endforeach
                            </ul>
                            @if ($editing === $item['key'])
                                <div wire:keydown.enter.prevent="save" class="flex flex-col gap-3 pt-3">
                                    <label class="flex flex-col gap-1 font-medium">
                                        {{ __('buyer_voice.panel.statement') }}
                                        <x-filament::input.wrapper :valid="! $errors->has('text')"><x-filament::input type="text" wire:model="text" /></x-filament::input.wrapper>
                                        @error('text') <span class="font-normal text-danger-600">{{ $message }}</span> @enderror
                                    </label>
                                    <label class="flex flex-col gap-1 font-medium">
                                        {{ __('buyer_voice.panel.short_words') }}
                                        <x-filament::input.wrapper :valid="! $errors->has('short')"><x-filament::input type="text" wire:model="short" /></x-filament::input.wrapper>
                                        <span class="font-normal text-gray-600 dark:text-gray-400">{{ __('buyer_voice.panel.short_words_hint') }}</span>
                                    </label>
                                    <div class="flex gap-2">
                                        <x-filament::button size="sm" wire:click="save">{{ __('buyer_voice.panel.save') }}</x-filament::button>
                                        <x-filament::button color="gray" size="sm" wire:click="stop">{{ __('buyer_voice.panel.cancel') }}</x-filament::button>
                                    </div>
                                </div>
                            @else
                                <div class="flex flex-wrap gap-4 pt-2.5">
                                    @if ($isShown)
                                        <button type="button" class="{{ $link }}" wire:click="edit('{{ $item['key'] }}')">{{ __('buyer_voice.panel.edit') }}</button>
                                        <button type="button" class="{{ $link }}" wire:click="decide('{{ $item['key'] }}', false)">{{ __('buyer_voice.panel.hide') }}</button>
                                        <button type="button" class="{{ $link }}" wire:click="reportError('{{ $item['key'] }}')" title="{{ __('buyer_voice.panel.error_hint') }}">{{ __('buyer_voice.panel.error') }}</button>
                                    @endif
                                    @if ($item['is_edited'] || $item['status'] === BuyerVoiceStatus::Hidden)
                                        <button type="button" class="{{ $link }}" wire:click="forget('{{ $item['key'] }}')">{{ __('buyer_voice.panel.back') }}</button>
                                    @endif
                                </div>
                            @endif
                        @endif
                    </div>
                @empty
                    <p class="border-t border-gray-100 py-3 text-gray-600 dark:border-gray-800 dark:text-gray-400">{{ __('buyer_voice.nothing_said') }}</p>
                @endforelse
            </section>
        @endforeach

        @php $shops = $report->reviews->countBy(fn ($review): string => $review->source_name ?? __('buyer_voice.unknown_shop')); @endphp
        <details>
            <summary class="cursor-pointer font-semibold">{{ __('buyer_voice.panel.sources', ['shops' => $summary->insight->shops, 'used' => $summary->insight->reviews, 'all' => $report->reviews->count()]) }}</summary>
            @if ($report->foundTitle !== null)
                <p class="py-2 text-gray-600 dark:text-gray-400">{{ __('buyer_voice.found_as', ['title' => $report->foundTitle]) }}</p>
            @endif
            <p class="py-2">{{ $shops->map(fn (int $count, string $shop): string => $shop.': '.$count)->implode(', ') }}</p>
            <ul class="divide-y divide-gray-100 dark:divide-gray-800">
                @foreach ($report->reviews as $review)
                    <li class="py-2">
                        <span class="block text-xs text-gray-600 dark:text-gray-400">
                            {{ $review->source_name ?? __('buyer_voice.unknown_shop') }}
                            @if ($review->rating !== null)
                                · {{ (float) $review->rating }}/{{ (float) ($review->rating_max ?? 5) }}
                            @endif
                        </span>
                        {{ $review->text }}
                    </li>
                @endforeach
            </ul>
        </details>
        @include('livewire.buyer-voice.footer')
    @endif
</div>
