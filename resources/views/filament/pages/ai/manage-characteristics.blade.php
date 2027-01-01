@use('App\Enums\CharacteristicState')
@use('App\Filament\Resources\ProductResource')
@use('Illuminate\Support\Js')
<x-filament-panels::page>
    @php
        $state = $this->state();
        $counts = ['products' => $state['checked'], 'proposals' => count($state['proposals']), 'questions' => count($state['questions']), 'changes' => count($state['changes'])];
        $cell = 'px-3 py-2 text-left align-top text-sm';
        $muted = 'text-sm text-gray-600 dark:text-gray-400';
        $row = 'border-t border-gray-200 dark:border-gray-700';
        // Four different things: a card a person has finished is ready, but it is no work of the platform.
        $withSet = $state['checked'] - $state['empty'];
        $measures = array_filter([
            'coverage' => [$withSet, $state['checked']], 'filled' => [$state['required_done'], $state['required']],
            'right' => [$state['agreed'], $state['judged']], 'automatic' => [$state['automatic'], $withSet],
        ], static fn (array $measure): bool => $measure[1] > 0);
    @endphp

    <div class="flex flex-wrap items-center gap-3 text-sm">
        @foreach ($measures as $name => [$done, $of])
            @php($percent = floor($done * 1000 / $of) / 10)
            <x-filament::badge :color="$percent >= 95 ? 'success' : 'warning'" :tooltip="__('characteristics_page.measures.' . $name . '_hint')">
                {{ __('characteristics_page.measures.' . $name, ['count' => $done, 'total' => $of, 'percent' => str_replace('.', ',', (string) $percent)]) }}
            </x-filament::badge>
        @endforeach
        @if (! isset($measures['right']))
            <span class="{{ $muted }}">{{ __('characteristics_page.measures.unchecked') }}</span>
        @endif
        @foreach (['unsourced', 'unsearched'] as $kind)
            @if ($state[$kind] > 0)
                <span>{{ __('characteristics_page.' . $kind, ['count' => $state[$kind]]) }}</span>
            @endif
        @endforeach
        @if ($state['total'] > $state['checked'])
            <span class="{{ $muted }}">{{ __('ai.names.checked', ['count' => $state['checked'], 'total' => $state['total']]) }}</span>
        @endif
    </div>

    <x-filament::tabs>
        @foreach (static::TABS as $name)
            <x-filament::tabs.item :active="$tab === $name" :badge="$counts[$name]" wire:click="$set('tab', '{{ $name }}')">
                {{ __('characteristics_page.tabs.' . $name) }}
            </x-filament::tabs.item>
        @endforeach
    </x-filament::tabs>

    @if ($tab === 'questions')
        <p class="{{ $muted }}">{{ __('characteristics_page.questions_hint') }}</p>
        @forelse ($state['questions'] as $code => $question)
            <x-filament::section :heading="$question['field']->label" :description="__($question['field']->required ? 'characteristics_page.required' : 'characteristics_page.optional')" wire:key="question-{{ $code }}">
                <div class="overflow-x-auto">
                    <table class="w-full">
                        <tbody>
                            @foreach (array_slice($question['rows'], 0, static::SHOWN) as $item)
                                @php($key = $item['id'] . '-' . $code)
                                <tr class="{{ $row }}" wire:key="asked-{{ $key }}">
                                    <td class="{{ $cell }}">
                                        <x-filament::link :href="ProductResource::getUrl('edit', ['record' => $item['id']])">{{ $item['name'] }}</x-filament::link>
                                        <span class="block {{ $muted }}">{{ $item['sku'] }}</span>
                                    </td>
                                    <td class="{{ $cell }}">
                                        @if ($item['now'] !== null)
                                            <span class="block">{{ __('characteristics_page.in_card', ['value' => $item['now']]) }}</span>
                                        @endif
                                        @forelse ($item['candidates'] as $candidate)
                                            <span class="block">
                                                {{ $candidate['shown'] }}
                                                @foreach ($candidate['sources'] as $source)
                                                    @if (isset($source['file']))
                                                        <span class="{{ $muted }}">{{ $source['file'] }}</span>
                                                        @continue
                                                    @endif
                                                    <x-filament::link :href="$source['url']" target="_blank" rel="noopener noreferrer" :title="$source['quote']">{{ parse_url($source['url'], PHP_URL_HOST) }}</x-filament::link>
                                                @endforeach
                                                @foreach (collect($candidate['sources'])->filter(fn (array $source): bool => $source['other_part'] ?? false)->unique('quote')->take(2) as $source)
                                                    <span class="block {{ $muted }}">{{ __('characteristics_page.other_part', ['quote' => $source['quote']]) }}</span>
                                                @endforeach
                                            </span>
                                        @empty
                                            <span class="{{ $muted }}">{{ __('characteristics_page.nobody') }}</span>
                                        @endforelse
                                    </td>
                                    <td class="{{ $cell }}">
                                        <div class="flex flex-wrap items-center gap-2">
                                            @if ($item['value'] !== null && $item['shown'] !== null)
                                                <x-filament::button size="sm" color="gray" wire:click="decide({{ $item['id'] }}, {{ Js::from($code) }}, {{ Js::from($item['value']) }})">{{ __('characteristics_page.accept', ['value' => $item['shown']]) }}</x-filament::button>
                                            @endif
                                            <x-filament::input.wrapper>
                                                @if ($question['field']->options !== [])
                                                    <x-filament::input.select wire:model="answers.{{ $key }}" :aria-label="$question['field']->label">
                                                        <option value="">{{ __('characteristics_page.choose') }}</option>
                                                        @foreach ($question['field']->options as $value => $label)
                                                            <option value="{{ $value }}">{{ $label }}</option>
                                                        @endforeach
                                                    </x-filament::input.select>
                                                @else
                                                    <x-filament::input type="text" wire:model="answers.{{ $key }}" :aria-label="$question['field']->label" :placeholder="$question['field']->unit" />
                                                @endif
                                            </x-filament::input.wrapper>
                                            <x-filament::button size="sm" wire:click="decide({{ $item['id'] }}, {{ Js::from($code) }})">{{ __('characteristics_page.save') }}</x-filament::button>
                                            <x-filament::link tag="button" color="gray" wire:click="exempt({{ $item['id'] }}, {{ Js::from($code) }})">{{ __('characteristics_page.exempt') }}</x-filament::link>
                                            <x-filament::link tag="button" color="gray" wire:click="exempt({{ $item['id'] }}, {{ Js::from($code) }}, true)">{{ __('characteristics_page.exempt_type') }}</x-filament::link>
                                        </div>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </x-filament::section>
        @empty
            <x-filament::section>{{ __('characteristics_page.no_questions') }}</x-filament::section>
        @endforelse
    @else
        <x-filament::section>
            <p class="{{ $muted }}">{{ __('characteristics_page.' . $tab . '_hint') }}</p>
            <div class="overflow-x-auto">
                <table class="w-full">
                    <tbody>
                        @forelse (array_slice($state[$tab] ?? [], 0, static::SHOWN) as $item)
                            <tr class="{{ $row }}" wire:key="{{ $tab }}-{{ $item['row'] ?? $item['id'] }}">
                                <td class="{{ $cell }}">
                                    <x-filament::link :href="ProductResource::getUrl('edit', ['record' => $item['id']])">{{ $item['name'] }}</x-filament::link>
                                    <span class="block {{ $muted }}">{{ implode(' · ', array_filter([$item['sku'], $item['category'] ?? null, $item['type'] ?? null])) }}</span>
                                </td>
                                @if ($tab === 'products')
                                    <td class="{{ $cell }}">
                                        @if ($item['is_empty'])
                                            {{ __('characteristics_page.no_fields') }}
                                        @else
                                            {{ __('characteristics_page.counts', ['required' => $item['required_done'], 'of_required' => $item['required'], 'other' => $item['other_done'], 'of_other' => $item['other']]) }}
                                            @if ($item['unsourced'] > 0)
                                                <span class="block {{ $muted }}">{{ __('characteristics_page.without_source', ['count' => $item['unsourced']]) }}</span>
                                            @endif
                                            @if ($item['missing'] !== [])
                                                <span class="block {{ $muted }}">{{ __('characteristics_page.missing', ['fields' => implode(', ', $item['missing'])]) }}</span>
                                            @endif
                                        @endif
                                    </td>
                                    <td class="{{ $cell }}">
                                        <x-filament::badge :color="$item['is_ready'] ? 'success' : ($item['is_empty'] ? 'gray' : 'warning')">
                                            {{ __('characteristics_page.status.' . ($item['is_ready'] ? 'ready' : ($item['is_empty'] ? 'empty' : ($item['is_searched'] ? 'incomplete' : 'unsearched')))) }}
                                        </x-filament::badge>
                                    </td>
                                @elseif ($tab === 'proposals')
                                    <td class="{{ $cell }}">
                                        {{ $item['field'] }}: <strong>{{ $item['shown'] }}</strong>
                                        {{-- Only what proves the value: other words of the same page are no source of it. --}}
                                        @foreach (array_filter($item['candidates'][0]['sources'] ?? [], static fn (array $source): bool => $source['verified'] ?? false) as $source)
                                            @if (isset($source['file']))
                                                <span class="{{ $muted }}">{{ $source['file'] }}</span>
                                                @continue
                                            @endif
                                            <x-filament::link :href="$source['url']" target="_blank" rel="noopener noreferrer" :title="$source['quote']">{{ parse_url($source['url'], PHP_URL_HOST) }}</x-filament::link>
                                        @endforeach
                                    </td>
                                    <td class="{{ $cell }}"><x-filament::link tag="button" wire:click="write({{ Js::from($item['row']) }})">{{ __('characteristics_page.write') }}</x-filament::link></td>
                                @else
                                    <td class="{{ $cell }}">
                                        {{ $item['field'] }}:
                                        @if ($item['state'] === CharacteristicState::NotApplicable)
                                            {{ __('characteristics_page.not_applicable') }}
                                        @else
                                            {{ $item['before'] ?? __('characteristics_page.nothing') }} → {{ $item['after'] ?? __('characteristics_page.confirmed') }}
                                        @endif
                                    </td>
                                    <td class="{{ $cell }}"><x-filament::link tag="button" wire:click="undo({{ Js::from($item['row']) }})">{{ __('characteristics_page.undo') }}</x-filament::link></td>
                                @endif
                            </tr>
                        @empty
                            <tr><td class="{{ $cell }}">{{ __('characteristics_page.nothing_here') }}</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if (count($state[$tab] ?? []) > static::SHOWN)
                <p class="mt-3 {{ $muted }}">{{ __('ai.names.shown', ['count' => static::SHOWN, 'total' => count($state[$tab])]) }}</p>
            @endif
        </x-filament::section>
    @endif
    <x-filament-actions::modals />
</x-filament-panels::page>
