{{-- Title of a block, one state in plain words, the language and the one step that may be left. --}}
@php
    $state = $report->state($field);
    [$color, $words] = match (true) {
        $report->isWaiting() => ['gray', __('buyer_voice.card.waiting')],
        $decisions > 0 => ['warning', __('buyer_voice.card.asks', ['count' => $decisions])],
        $state === 'person' => ['info', __('buyer_voice.card.person')],
        $state === 'same' => ['success', __('buyer_voice.card.same')],
        $state === 'none' => ['gray', __('buyer_voice.card.none')],
        default => ['warning', __('buyer_voice.card.new')],
    };
@endphp
<div class="flex flex-wrap items-center gap-x-2.5 gap-y-2">
    <h3 class="text-base font-semibold">{{ __('buyer_voice.texts.'.$field->value) }}</h3>
    <x-filament::badge :color="$color">{{ $words }}</x-filament::badge>
    <div class="ml-auto flex flex-wrap items-center gap-2">
        @if (count($report->languages) > 1 && $state !== 'none')
            <x-filament::input.wrapper>
                <x-filament::input.select wire:change="choose($event.target.value)" aria-label="{{ __('buyer_voice.language') }}">
                    @foreach ($report->languages as $code)
                        <option value="{{ $code }}" @selected($language === $code)>{{ \Illuminate\Support\Facades\Lang::has('ai.language.'.$code) ? __('ai.language.'.$code) : mb_strtoupper($code) }}</option>
                    @endforeach
                </x-filament::input.select>
            </x-filament::input.wrapper>
        @endif
        @if ($state === 'new' || ($state === 'other' && $decisions === 0))
            <x-filament::button size="sm" wire:click="accept">{{ __('buyer_voice.panel.accept') }}</x-filament::button>
        @elseif ($state === 'person' && $report->prepared($field, $language) !== '')
            <x-filament::button size="sm" color="gray" wire:click="accept" wire:confirm="{{ __('buyer_voice.panel.replace_confirm') }}">{{ __('buyer_voice.panel.replace') }}</x-filament::button>
        @endif
    </div>
    @if ($field === \App\Enums\LocalizedProductField::BuyerSummary && $report->others > 0 && in_array($state, ['new', 'other', 'person'], true))
        <p class="w-full text-sm text-gray-600 dark:text-gray-400">{{ __('buyer_voice.panel.others', ['count' => $report->others]) }}</p>
    @endif
</div>
