@use('App\Enums\BuyerVoiceSource')
@use('App\Enums\BuyerVoiceStatus')
@use('App\Services\Ai\BuyerVoice\BuyerVoiceDecisions')
@use('Illuminate\Support\Str')
@php
    $questions = $report->questions;
    $having = fn (BuyerVoiceStatus $status): array => $questions?->having($status) ?? [];
    $link = 'font-medium text-primary-600 hover:underline dark:text-primary-400';
    $box = 'rounded-lg border border-warning-300 bg-warning-50 p-3 dark:border-warning-800 dark:bg-warning-950';
    $muted = 'text-gray-600 dark:text-gray-400';
    $in = fn (array $texts): string => $texts[$language] ?? (string) (reset($texts) ?: '');
    $shown = $having(BuyerVoiceStatus::Shown);
    $asks = $having(BuyerVoiceStatus::Asks);
    $outdated = $having(BuyerVoiceStatus::Outdated);
    $missing = $having(BuyerVoiceStatus::Missing);
    $hidden = $having(BuyerVoiceStatus::Hidden);
    $asked = [];
@endphp
<div class="flex flex-col gap-3 border-t border-gray-200 pt-5 text-sm text-gray-950 dark:border-gray-700 dark:text-white" @if ($report->isWaiting()) wire:poll.10s @endif>
    @include('livewire.buyer-voice.head', ['decisions' => count($asks) + array_sum(array_map(fn (array $item): int => count($item['outdated']), $outdated))])

    @foreach ($outdated as $item)
        @foreach ($item['outdated'] as $code)
            <section class="{{ $box }}" wire:key="outdated-{{ $item['key'] }}-{{ $code }}">
                <p class="font-medium">{{ __('buyer_voice.panel.outdated', ['field' => implode(', ', $item['facts'])]) }}</p>
                @if (count($report->languages) > 1)
                    <p class="{{ $muted }}">{{ \Illuminate\Support\Facades\Lang::has('ai.language.'.$code) ? __('ai.language.'.$code) : mb_strtoupper($code) }}</p>
                @endif
                <p class="pt-1"><strong>{{ $item['question'][$code] ?? $in($item['question']) }}</strong></p>
                <p>{{ __('buyer_voice.panel.yours') }} {{ $item['answer'][$code] }}</p>
                @isset($item['automatic'][$code])
                    <p>{{ __('buyer_voice.panel.by_fact') }} {{ $item['automatic'][$code] }}</p>
                @endisset
                <div class="flex flex-wrap gap-2 pt-2">
                    @isset($item['automatic'][$code])
                        <x-filament::button size="sm" wire:click="followFact('{{ $item['key'] }}', '{{ $code }}')">{{ __('buyer_voice.panel.take_fact') }}</x-filament::button>
                    @endisset
                    <x-filament::button size="sm" color="gray" wire:click="keepAnswer('{{ $item['key'] }}', '{{ $code }}')">{{ __('buyer_voice.panel.keep_yours') }}</x-filament::button>
                </div>
            </section>
        @endforeach
    @endforeach
    @foreach ($asks as $item)
        <section class="{{ $box }}" wire:key="asks-{{ $item['key'] }}">
            <p><strong>{{ $in($item['question']) }}</strong> {{ $in($item['answer']) }}</p>
            <p class="{{ $muted }}">{{ $item['topic'] === null
                ? __('buyer_voice.panel.resembles', ['question' => $in($item['resembles'])])
                : __('buyer_voice.panel.asks_answer', ['topic' => Str::lcfirst(BuyerVoiceDecisions::topicLabel($item['topic'])), 'fields' => implode(', ', $item['facts'])]) }}</p>
            <div class="flex flex-wrap gap-2 pt-2">
                <x-filament::button size="sm" color="gray" wire:click="decide('{{ $item['key'] }}', true)">{{ __('buyer_voice.panel.show') }}</x-filament::button>
                <x-filament::button size="sm" color="gray" wire:click="decide('{{ $item['key'] }}', false)">{{ __('buyer_voice.panel.hide') }}</x-filament::button>
            </div>
        </section>
    @endforeach

    @if ($shown === [])
        <p class="{{ $muted }}">{{ __($missing === [] ? 'buyer_voice.panel.no_questions' : 'buyer_voice.panel.no_answers') }}</p>
    @else
        <div x-data="{ all: false }">
            <ul class="divide-y divide-gray-200 rounded-lg border border-gray-200 dark:divide-gray-700 dark:border-gray-700" x-sortable x-on:end.stop="$wire.reorder($event.target.sortable.toArray())">
                @foreach ($shown as $item)
                    @php $isOpen = $open === $item['key']; @endphp
                    <li x-sortable-item="{{ $item['key'] }}" wire:key="question-{{ $item['key'] }}" @if ($loop->index >= 6) x-show="all" x-cloak @endif class="bg-white px-2 dark:bg-gray-900">
                        <div class="flex items-center gap-1">
                            <button type="button" x-sortable-handle class="flex h-9 w-6 shrink-0 cursor-grab items-center justify-center" title="{{ __('buyer_voice.panel.move') }}"
                                wire:keydown.arrow-up.prevent="move('{{ $item['key'] }}', -1)" wire:keydown.arrow-down.prevent="move('{{ $item['key'] }}', 1)">
                                <x-filament::icon icon="heroicon-m-bars-2" class="h-4 w-4 text-gray-400" />
                            </button>
                            <button type="button" wire:click="toggle('{{ $item['key'] }}')" aria-expanded="{{ $isOpen ? 'true' : 'false' }}" class="flex min-h-10 min-w-0 flex-1 items-center gap-2 py-2 text-left">
                                <span class="min-w-0 flex-1">
                                    <span class="block font-medium">{{ $in($item['question']) }}</span>
                                    @if (! $isOpen)
                                        <span class="block truncate {{ $muted }}">{{ filled($item['answer'][$language] ?? null) ? $item['answer'][$language] : __('buyer_voice.not_translated') }}</span>
                                    @endif
                                </span>
                                <x-filament::icon :icon="$isOpen ? 'heroicon-m-chevron-up' : 'heroicon-m-chevron-down'" class="h-4 w-4 shrink-0 text-gray-400" />
                            </button>
                            <x-filament::icon-button icon="heroicon-m-pencil-square" color="gray" size="sm" :label="__('buyer_voice.panel.change')" wire:click="edit('{{ $item['key'] }}')" />
                            <x-filament::icon-button icon="heroicon-m-x-mark" color="gray" size="sm" :label="__('buyer_voice.panel.hide')" wire:click="decide('{{ $item['key'] }}', false)" />
                        </div>
                        @if ($isOpen)
                            <div class="pb-3 pl-7 pr-2">
                                @if ($editing === $item['key'])
                                    @include('livewire.buyer-voice.question-form')
                                @else
                                    <p>{{ filled($item['answer'][$language] ?? null) ? $item['answer'][$language] : __('buyer_voice.not_translated') }}</p>
                                    <p class="pt-1 {{ $muted }}">
                                        {{ match (true) {
                                            $item['is_own'] => __('buyer_voice.panel.by_staff'),
                                            in_array($language, $item['written'], true) => __('buyer_voice.panel.answer_edited'),
                                            $item['source'] === BuyerVoiceSource::Experience => __('buyer_voice.panel.answer_said'),
                                            default => __('buyer_voice.panel.answer_follows', ['field' => implode(', ', $item['facts'])]),
                                        } }}
                                        @if (in_array($language, $item['written'], true) && isset($item['automatic'][$language]))
                                            <button type="button" class="{{ $link }}" wire:click="followFact('{{ $item['key'] }}', '{{ $language }}')">{{ __('buyer_voice.panel.back_text') }}</button>
                                        @elseif (! $item['is_edited'])
                                            <button type="button" class="{{ $link }}" wire:click="reportError('{{ $item['key'] }}')" title="{{ __('buyer_voice.panel.error_hint') }}">{{ __('buyer_voice.panel.error') }}</button>
                                        @endif
                                    </p>
                                @endif
                            </div>
                        @endif
                    </li>
                @endforeach
            </ul>
            @if (count($shown) > 6)
                <button type="button" x-show="! all" x-on:click="all = true" class="pt-2 {{ $link }}">{{ __('buyer_voice.panel.all', ['count' => count($shown)]) }}</button>
            @endif
        </div>
    @endif

    @if ($editing === 'new')
        <div class="rounded-lg border border-gray-200 px-3 dark:border-gray-700">@include('livewire.buyer-voice.question-form')</div>
    @else
        <div><x-filament::button size="sm" color="gray" icon="heroicon-m-plus" wire:click="edit('new')">{{ __('buyer_voice.panel.add') }}</x-filament::button></div>
    @endif

    @if ($missing !== [])
        <details>
            <summary class="cursor-pointer {{ $muted }}">{{ __('buyer_voice.panel.others', ['count' => count($missing)]) }}</summary>
            <ul class="divide-y divide-gray-100 pt-1 dark:divide-gray-800">
                @foreach ($missing as $item)
                    @php $codes = array_diff(array_intersect($item['empty'], array_keys($inputs)), $asked); @endphp
                    <li class="flex flex-col gap-2 py-3" wire:key="missing-{{ $item['key'] }}">
                        <div class="flex items-start justify-between gap-3">
                            <span class="font-medium">{{ $in($item['question']) }}</span>
                            <x-filament::icon-button icon="heroicon-m-x-mark" color="gray" size="sm" :label="__('buyer_voice.panel.hide')" wire:click="decide('{{ $item['key'] }}', false)" />
                        </div>
                        @foreach ($codes as $code)
                            @php $asked[] = $code; @endphp
                            @include('livewire.buyer-voice.fact-input', ['definition' => $inputs[$code]])
                        @endforeach
                        @if ($editing === $item['key'])
                            @include('livewire.buyer-voice.question-form')
                        @elseif ($codes === [])
                            <p class="{{ $muted }}">
                                {{ $questions->reason($item) }}
                                <button type="button" class="{{ $link }}" wire:click="edit('{{ $item['key'] }}')">{{ __('buyer_voice.panel.write_answer') }}</button>
                            </p>
                        @endif
                    </li>
                @endforeach
            </ul>
        </details>
    @endif
    @if ($hidden !== [])
        <details>
            <summary class="cursor-pointer {{ $muted }}">{{ __('buyer_voice.panel.hidden', ['count' => count($hidden)]) }}</summary>
            <ul class="flex flex-col gap-1 pt-2">
                @foreach ($hidden as $item)
                    <li class="flex flex-wrap items-center gap-x-3" wire:key="hidden-{{ $item['key'] }}">
                        <span>{{ $in($item['question']) }}</span>
                        <button type="button" class="{{ $link }}" wire:click="{{ $item['is_decided'] ? 'forget' : 'decide' }}('{{ $item['key'] }}'{{ $item['is_decided'] ? '' : ', true' }})">{{ __('buyer_voice.panel.back') }}</button>
                        @if ($item['is_own'])
                            <button type="button" class="font-medium text-danger-600 hover:underline dark:text-danger-400" wire:click="delete('{{ $item['key'] }}')" wire:confirm="{{ __('buyer_voice.panel.delete_confirm') }}">{{ __('buyer_voice.panel.delete') }}</button>
                        @endif
                    </li>
                @endforeach
            </ul>
        </details>
    @endif
</div>
