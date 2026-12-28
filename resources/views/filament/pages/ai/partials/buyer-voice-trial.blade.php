{{-- The check of the automation and one decision for a whole topic. --}}
@use('App\Services\Ai\BuyerVoice\BuyerVoiceTrial')
@php
    $trial = $this->trial();
    $topics = $this->topics();
    $limits = [
        ['checked', $trial->checked, __('buyer_voice.trial.checked_limit', ['count' => $trial->needed()]), $trial->checked >= $trial->needed()],
        ['without_person', \Illuminate\Support\Number::format($trial->withoutPerson(), maxPrecision: 1, locale: app()->getLocale()).' %', __('buyer_voice.trial.without_person_limit', ['count' => BuyerVoiceTrial::WITHOUT_PERSON]), $trial->withoutPerson() >= BuyerVoiceTrial::WITHOUT_PERSON],
        ['errors', __('buyer_voice.trial.errors_of', ['errors' => $trial->errors, 'items' => $trial->items]), __('buyer_voice.trial.errors_limit', ['count' => BuyerVoiceTrial::ERRORS]), $trial->items > 0 && $trial->errors * 100 <= $trial->items * BuyerVoiceTrial::ERRORS],
        ['dangers', $trial->dangers, __('buyer_voice.trial.dangers_limit'), $trial->items > 0 && $trial->dangers === 0],
    ];
@endphp
<x-filament::section :heading="__('buyer_voice.trial.title')" :description="__('buyer_voice.trial.state.'.($trial->isStopped() ? 'stopped' : $trial->mode->value))">
    <dl class="flex flex-wrap gap-x-12 gap-y-4">
        @foreach ($limits as [$name, $value, $limit, $isMet])
            <div>
                <dt class="{{ $muted }}">{{ __('buyer_voice.trial.'.$name) }}</dt>
                <dd class="text-2xl font-bold">{{ $value }}</dd>
                <dd class="flex items-center gap-1 text-xs text-gray-600 dark:text-gray-400">
                    <x-filament::icon :icon="$isMet ? 'heroicon-m-check' : 'heroicon-m-minus'" class="h-4 w-4 {{ $isMet ? 'text-success-600' : 'text-gray-400' }}" />
                    {{ $limit }}
                </dd>
            </div>
        @endforeach
    </dl>
    <div class="flex flex-wrap items-center gap-3 pt-4">
        @if ($trial->mode->value !== 'auto')
            {{ $this->startAutomationAction }}
        @endif
        {{ $this->checkNextAction }}
        <span class="{{ $muted }}">{{ __('buyer_voice.trial.hint') }}</span>
    </div>
</x-filament::section>

@if ($topics !== [])
    <x-filament::section :heading="__('buyer_voice.topics.title')" :description="__('buyer_voice.topics.hint')">
        <div class="overflow-x-auto">
            <table class="w-full">
                <thead>
                    <tr>
                        @foreach (['topic', 'where', 'now'] as $column)
                            <th class="{{ $cell }} font-medium">{{ __('buyer_voice.topics.'.$column) }}</th>
                        @endforeach
                        <th class="{{ $cell }}"></th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($topics as $subject => $topic)
                        <tr class="{{ $row }}" wire:key="topic-{{ md5($subject) }}">
                            <td class="{{ $cell }} font-medium">{{ $topic['label'] }}</td>
                            <td class="{{ $cell }}">{{ $topic['is_hidden'] ? __('buyer_voice.topics.everywhere') : __($texts.'.topic_count', ['count' => $topic['count']]) }}</td>
                            <td class="{{ $cell }}">{{ __($topic['is_hidden'] ? 'buyer_voice.topics.hidden' : 'buyer_voice.topics.waits') }}</td>
                            <td class="{{ $cell }}">
                                <div class="flex flex-wrap justify-end gap-2">
                                    <x-filament::button color="gray" size="sm" wire:click="hideTopic({{ \Illuminate\Support\Js::from($subject) }}, {{ $topic['is_hidden'] ? 'false' : 'true' }})">
                                        {{ __($topic['is_hidden'] ? 'buyer_voice.topics.ask_again' : 'buyer_voice.topics.never') }}
                                    </x-filament::button>
                                    @unless ($topic['is_hidden'])
                                        <x-filament::button color="gray" size="sm" wire:click="show('asks')">{{ __('buyer_voice.topics.look') }}</x-filament::button>
                                    @endunless
                                </div>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </x-filament::section>
@endif
