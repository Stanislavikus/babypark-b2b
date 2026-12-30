@use('App\Enums\BuyerVoiceStatus')
@use('App\Services\Ai\BuyerVoice\BuyerVoiceDecisions')
@use('Illuminate\Support\Str')
@php
    $summary = $report->summary;
    $link = 'font-medium text-primary-600 hover:underline dark:text-primary-400';
    $box = 'rounded-lg border border-warning-300 bg-warning-50 p-3 dark:border-warning-800 dark:bg-warning-950';
    $muted = 'text-gray-600 dark:text-gray-400';
    $in = fn (array $texts): string => $texts[$language] ?? (string) (reset($texts) ?: '');
    $chip = fn (array $item): string => Str::ucfirst($in($item['short']) ?: $in($item['texts']));
    $asks = $summary?->having(BuyerVoiceStatus::Asks) ?? [];
    $aside = array_filter($summary->statements ?? [], fn (array $item): bool => ! in_array($item['status'], [BuyerVoiceStatus::Shown, BuyerVoiceStatus::Asks], true));
    $byPerson = $report->isOfPerson($field, $language);
    $text = $byPerson ? $report->text($field, $language) : '';
    $short = $summary?->isReady() ? $summary->short($language) : '';
@endphp
<div class="flex flex-col gap-3 text-sm text-gray-950 dark:text-white" @if ($report->isWaiting()) wire:poll.10s @endif>
    @include('livewire.buyer-voice.head', ['decisions' => count($asks) + count($summary->lost ?? [])])

    @if ($report->isWaiting())
        <p class="{{ $muted }}" role="status">{{ __('buyer_voice.waiting') }}</p>
    @elseif ($report->work?->failure !== null)
        <p class="text-danger-700 dark:text-danger-300" role="alert">{{ $report->work->failure->message() }}</p>
    @endif

    @if ($byPerson)
        <div class="fi-prose max-w-none">{!! str($text)->sanitizeHtml() !!}</div>
        <p class="{{ $muted }}">{{ __('buyer_voice.panel.state.person') }}</p>
    @elseif ($short !== '')
        <p class="text-base">{{ $short }}</p>
    @elseif ($summary === null || $summary->obstacle() !== null)
        @if (! $report->isWaiting())
            <p class="{{ $muted }}">{{ $report->obstacleText() ?? ($report->emptyReason() === null ? '' : __('buyer_voice.empty.'.$report->emptyReason(), ['titles' => '«'.implode('», «', $report->similar).'»'])) }}</p>
        @endif
    @endif

    @foreach ($asks as $item)
        <section class="{{ $box }}" wire:key="asks-{{ $item['key'] }}">
            <p><strong>{{ $in($item['texts']) }}.</strong> {{ __('buyer_voice.panel.asks', ['topic' => Str::lcfirst(BuyerVoiceDecisions::topicLabel($item['topic'])), 'count' => $item['count']]) }}</p>
            <p class="{{ $muted }}">{{ implode(' ', array_map(fn (string $quote): string => '«'.$quote.'»', array_slice($item['quotes'], 0, 2))) }}</p>
            <div class="flex flex-wrap gap-2 pt-2">
                <x-filament::button size="sm" color="gray" wire:click="decide('{{ $item['key'] }}', true)">{{ __('buyer_voice.panel.show') }}</x-filament::button>
                <x-filament::button size="sm" color="gray" wire:click="decide('{{ $item['key'] }}', false)">{{ __('buyer_voice.panel.hide') }}</x-filament::button>
            </div>
        </section>
    @endforeach
    @if (($summary->lost ?? []) !== [])
        <section class="{{ $box }}">
            <p class="font-medium">{{ __('buyer_voice.panel.lost') }}</p>
            <ul class="my-2 list-disc pl-5">
                @foreach ($summary->lost as $decision)
                    <li>{{ $decision->texts === null ? implode(' · ', array_slice($decision->quotes ?? [], 0, 2)) : $in($decision->texts['texts'] ?? []) }}: {{ __($decision->is_shown ? 'buyer_voice.panel.was_shown' : 'buyer_voice.panel.was_hidden') }}</li>
                @endforeach
            </ul>
            <x-filament::button size="sm" color="gray" wire:click="forgetLost">{{ __('buyer_voice.panel.lost_seen') }}</x-filament::button>
        </section>
    @endif

    @if ($summary !== null && ! $byPerson)
        @foreach ([true, false] as $isLike)
            @php $items = array_filter($summary->having(BuyerVoiceStatus::Shown), fn (array $item): bool => $item['is_like'] === $isLike); @endphp
            @if ($items !== [])
                <section>
                    <h4 class="pb-1.5 font-medium">{{ __($isLike ? 'buyer_voice.likes' : 'buyer_voice.complaints') }}</h4>
                    <ul class="flex flex-wrap gap-2">
                        @foreach ($items as $item)
                            <li wire:key="chip-{{ $item['key'] }}" class="flex max-w-full items-center gap-1 rounded-lg border bg-white py-1 pl-2.5 pr-1 dark:bg-gray-800 {{ $open === $item['key'] ? 'border-primary-500' : 'border-gray-300 dark:border-gray-600' }}">
                                <button type="button" class="py-1 text-left font-medium" wire:click="toggle('{{ $item['key'] }}')" aria-expanded="{{ $open === $item['key'] ? 'true' : 'false' }}" title="{{ __('buyer_voice.panel.edit') }}">
                                    {{ $chip($item) }} <span class="font-normal text-gray-500 dark:text-gray-400">{{ $item['count'] }}{{ $item['is_disputed'] ? ', '.__('buyer_voice.panel.against', ['count' => count($item['against'])]).($item['mixed'] === [] ? '' : ', '.__('buyer_voice.panel.mixed', ['count' => count($item['mixed'])])) : '' }}</span>
                                </button>
                                <x-filament::icon-button icon="heroicon-m-x-mark" color="gray" size="xs" :label="__('buyer_voice.panel.hide').': '.$chip($item)" wire:click="decide('{{ $item['key'] }}', false)" />
                            </li>
                        @endforeach
                    </ul>
                    @foreach ($items as $item)
                        @continue($open !== $item['key'])
                        <div class="mt-2 flex flex-col gap-2.5 rounded-lg bg-gray-50 p-3 dark:bg-gray-900" wire:key="open-{{ $item['key'] }}">
                            @if ($editing === $item['key'])
                                <div wire:keydown.enter.prevent="save" class="flex flex-col gap-3">
                                    <label class="flex flex-col gap-1 font-medium">
                                        {{ __('buyer_voice.panel.short_words') }}
                                        <x-filament::input.wrapper :valid="! $errors->has('short')"><x-filament::input type="text" wire:model="short" /></x-filament::input.wrapper>
                                        <span class="font-normal {{ $muted }}">{{ __('buyer_voice.panel.short_words_hint') }}</span>
                                    </label>
                                    <label class="flex flex-col gap-1 font-medium">
                                        {{ __('buyer_voice.panel.statement') }}
                                        <x-filament::input.wrapper :valid="! $errors->has('text')"><x-filament::input type="text" wire:model="text" /></x-filament::input.wrapper>
                                        @error('text') <span class="font-normal text-danger-600">{{ $message }}</span> @enderror
                                    </label>
                                    <div class="flex gap-2">
                                        <x-filament::button size="sm" wire:click="save">{{ __('buyer_voice.panel.save') }}</x-filament::button>
                                        <x-filament::button color="gray" size="sm" wire:click="stop">{{ __('buyer_voice.panel.cancel') }}</x-filament::button>
                                    </div>
                                </div>
                            @else
                                <p>{{ $in($item['texts']) }}</p>
                                <ul class="{{ $muted }}">
                                    @foreach (array_slice(array_unique($item['quotes']), 0, 5) as $quote)
                                        <li>«{{ $quote }}»</li>
                                    @endforeach
                                    @foreach (['against', 'mixed'] as $side)
                                        @foreach (array_slice(array_unique($item[$side]), 0, 5) as $quote)
                                            <li>{{ __('buyer_voice.panel.'.$side, ['count' => '']) }}«{{ $quote }}»</li>
                                        @endforeach
                                    @endforeach
                                </ul>
                                <div class="flex flex-wrap gap-4">
                                    <button type="button" class="{{ $link }}" wire:click="edit('{{ $item['key'] }}')">{{ __('buyer_voice.panel.change') }}</button>
                                    @if (isset($item['written']['texts'][$language]) || isset($item['written']['short'][$language]))
                                        <button type="button" class="{{ $link }}" wire:click="forgetText('{{ $item['key'] }}')">{{ __('buyer_voice.panel.back_text') }}</button>
                                    @else
                                        <button type="button" class="{{ $link }}" wire:click="reportError('{{ $item['key'] }}')" title="{{ __('buyer_voice.panel.error_hint') }}">{{ __('buyer_voice.panel.error') }}</button>
                                    @endif
                                </div>
                            @endif
                        </div>
                    @endforeach
                </section>
            @endif
        @endforeach
        @if ($aside !== [])
            <details>
                <summary class="cursor-pointer {{ $muted }}">{{ __('buyer_voice.panel.hidden', ['count' => count($aside)]) }}</summary>
                <ul class="flex flex-col gap-1 pt-2">
                    @foreach ($aside as $item)
                        <li class="flex flex-wrap items-center gap-x-3" wire:key="aside-{{ $item['key'] }}">
                            <span>{{ $in($item['texts']) }}</span>
                            <span class="{{ $muted }}">{{ $item['status'] === BuyerVoiceStatus::Few ? __('buyer_voice.panel.few', ['count' => $item['voices']]) : ($item['status'] === BuyerVoiceStatus::Hidden ? '' : $item['status']->label()) }}</span>
                            @if ($item['status'] === BuyerVoiceStatus::Hidden)
                                <button type="button" class="{{ $link }}" wire:click="{{ $item['is_decided'] && ! $item['is_edited'] ? 'forget' : 'decide' }}('{{ $item['key'] }}'{{ $item['is_decided'] && ! $item['is_edited'] ? '' : ', true' }})">{{ __('buyer_voice.panel.back') }}</button>
                            @endif
                        </li>
                    @endforeach
                </ul>
            </details>
        @endif
    @endif

    @if ($summary !== null)
        <details>
            <summary class="cursor-pointer {{ $muted }}">{{ __('buyer_voice.card.sources', ['reviews' => $summary->insight->reviews, 'shops' => $summary->insight->shops, 'date' => $summary->insight->created_at?->format('d.m.Y')]) }}</summary>
            @if ($report->foundTitle !== null)
                <p class="pt-2 {{ $muted }}">{{ __('buyer_voice.found_as', ['title' => $report->foundTitle]) }}</p>
            @endif
            <ul class="max-h-96 divide-y divide-gray-100 overflow-y-auto dark:divide-gray-800">
                @foreach ($report->reviews as $review)
                    <li class="py-2">
                        <span class="block text-xs {{ $muted }}">{{ $review->source_name ?? __('buyer_voice.unknown_shop') }}{{ $review->rating === null ? '' : ' · '.(float) $review->rating.'/'.(float) ($review->rating_max ?? 5) }}</span>
                        {{ $review->text }}
                    </li>
                @endforeach
            </ul>
        </details>
    @endif
</div>
