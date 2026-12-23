@use('App\Enums\AiNameBlock')
@use('App\Enums\AiProcessVersionStatus')
@use('App\Services\Ai\Names\NameSettings')
@use('Illuminate\Support\Js')
<x-filament-panels::page>
    @php
        $levels = $this->levels();
        $isPlatform = $this->levelWorkspace() === null;
        $activeVersion = $this->version(AiProcessVersionStatus::Active);
        $draft = $this->version(AiProcessVersionStatus::Draft);
        $changes = $this->changes();
        $activeName = $activeVersion === null
            ? ($isPlatform ? __('ai.keywords.built_in') : __('ai.keywords.level_platform'))
            : __('ai.keywords.version', ['number' => $activeVersion->version]);
        $settings = $this->edited();
        $primary = $this->primaryLanguage();
        $languages = NameSettings::languages();
        $cell = 'px-3 py-2 text-left align-top text-sm';
        $muted = 'text-sm text-gray-600 dark:text-gray-400';
        $row = 'border-t border-gray-200 dark:border-gray-700';
    @endphp

    @include('filament.pages.ai.partials.process-status', ['note' => __('ai.names.preview')])

    <x-filament::tabs>
        @foreach (['settings', 'dictionary', 'products', 'versions'] as $name)
            <x-filament::tabs.item :active="$tab === $name" wire:click="$set('tab', '{{ $name }}')">
                {{ __('ai.names.tabs.' . $name) }}
            </x-filament::tabs.item>
        @endforeach
    </x-filament::tabs>

    @if ($tab === 'dictionary')
        @foreach (['types', 'colors'] as $dictionary)
            <x-filament::section :heading="__('ai.names.fields.' . $dictionary)" :description="__('ai.names.hints.' . $dictionary)">
                <x-slot name="afterHeader">
                    <x-filament::button color="gray" size="sm" icon="heroicon-m-plus" wire:click="addWord('{{ $dictionary }}')">
                        {{ __('ai.names.add_word') }}
                    </x-filament::button>
                </x-slot>
                <div class="overflow-x-auto">
                    <table class="w-full">
                        <thead>
                            <tr>
                                @foreach ($languages as $locale)
                                    <th class="{{ $cell }} min-w-40 font-medium">{{ __('ai.language.' . $locale) }}</th>
                                    @if ($dictionary === 'types' && in_array($locale, NameSettings::AGREEING, true))
                                        <th class="{{ $cell }} min-w-28 font-medium">{{ __('ai.names.gender') }}</th>
                                    @endif
                                @endforeach
                                <th class="{{ $cell }} min-w-40 font-medium">{{ __('ai.names.also') }}</th>
                                <th class="{{ $cell }}"></th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($data[$dictionary] ?? [] as $index => $word)
                                @php $path = 'data.' . $dictionary . '.' . $index; @endphp
                                <tr class="{{ $row }}" wire:key="{{ $dictionary }}-{{ $word['id'] }}">
                                    @foreach ($languages as $locale)
                                        <td class="p-1">
                                            <x-filament::input.wrapper>
                                                <x-filament::input type="text" maxlength="120" wire:model.blur="{{ $path }}.words.{{ $locale }}" :aria-label="__('ai.language.' . $locale)" />
                                            </x-filament::input.wrapper>
                                        </td>
                                        @if ($dictionary === 'types' && in_array($locale, NameSettings::AGREEING, true))
                                            <td class="p-1">
                                                <x-filament::input.wrapper>
                                                    <x-filament::input.select wire:model.live="{{ $path }}.gender.{{ $locale }}" :aria-label="__('ai.names.gender')">
                                                        @foreach (NameSettings::FORMS as $form)
                                                            <option value="{{ $form }}">{{ __('ai.names.genders.' . $form) }}</option>
                                                        @endforeach
                                                    </x-filament::input.select>
                                                </x-filament::input.wrapper>
                                            </td>
                                        @endif
                                    @endforeach
                                    <td class="p-1">
                                        <x-filament::input.wrapper>
                                            <x-filament::input type="text" maxlength="120" wire:model.blur="{{ $path }}.also" :aria-label="__('ai.names.also')" />
                                        </x-filament::input.wrapper>
                                    </td>
                                    <td class="p-1">
                                        <x-filament::icon-button icon="heroicon-m-trash" color="gray" :label="__('ai.names.remove')" wire:click="removeWord('{{ $dictionary }}', {{ Js::from($word['id']) }})" />
                                    </td>
                                </tr>
                            @empty
                                <tr class="{{ $row }}"><td class="{{ $cell }}" colspan="8">{{ __('ai.names.no_words') }}</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </x-filament::section>
        @endforeach
    @elseif ($tab === 'products')
        @php
            $results = $this->results(static::CHECKED);
            $counts = array_count_values(array_map(static::state(...), $results));
            $shown = array_filter($results, fn ($result): bool => ! in_array($filter, ['ready', 'check', 'missing'], true) || static::state($result) === $filter);
            $unknown = static::unknownTypes($results);
        @endphp
        @if ($isPlatform)
            <x-filament::section>{{ __('ai.names.only_shop') }}</x-filament::section>
        @else
            <div class="flex flex-wrap items-center gap-2">
                @foreach (static::FILTERS as $name)
                    <x-filament::button size="sm" :color="$filter === $name ? 'primary' : 'gray'" wire:click="$set('filter', '{{ $name }}')">
                        {{ __('ai.names.states.' . $name) }}: {{ $name === 'all' ? count($results) : ($counts[$name] ?? 0) }}
                    </x-filament::button>
                @endforeach
                @if ($this->shopTotal() > count($results))
                    <span class="{{ $muted }}">{{ __('ai.names.checked', ['count' => count($results), 'total' => $this->shopTotal()]) }}</span>
                @endif
            </div>

            @if ($unknown !== [])
                <x-filament::section :heading="__('ai.names.unknown.title')" :description="__('ai.names.unknown.hint')">
                    <div class="flex flex-wrap gap-2">
                        @foreach ($unknown as $word => $count)
                            <x-filament::button color="gray" size="sm" icon="heroicon-m-plus" wire:click="addWord('types', {{ Js::from((string) $word) }})">
                                {{ $word }} ({{ $count }})
                            </x-filament::button>
                        @endforeach
                    </div>
                </x-filament::section>
            @endif

            <x-filament::section>
                <div class="overflow-x-auto">
                    <table class="w-full">
                        <thead>
                            <tr>
                                @foreach (['now', 'by_rule', 'state'] as $column)
                                    <th class="{{ $cell }} font-medium">{{ __('ai.names.columns.' . $column) }}</th>
                                @endforeach
                            </tr>
                        </thead>
                        <tbody>
                            @forelse (array_slice($shown, 0, static::SHOWN) as $result)
                                <tr class="{{ $row }}" wire:key="product-{{ $result->product->key }}">
                                    <td class="{{ $cell }}">
                                        <button type="button" class="text-left hover:underline" wire:click="showProduct({{ Js::from($result->product->key) }})">{{ $result->product->name }}</button>
                                        @if ($result->product->isManual && $settings['keep_manual'])
                                            <span class="block text-xs text-gray-600 dark:text-gray-400">{{ __('ai.names.manual') }}</span>
                                        @endif
                                    </td>
                                    <td class="{{ $cell }} font-medium">{{ $result->names[$primary] ?? '' }}</td>
                                    <td class="{{ $cell }}">
                                        @include('filament.pages.ai.partials.name-problems', ['result' => $result])
                                    </td>
                                </tr>
                            @empty
                                <tr class="{{ $row }}"><td class="{{ $cell }}" colspan="3">{{ __('ai.names.no_products') }}</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                @if (count($shown) > static::SHOWN)
                    <p class="mt-3 {{ $muted }}">{{ __('ai.names.shown', ['count' => static::SHOWN, 'total' => count($shown)]) }}</p>
                @endif
            </x-filament::section>
        @endif
    @elseif ($tab === 'versions')
        @include('filament.pages.ai.partials.process-history', ['fields' => 'ai.names.fields.'])
        @if ($changes !== [])
            <x-filament::section :heading="__('ai.keywords.compare.title')">
                <div class="overflow-x-auto">
                    <table class="w-full">
                        <thead>
                            <tr>
                                <th class="{{ $cell }} font-medium">{{ __('ai.keywords.compare.setting') }}</th>
                                <th class="{{ $cell }} font-medium">{{ $activeName }}</th>
                                <th class="{{ $cell }} font-medium">{{ __('ai.keywords.edited_settings') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($changes as $key => $change)
                                <tr class="{{ $row }}">
                                    <td class="{{ $cell }}">{{ __('ai.names.fields.' . $key) }}</td>
                                    <td class="{{ $cell }}">{{ $change['active'] }}</td>
                                    <td class="{{ $cell }} font-medium">{{ $change['edited'] }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </x-filament::section>
        @endif
    @else
        @php
            $typeId = $this->typeId();
            $orders = NameSettings::ordersFor($settings, $typeId);
            $hasOwn = $typeId !== null && isset($settings['type_blocks'][$typeId]);
            $chosen = $this->chosen();
            $checked = $this->results(static::SHOWN);
            $waiting = array_filter($checked, fn ($result): bool => $result->lacksData());
            $ordered = [$primary, ...array_diff($languages, [$primary])];
        @endphp
        <div class="grid grid-cols-1 items-start gap-6 lg:grid-cols-2">
            <div class="flex min-w-0 flex-col gap-6">
                <x-filament::section :heading="__('ai.names.rule')">
                    <div class="flex flex-col gap-5 text-sm">
                        <label class="flex flex-col gap-1 font-medium">
                            {{ __('ai.name_block.type') }}
                            <x-filament::input.wrapper>
                                <x-filament::input.select wire:model.live="type">
                                    <option value="">{{ __('ai.names.all_types') }}</option>
                                    @foreach ($this->types() as $id => $word)
                                        <option value="{{ $id }}">{{ $word }}{{ isset($settings['type_blocks'][$id]) ? ' (' . __('ai.names.own_rule') . ')' : '' }}</option>
                                    @endforeach
                                </x-filament::input.select>
                            </x-filament::input.wrapper>
                        </label>
                        @if ($hasOwn)
                            <x-filament::link tag="button" class="self-start" wire:click="useCommonOrder">{{ __('ai.names.use_common') }}</x-filament::link>
                        @elseif ($typeId !== null)
                            <p class="{{ $muted }}">{{ __('ai.names.common_applies') }}</p>
                        @endif

                        @foreach ($ordered as $locale)
                            @php
                                $order = $orders[$locale];
                                $free = array_diff(array_column(AiNameBlock::cases(), 'value'), $order);
                                $same = $order === $orders[$primary];
                            @endphp
                            <div>
                                <div class="mb-2 flex items-center gap-2">
                                    <h3 class="font-semibold">{{ __('ai.language.' . $locale) }}</h3>
                                    <x-filament::badge :color="$locale === $primary || $same ? 'gray' : 'warning'">
                                        {{ $locale === $primary ? __('ai.names.primary') : ($same ? __('ai.names.same_order') : __('ai.names.own_order')) }}
                                    </x-filament::badge>
                                </div>
                                <div class="flex flex-wrap items-center gap-2" wire:key="order-{{ $typeId }}-{{ $locale }}-{{ implode('-', $order) }}">
                                    <ul
                                        class="contents"
                                        x-data
                                        x-sortable
                                        x-on:end.stop="$wire.setOrder('{{ $locale }}', $event.target.sortable.toArray())"
                                    >
                                        @foreach ($order as $place => $block)
                                            @php
                                                $move = function (int $to) use ($order, $place): array {
                                                    $moved = $order;
                                                    $taken = array_splice($moved, $place, 1);
                                                    array_splice($moved, max(0, $to), 0, $taken);

                                                    return $moved;
                                                };
                                            @endphp
                                            <li
                                                x-sortable-item="{{ $block }}"
                                                class="flex items-center gap-1 rounded-lg border border-gray-300 bg-white py-1 pl-2 pr-1 dark:border-gray-600 dark:bg-gray-800"
                                            >
                                                <button
                                                    type="button"
                                                    x-sortable-handle
                                                    class="flex cursor-grab items-center gap-1 rounded py-1 font-medium"
                                                    title="{{ __('ai.names.move') }}"
                                                    wire:keydown.arrow-left.prevent="setOrder('{{ $locale }}', {{ Js::from($move($place - 1)) }})"
                                                    wire:keydown.arrow-right.prevent="setOrder('{{ $locale }}', {{ Js::from($move($place + 1)) }})"
                                                >
                                                    <x-filament::icon icon="heroicon-m-bars-2" class="h-4 w-4 text-gray-400" />
                                                    {{ __('ai.name_block.' . $block) }}
                                                </button>
                                                @if (count($order) > 1)
                                                    <x-filament::icon-button
                                                        icon="heroicon-m-x-mark"
                                                        color="gray"
                                                        size="xs"
                                                        :label="__('ai.names.remove_block', ['block' => __('ai.name_block.' . $block)])"
                                                        wire:click="setOrder('{{ $locale }}', {{ Js::from(array_values(array_diff($order, [$block]))) }})"
                                                    />
                                                @endif
                                            </li>
                                        @endforeach
                                    </ul>
                                    @foreach ($free as $block)
                                        <button
                                            type="button"
                                            class="rounded-lg border border-dashed border-gray-300 px-2 py-2 text-gray-600 hover:text-gray-950 dark:border-gray-600 dark:text-gray-400 dark:hover:text-white"
                                            wire:click="setOrder('{{ $locale }}', {{ Js::from([...$order, $block]) }})"
                                        >+ {{ __('ai.name_block.' . $block) }}</button>
                                    @endforeach
                                </div>
                            </div>
                        @endforeach
                        <p class="{{ $muted }}">{{ __('ai.names.rule_hint') }}</p>
                    </div>
                </x-filament::section>

                <x-filament::section :heading="__('ai.names.limits')">
                    <div class="flex flex-col gap-4 text-sm">
                        <label class="flex max-w-48 flex-col gap-1 font-medium">
                            {{ __('ai.names.fields.max_length') }}
                            <x-filament::input.wrapper>
                                <x-filament::input type="number" min="30" max="255" wire:model.blur="data.max_length" />
                            </x-filament::input.wrapper>
                        </label>
                        <fieldset>
                            <legend class="mb-2 font-medium">{{ __('ai.names.fields.required') }}</legend>
                            <div class="flex flex-wrap gap-x-5 gap-y-2">
                                @foreach (AiNameBlock::cases() as $block)
                                    <label class="flex items-center gap-2">
                                        <x-filament::input.checkbox value="{{ $block->value }}" wire:model.live="data.required" />
                                        {{ $block->label() }}
                                    </label>
                                @endforeach
                            </div>
                        </fieldset>
                        <label class="flex items-center gap-2">
                            <x-filament::input.checkbox wire:model.live="data.keep_manual" />
                            {{ __('ai.names.fields.keep_manual') }}
                        </label>
                    </div>
                </x-filament::section>
            </div>

            <div class="flex min-w-0 flex-col gap-6 lg:sticky lg:top-20">
                <x-filament::section :heading="__('ai.keywords.result.title')">
                    <div class="flex flex-col gap-4 text-sm">
                        <x-filament::input.wrapper>
                            <x-filament::input.select wire:model.live="product" :aria-label="__('ai.keywords.product')">
                                @foreach ($this->productOptions() as $group => $options)
                                    <optgroup label="{{ $group }}">
                                        @foreach ($options as $key => $name)
                                            <option value="{{ $key }}" @selected((string) $key === $chosen->product->key)>{{ $name }}</option>
                                        @endforeach
                                    </optgroup>
                                @endforeach
                            </x-filament::input.select>
                        </x-filament::input.wrapper>
                        <dl>
                            @foreach ($ordered as $locale)
                                <div class="{{ $row }} flex flex-wrap gap-x-4 gap-y-1 py-3">
                                    <dt class="w-28 {{ $muted }}">{{ __('ai.language.' . $locale) }}</dt>
                                    <dd class="min-w-48 flex-1 {{ $chosen->names[$locale] === null ? $muted : 'font-semibold' }}">
                                        {{ $chosen->names[$locale] ?? __('ai.names.not_composed') }}
                                    </dd>
                                </div>
                            @endforeach
                        </dl>
                        @include('filament.pages.ai.partials.name-problems', ['result' => $chosen])
                    </div>
                </x-filament::section>

                @unless ($isPlatform)
                    <x-filament::section :heading="__('ai.names.states.missing')">
                        <div class="flex flex-col gap-1 text-sm">
                            @forelse (array_slice($waiting, 0, 5) as $result)
                                <div class="{{ $row }} flex flex-wrap items-start justify-between gap-2 py-2">
                                    <span class="min-w-40 flex-1">{{ $result->product->name }}</span>
                                    @include('filament.pages.ai.partials.name-problems', ['result' => $result, 'short' => true])
                                </div>
                            @empty
                                <p>{{ $checked === [] ? __('ai.names.no_products') : __('ai.names.nothing_missing') }}</p>
                            @endforelse
                            <p class="mt-2 {{ $muted }}">{{ __('ai.names.waiting_hint') }}</p>
                            <x-filament::link tag="button" class="self-start" wire:click="$set('tab', 'products')">{{ __('ai.names.open_products') }}</x-filament::link>
                        </div>
                    </x-filament::section>
                @endunless
            </div>
        </div>
    @endif
</x-filament-panels::page>
