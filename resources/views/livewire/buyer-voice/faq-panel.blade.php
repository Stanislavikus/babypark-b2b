@use('App\Enums\BuyerVoiceStatus')
@php
    $questions = $report->questions;
    $link = 'font-medium text-primary-600 hover:underline dark:text-primary-400';
    $box = 'rounded-xl border border-warning-300 bg-warning-50 p-4 dark:border-warning-800 dark:bg-warning-950';
    $in = fn (array $texts): string => $texts[$language] ?? (string) (reset($texts) ?: '');
    $missing = $questions?->having(BuyerVoiceStatus::Missing) ?? [];
    $fillable = array_filter($missing, fn (array $item): bool => array_intersect($item['empty'], array_keys($inputs)) !== []);
    $others = array_diff_key($missing, $fillable);
    $shown = $questions?->having(BuyerVoiceStatus::Shown) ?? [];
    $hidden = $questions?->having(BuyerVoiceStatus::Hidden) ?? [];
    $asked = [];
@endphp
<div class="flex flex-col gap-5 text-sm text-gray-950 dark:text-white">
    @include('livewire.buyer-voice.languages')

    @foreach ($questions?->having(BuyerVoiceStatus::Asks) ?? [] as $item)
        <section class="{{ $box }} flex flex-col gap-2.5" wire:key="asks-{{ $item['key'] }}">
            <h3 class="font-semibold">{{ __('buyer_voice.panel.asks', ['topic' => \App\Services\Ai\BuyerVoice\BuyerVoiceDecisions::topicLabel($item['topic'])]) }}</h3>
            <p><strong>{{ $in($item['question']) }}</strong> {{ $in($item['answer']) }}</p>
            <p class="text-gray-600 dark:text-gray-400">{{ __('buyer_voice.answer_from', ['fields' => implode(', ', $item['facts'])]) }}</p>
            <div class="flex flex-wrap gap-2">
                <x-filament::button size="sm" color="gray" wire:click="decide('{{ $item['key'] }}', true)">{{ __('buyer_voice.panel.show') }}</x-filament::button>
                <x-filament::button size="sm" color="gray" wire:click="decide('{{ $item['key'] }}', false)">{{ __('buyer_voice.panel.hide') }}</x-filament::button>
                <x-filament::button size="sm" color="gray" wire:click="hideTopic({{ \Illuminate\Support\Js::from($item['topic']) }})" :tooltip="__('buyer_voice.panel.never_hint')">{{ __('buyer_voice.topics.never') }}</x-filament::button>
            </div>
        </section>
    @endforeach

    @foreach ($fillable as $item)
        <section class="{{ $box }} flex flex-col gap-2.5" wire:key="missing-{{ $item['key'] }}">
            <h3 class="font-semibold">{{ __('ai.questions.status.missing') }}</h3>
            <p class="text-base">{{ $in($item['question']) }}</p>
            @foreach (array_intersect($item['empty'], array_keys($inputs)) as $code)
                @unless (in_array($code, $asked, true))
                    @php $asked[] = $code; @endphp
                    @include('livewire.buyer-voice.fact-input', ['definition' => $inputs[$code]])
                @endunless
            @endforeach
            <p class="text-gray-600 dark:text-gray-400">{{ __('buyer_voice.panel.fact_hint') }}</p>
            <div><button type="button" class="{{ $link }}" wire:click="decide('{{ $item['key'] }}', false)">{{ __('buyer_voice.panel.do_not_ask') }}</button></div>
        </section>
    @endforeach

    <section>
        <div class="flex flex-wrap items-center justify-between gap-2 pb-2">
            <h3 class="text-base font-semibold">{{ __('ai.questions.status.shown') }}</h3>
            <x-filament::button size="sm" color="gray" wire:click="edit('new')">{{ __('buyer_voice.panel.add') }}</x-filament::button>
        </div>
        @if ($editing === 'new')
            @include('livewire.buyer-voice.question-form')
        @endif
        @forelse ($shown as $item)
            <div class="border-t border-gray-100 py-1.5 dark:border-gray-800" wire:key="question-{{ $item['key'] }}">
                <button type="button" wire:click="toggle('{{ $item['key'] }}')" aria-expanded="{{ $open === $item['key'] ? 'true' : 'false' }}" class="flex min-h-11 w-full items-center justify-between gap-3 text-left text-base font-medium">
                    <span>{{ $in($item['question']) }}</span>
                    <x-filament::icon :icon="$open === $item['key'] ? 'heroicon-m-minus' : 'heroicon-m-plus'" class="h-5 w-5 shrink-0 text-gray-400" />
                </button>
                @if ($open === $item['key'])
                    @if ($editing === $item['key'])
                        @include('livewire.buyer-voice.question-form')
                    @else
                        <div class="flex flex-col gap-2 pb-2.5">
                            <p>{{ filled($item['answer'][$language] ?? null) ? $item['answer'][$language] : __('buyer_voice.not_translated') }}</p>
                            <p class="text-gray-600 dark:text-gray-400">
                                {{ match (true) {
                                    $item['is_own'] => __('buyer_voice.panel.by_staff'),
                                    $item['is_edited'] => __('buyer_voice.panel.answer_edited'),
                                    default => __('buyer_voice.panel.answer_follows', ['field' => implode(', ', $item['facts'])]),
                                } }}
                            </p>
                            <div class="flex flex-wrap gap-4">
                                <button type="button" class="{{ $link }}" wire:click="edit('{{ $item['key'] }}')">{{ __('buyer_voice.panel.change') }}</button>
                                <button type="button" class="{{ $link }}" wire:click="decide('{{ $item['key'] }}', false)">{{ __($item['is_own'] ? 'buyer_voice.panel.delete' : 'buyer_voice.panel.hide') }}</button>
                                @unless ($item['is_edited'])
                                    <button type="button" class="{{ $link }}" wire:click="reportError('{{ $item['key'] }}')" title="{{ __('buyer_voice.panel.error_hint') }}">{{ __('buyer_voice.panel.error') }}</button>
                                @endunless
                                @unless ($loop->first)
                                    <button type="button" class="{{ $link }}" wire:click="move('{{ $item['key'] }}', -1)">{{ __('buyer_voice.panel.up') }}</button>
                                @endunless
                                @unless ($loop->last)
                                    <button type="button" class="{{ $link }}" wire:click="move('{{ $item['key'] }}', 1)">{{ __('buyer_voice.panel.down') }}</button>
                                @endunless
                            </div>
                        </div>
                    @endif
                @endif
            </div>
        @empty
            <p class="border-t border-gray-100 py-3 text-gray-600 dark:border-gray-800 dark:text-gray-400">{{ __('buyer_voice.panel.no_answers') }}</p>
        @endforelse
    </section>

    @if ($others !== [])
        <details>
            <summary class="cursor-pointer font-semibold">{{ __('buyer_voice.panel.others', ['count' => count($others)]) }}</summary>
            <ul>
                @foreach ($others as $item)
                    <li class="flex items-start justify-between gap-3 border-t border-gray-100 py-2 first:border-0 dark:border-gray-800" wire:key="other-{{ $item['key'] }}">
                        <span>{{ $in($item['question']) }}<span class="block text-gray-600 dark:text-gray-400">{{ $item['missing'] }}</span></span>
                        <button type="button" class="shrink-0 {{ $link }}" wire:click="decide('{{ $item['key'] }}', false)">{{ __($item['is_own'] ? 'buyer_voice.panel.delete' : 'buyer_voice.panel.do_not_ask') }}</button>
                    </li>
                @endforeach
            </ul>
        </details>
    @endif
    @if ($hidden !== [])
        <details>
            <summary class="cursor-pointer font-semibold">{{ __('buyer_voice.panel.hidden', ['count' => count($hidden)]) }}</summary>
            <ul>
                @foreach ($hidden as $item)
                    <li class="flex items-start justify-between gap-3 border-t border-gray-100 py-2 first:border-0 dark:border-gray-800" wire:key="hidden-{{ $item['key'] }}">
                        <span>{{ $in($item['question']) }}</span>
                        <button type="button" class="shrink-0 {{ $link }}" wire:click="forget('{{ $item['key'] }}')">{{ __('buyer_voice.panel.back') }}</button>
                    </li>
                @endforeach
            </ul>
        </details>
    @endif
    @include('livewire.buyer-voice.footer')
</div>
