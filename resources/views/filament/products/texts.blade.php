@use('App\Enums\ContentRule')
@use('App\Enums\TextProposalState')
@php
    /** @var \App\Services\Ai\Texts\ProductTextReport $report */
    /** @var ?\App\Filament\Resources\ProductResource\Pages\EditProduct $page */
    $tab = 'rounded-md px-2.5 py-1 text-xs font-medium';
    $colors = ['ai_accepted' => 'info', 'manual' => 'success'];
@endphp
<div
    class="space-y-4 text-sm text-gray-700 dark:text-gray-200"
    x-data="{ language: @js($report->languages[0]), channel: '' }"
    @if ($report->isWriting) wire:poll.10s @endif
>
    @if ($report->isWriting)
        <div class="rounded-lg border border-gray-200 bg-gray-50 p-3 dark:border-gray-700 dark:bg-gray-900" role="status">{{ __('ai.texts.card.writing') }}</div>
    @endif

    <div class="flex flex-wrap items-center gap-x-6 gap-y-2">
        <div class="flex flex-wrap gap-1" role="group" aria-label="{{ __('ai.texts.review.language') }}">
            @foreach ($report->languages as $language)
                <button
                    type="button"
                    class="{{ $tab }}"
                    x-on:click="language = @js($language)"
                    x-bind:aria-pressed="language === @js($language)"
                    x-bind:class="language === @js($language) ? 'bg-primary-600 text-white' : 'bg-gray-100 text-gray-700 dark:bg-gray-800 dark:text-gray-200'"
                >{{ __('ai.language.' . $language) }}@if ($report->waits(null, $language))<span class="ms-1" title="{{ __('ai.texts.states.proposed') }}">•</span>@endif</button>
            @endforeach
        </div>
        @if (count($report->channels) > 1)
            <div class="flex flex-wrap gap-1" role="group" aria-label="{{ __('ai.texts.launch.channel') }}">
                @foreach ($report->channels as $channel => $name)
                    <button
                        type="button"
                        class="{{ $tab }}"
                        x-on:click="channel = @js((string) $channel)"
                        x-bind:aria-pressed="channel === @js((string) $channel)"
                        x-bind:class="channel === @js((string) $channel) ? 'bg-gray-700 text-white dark:bg-gray-200 dark:text-gray-900' : 'bg-gray-100 text-gray-700 dark:bg-gray-800 dark:text-gray-200'"
                    >{{ $name }}@if ($report->waits((string) $channel))<span class="ms-1" title="{{ __('ai.texts.states.proposed') }}">•</span>@endif</button>
                @endforeach
            </div>
        @endif
    </div>

    @foreach ($report->texts as $channel => $byLanguage)
        @foreach ($byLanguage as $language => $texts)
            <div class="divide-y divide-gray-200 rounded-lg border border-gray-200 dark:divide-gray-700 dark:border-gray-700" x-show="language === @js($language) && channel === @js((string) $channel)" x-cloak>
                @foreach ($texts as $code => $item)
                    @php
                        $rule = ContentRule::from($code);
                        $where = ['field' => $code, 'locale' => $language, 'channel' => (string) $channel];
                        $proposal = $item['proposal'];
                        $isOffered = $proposal?->state === TextProposalState::Proposed;
                    @endphp
                    <div class="space-y-2 p-3" wire:key="text-{{ $channel }}-{{ $language }}-{{ $code }}">
                        <div class="flex flex-wrap items-center gap-2">
                            <span class="font-medium">{{ $rule->label() }}</span>
                            <x-filament::badge size="sm" :color="$item['text'] === null ? 'gray' : ($colors[$item['origin']] ?? 'gray')">
                                {{ $item['text'] === null ? __($channel === '' ? 'ai.texts.origin.none' : 'ai.texts.origin.common') : __('ai.texts.origin.' . ($item['origin'] ?? 'legacy_backfill')) }}
                            </x-filament::badge>
                            @if ($item['text'] !== null && $rule !== ContentRule::Description)
                                <span class="text-xs text-gray-500 dark:text-gray-400">{{ __('ai.texts.card.length', ['count' => mb_strlen($item['text'])]) }}</span>
                            @endif
                            @if ($page !== null)
                                <span class="ms-auto flex items-center gap-3">
                                    @if ($item['accepted'] !== null)
                                        {{ ($page->undoTextAction)(['proposal' => $item['accepted']->id]) }}
                                    @endif
                                    @if (($edit = ($page->editTextAction)($where))->isVisible())
                                        {{ $edit }}
                                    @endif
                                </span>
                            @endif
                        </div>
                        @if ($item['text'] !== null)
                            <div class="prose prose-sm max-h-40 max-w-none overflow-y-auto dark:prose-invert">{{ $rule === ContentRule::Description ? str($item['text'])->sanitizeHtml()->toHtmlString() : $item['text'] }}</div>
                        @endif
                        @if ($isOffered)
                            <div class="space-y-2 rounded-lg border border-primary-300 bg-primary-50 p-3 dark:border-primary-700 dark:bg-gray-900">
                                <p class="font-medium">{{ __($proposal->before === null ? 'ai.texts.card.offered' : 'ai.texts.card.offered_instead') }}</p>
                                <div class="prose prose-sm max-w-none dark:prose-invert">{{ $rule === ContentRule::Description ? str($proposal->text)->sanitizeHtml()->toHtmlString() : $proposal->text }}</div>
                                @if ($item['obstacle'] !== null)
                                    <p class="text-warning-700 dark:text-warning-400">{{ __('ai.texts.reasons.' . $item['obstacle']) }}</p>
                                @elseif ($proposal->reason !== null)
                                    <p class="text-warning-700 dark:text-warning-400">{{ __('ai.texts.reasons.' . $proposal->reason) }}</p>
                                @endif
                                @if ($page !== null)
                                    <div class="flex gap-2">
                                        @if ($item['obstacle'] === null)
                                            {{ ($page->acceptTextAction)(['proposal' => $proposal->id, 'replaces' => $proposal->before !== null]) }}
                                        @endif
                                        {{ ($page->declineTextAction)(['proposal' => $proposal->id, 'replaces' => $proposal->before !== null]) }}
                                    </div>
                                @endif
                            </div>
                        @elseif ($proposal !== null)
                            <p class="text-warning-700 dark:text-warning-400">{{ __('ai.texts.card.left_out', ['reason' => __('ai.texts.reasons.' . $proposal->reason)]) }}</p>
                        @endif
                    </div>
                @endforeach
            </div>
        @endforeach
    @endforeach

    <div class="rounded-lg border border-gray-200 p-3 dark:border-gray-700">
        <div class="mb-2 flex flex-wrap items-center gap-2">
            <span class="font-medium">{{ __('ai.texts.card.rules') }}</span>
            @if ($page !== null)
                <span class="ms-auto">{{ $page->textRulesAction }}</span>
            @endif
        </div>
        <ul class="flex flex-wrap gap-2">
            @foreach (ContentRule::cases() as $rule)
                @php $state = $report->rules[$rule->value] ?? null; @endphp
                @continue($rule->isReady() && $state === null)
                <li @class([
                    'rounded-md border px-2 py-1 text-xs',
                    'border-success-300 bg-success-50 text-success-800 dark:border-success-700 dark:bg-gray-900 dark:text-success-400' => $state?->isOn,
                    'border-gray-300 text-gray-700 dark:border-gray-600 dark:text-gray-300' => $state !== null && ! $state->isOn,
                    'border-dashed border-gray-300 bg-gray-50 text-gray-400 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-500' => $state === null,
                ])>
                    <span class="font-medium">{{ $rule->label() }}</span>
                    @if ($state === null)
                        · {{ __('ai.texts.soon') }}
                    @else
                        · {{ mb_strtolower(__('ai.texts.set_state.' . ($state->isOn ? 'on' : 'off'))) }} · {{ $state->source() }}
                    @endif
                </li>
            @endforeach
        </ul>
    </div>

    <details class="rounded-lg border border-gray-200 p-3 dark:border-gray-700">
        <summary class="cursor-pointer font-medium">{{ __('ai.texts.card.facts', ['count' => count($report->facts)]) }}</summary>
        @if (count($report->facts) < \App\Services\Ai\Texts\ProductTextWriter::MIN_FACTS)
            <p class="mt-2 text-warning-700 dark:text-warning-400">{{ __('ai.texts.card.few_facts', ['min' => \App\Services\Ai\Texts\ProductTextWriter::MIN_FACTS]) }}</p>
        @endif
        <dl class="mt-2 grid gap-x-4 gap-y-1 sm:grid-cols-2">
            @foreach ($report->facts as $fact)
                <div class="flex gap-2"><dt class="text-gray-500 dark:text-gray-400">{{ $fact['name'] }}:</dt><dd>{{ $fact['value'] }}</dd></div>
            @endforeach
        </dl>
    </details>
</div>
