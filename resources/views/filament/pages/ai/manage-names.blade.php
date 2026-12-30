@use('App\Enums\AiNameAction')
@use('App\Enums\AiNameBlock')
@use('App\Enums\AiNameScope')
@use('App\Enums\AiNameSeparator')
@use('App\Enums\AiNameWordKind')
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
        $enabled = $this->enabledLanguages();
        $picked = $this->chosenLanguages();
        $cell = 'px-3 py-2 text-left align-top text-sm';
        $muted = 'text-sm text-gray-600 dark:text-gray-400';
        $row = 'border-t border-gray-200 dark:border-gray-700';
    @endphp

    @include('filament.pages.ai.partials.process-status', ['note' => __('ai.names.preview')])

    <x-filament::tabs>
        @foreach (['settings', 'dictionary', 'products', 'translations', 'versions'] as $name)
            <x-filament::tabs.item :active="$tab === $name" wire:click="$set('tab', '{{ $name }}')">
                {{ __('ai.names.tabs.' . $name) }}
            </x-filament::tabs.item>
        @endforeach
    </x-filament::tabs>

    @if ($tab === 'dictionary')
        @php $disputed = array_filter($settings['types'], fn (array $type): bool => $type['note'] !== ''); @endphp
        @if ($disputed !== [])
            <x-filament::section collapsible :heading="__('ai.names.disputed.title', ['count' => count($disputed)])" :description="__('ai.names.disputed.hint')">
                <div class="flex flex-col text-sm">
                    @foreach ($disputed as $type)
                        <div class="{{ $row }} flex flex-wrap gap-x-6 gap-y-1 py-2">
                            <span class="min-w-64 flex-1 font-medium">{{ implode(' · ', array_filter($type['words'])) }}</span>
                            <span class="min-w-64 flex-1 {{ $muted }}">{{ $type['note'] }}</span>
                        </div>
                    @endforeach
                </div>
            </x-filament::section>
        @endif
        @php
            $shopWords = $this->shopWords();
            $typeNames = array_map(fn (array $type): string => $type['words'][$primary] ?: (array_values(array_filter($type['words']))[0] ?? $type['also']), array_column($settings['types'], null, 'id'));
        @endphp
        @if ($shopWords !== [])
            <x-filament::section collapsible :heading="__('ai.names.shop_words.title', ['count' => count($shopWords)])" :description="__('ai.names.shop_words.hint')">
                @if (array_any($shopWords, fn (array $word): bool => $word['is_sure']))
                    <x-slot name="afterHeader">
                        <x-filament::button size="sm" icon="heroicon-m-check" wire:click="acceptSureShopWords">{{ __('ai.names.shop_words.accept_sure') }}</x-filament::button>
                    </x-slot>
                @endif
                <div class="flex flex-col text-sm">
                    @foreach ($shopWords as $word)
                        <div class="{{ $row }} flex flex-wrap items-center gap-x-6 gap-y-1 py-2" wire:key="shop-word-{{ $word['kind'] }}-{{ $word['type'] }}-{{ $word['text'] }}">
                            <span class="min-w-64 flex-1">
                                <span class="font-medium">«{{ $word['kind'] === 'same' ? ($typeNames[$word['text']] ?? $word['text']) : $word['text'] }}»</span>
                                {{ __('ai.names.shop_words.is') }} <span class="font-medium">{{ $typeNames[$word['type']] ?? $word['type'] }}</span>
                                <span class="block text-xs text-gray-600 dark:text-gray-400">{{ $word['is_sure'] ? __('ai.names.shop_words.sure', ['count' => $word['products']]) : __('ai.names.shop_words.guess') }}</span>
                            </span>
                            <span class="min-w-64 flex-1 {{ $muted }}">{{ implode(' · ', $word['titles']) }}</span>
                            <x-filament::button color="gray" size="sm" icon="heroicon-m-plus" wire:click="acceptShopWord({{ Js::from($word['kind']) }}, {{ Js::from($word['type']) }}, {{ Js::from($word['text']) }})">
                                {{ __('ai.names.shop_words.accept') }}
                            </x-filament::button>
                        </div>
                    @endforeach
                </div>
            </x-filament::section>
        @endif
        @foreach (NameSettings::DICTIONARIES as $dictionary)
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
                                    <th class="{{ $cell }} min-w-56 font-medium">{{ __('ai.language.' . $locale) }}</th>
                                    @if ($dictionary === 'types' && in_array($locale, NameSettings::AGREEING, true))
                                        <th class="{{ $cell }} min-w-28 font-medium">{{ __('ai.names.gender') }}</th>
                                    @endif
                                @endforeach
                                <th class="{{ $cell }} min-w-64 font-medium">{{ __('ai.names.also') }}</th>
                                @if ($dictionary === 'types')
                                    <th class="{{ $cell }} min-w-28 font-medium">{{ __('ai.names.without_model') }}</th>
                                    @if ($this->categories() !== [])
                                        <th class="{{ $cell }} min-w-48 font-medium">{{ __('ai.names.category') }}</th>
                                    @endif
                                    <th class="{{ $cell }} min-w-64 font-medium">{{ __('ai.names.note') }}</th>
                                @elseif ($dictionary === 'values')
                                    <th class="{{ $cell }} min-w-48 font-medium">{{ __('ai.names.word_kind') }}</th>
                                    <th class="{{ $cell }} min-w-48 font-medium">{{ __('ai.names.word_field') }}</th>
                                @elseif ($dictionary === 'colors')
                                    <th class="{{ $cell }} min-w-40 font-medium">{{ __('ai.names.base') }}</th>
                                @endif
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
                                            <x-filament::input type="text" maxlength="500" wire:model.blur="{{ $path }}.also" :aria-label="__('ai.names.also')" />
                                        </x-filament::input.wrapper>
                                        @foreach ($dictionary === 'types' ? (array) ($word['same'] ?? []) : [] as $same)
                                            <span class="mt-1 inline-flex items-center gap-1 text-xs text-gray-600 dark:text-gray-400">
                                                {{ __('ai.names.shop_words.same', ['type' => $typeNames[$same] ?? $same]) }}
                                                <x-filament::icon-button icon="heroicon-m-x-mark" color="gray" size="xs" :label="__('ai.names.remove')" wire:click="removeSameType({{ Js::from($word['id']) }}, {{ Js::from($same) }})" />
                                            </span>
                                        @endforeach
                                    </td>
                                    @if ($dictionary === 'types')
                                        <td class="p-1 text-center">
                                            <x-filament::input.checkbox wire:model.live="{{ $path }}.without_model" :aria-label="__('ai.names.without_model')" />
                                        </td>
                                        @if ($this->categories() !== [])
                                            <td class="p-1">
                                                <x-filament::input.wrapper>
                                                    <x-filament::input.select wire:model.live="{{ $path }}.category" :aria-label="__('ai.names.category')">
                                                        <option value="">{{ __('ai.names.no_category') }}</option>
                                                        @foreach ($this->categories() as $id => $name)
                                                            <option value="{{ $id }}">{{ $name }}</option>
                                                        @endforeach
                                                    </x-filament::input.select>
                                                </x-filament::input.wrapper>
                                            </td>
                                        @endif
                                        <td class="p-1">
                                            <x-filament::input.wrapper>
                                                <x-filament::input type="text" maxlength="500" wire:model.blur="{{ $path }}.note" :aria-label="__('ai.names.note')" />
                                            </x-filament::input.wrapper>
                                        </td>
                                    @elseif ($dictionary === 'values')
                                        <td class="p-1">
                                            <x-filament::input.wrapper>
                                                <x-filament::input.select wire:model.live="{{ $path }}.kind" :aria-label="__('ai.names.word_kind')">
                                                    @foreach (AiNameWordKind::cases() as $kind)
                                                        <option value="{{ $kind->value }}">{{ $kind->label() }}</option>
                                                    @endforeach
                                                </x-filament::input.select>
                                            </x-filament::input.wrapper>
                                        </td>
                                        <td class="p-1">
                                            <x-filament::input.wrapper>
                                                <x-filament::input.select wire:model.live="{{ $path }}.field" :aria-label="__('ai.names.word_field')">
                                                    <option value="">{{ __('ai.names.no_field') }}</option>
                                                    @foreach ($this->fields() as $code => $label)
                                                        <option value="{{ $code }}">{{ $label }}</option>
                                                    @endforeach
                                                </x-filament::input.select>
                                            </x-filament::input.wrapper>
                                        </td>
                                    @elseif ($dictionary === 'colors')
                                        <td class="p-1">
                                            <x-filament::input.wrapper>
                                                <x-filament::input.select wire:model.live="{{ $path }}.base" :aria-label="__('ai.names.base')">
                                                    <option value="">{{ __('ai.names.base_self') }}</option>
                                                    @foreach ($settings['colors'] as $base)
                                                        @if ($base['base'] === '' && $base['id'] !== $word['id'])
                                                            <option value="{{ $base['id'] }}">{{ explode('/', $base['words'][$primary])[0] }}</option>
                                                        @endif
                                                    @endforeach
                                                </x-filament::input.select>
                                            </x-filament::input.wrapper>
                                        </td>
                                    @endif
                                    <td class="p-1">
                                        <x-filament::icon-button icon="heroicon-m-trash" color="gray" :label="__('ai.names.remove')" wire:click="removeWord('{{ $dictionary }}', {{ Js::from($word['id']) }})" />
                                    </td>
                                </tr>
                            @empty
                                <tr class="{{ $row }}"><td class="{{ $cell }}" colspan="10">{{ __('ai.names.no_words') }}</td></tr>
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
            $unknown = array_filter(['types' => static::unknownTypes($results), 'values' => static::unknownWords($results)]);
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

            @foreach ($unknown as $dictionary => $words)
                <x-filament::section collapsible :collapsed="$dictionary === 'values'" :heading="__('ai.names.unknown.' . $dictionary)" :description="__('ai.names.unknown.' . $dictionary . '_hint')">
                    <div class="flex flex-wrap gap-2">
                        @foreach ($words as $word => $count)
                            <x-filament::button color="gray" size="sm" icon="heroicon-m-plus" wire:click="addWord('{{ $dictionary }}', {{ Js::from((string) $word) }})">
                                {{ $word }} ({{ $count }})
                            </x-filament::button>
                        @endforeach
                    </div>
                </x-filament::section>
            @endforeach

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
                                        @if (filled($result->product->source) && $result->product->source !== $result->product->name)
                                            <span class="block text-xs text-gray-600 dark:text-gray-400">{{ __('ai.names.source.supplier') }}: {{ $result->product->source }}</span>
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
    @elseif ($tab === 'translations')
        @if ($isPlatform)
            <x-filament::section>{{ __('ai.names.only_shop') }}</x-filament::section>
        @else
            @php
                $results = $this->results(static::CHECKED);
                $doubtful = $this->doubtfulLanguages($results);
                $scopeNow = $this->chosenScope();
            @endphp
            <div class="grid grid-cols-1 items-start gap-6 lg:grid-cols-2">
                <x-filament::section :heading="__('ai.names.translations.choice')" :description="$selected === [] ? __('ai.names.translations.for_all', ['count' => count($results)]) : __('ai.names.translations.for_selected', ['count' => count($selected)])">
                    <div class="flex flex-col gap-5 text-sm">
                        <fieldset>
                            <legend class="mb-2 font-medium">{{ __('ai.names.translations.languages') }}</legend>
                            <div class="flex flex-wrap gap-x-5 gap-y-2">
                                @foreach ($enabled as $locale)
                                    <label class="flex items-center gap-2">
                                        <x-filament::input.checkbox value="{{ $locale }}" wire:model.live="languages" />
                                        {{ __('ai.language.' . $locale) }}
                                    </label>
                                @endforeach
                            </div>
                        </fieldset>
                        <fieldset>
                            <legend class="mb-2 font-medium">{{ __('ai.names.translations.scope') }}</legend>
                            <div class="flex flex-col gap-2">
                                @foreach (AiNameScope::cases() as $case)
                                    <label class="flex items-center gap-2">
                                        <x-filament::input.radio name="scope" value="{{ $case->value }}" wire:model.live="scope" />
                                        {{ $case->label() }}
                                    </label>
                                @endforeach
                            </div>
                        </fieldset>
                    </div>
                </x-filament::section>
                <x-filament::section :heading="__('ai.names.translations.plan')" :description="__('ai.names.translations.plan_hint')">
                    <table class="w-full">
                        <thead>
                            <tr>
                                <th class="{{ $cell }} font-medium">{{ __('ai.names.translations.language') }}</th>
                                @foreach (['ready', 'check', 'blocked', 'skipped'] as $column)
                                    <th class="{{ $cell }} font-medium">{{ __('ai.names.translations.columns.' . $column) }}</th>
                                @endforeach
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($this->plan($results) as $locale => $counts)
                                <tr class="{{ $row }}">
                                    <td class="{{ $cell }}">{{ __('ai.language.' . $locale) }}</td>
                                    @foreach ($counts as $count)
                                        <td class="{{ $cell }} tabular-nums">{{ $count }}</td>
                                    @endforeach
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </x-filament::section>
            </div>

            @if ($doubtful !== [])
                <x-filament::section collapsible :heading="__('ai.names.doubtful.title', ['count' => count($doubtful)])" :description="__('ai.names.doubtful.hint')">
                    <div class="flex flex-col text-sm">
                        @foreach (array_slice($doubtful, 0, 20) as $item)
                            <div class="{{ $row }} flex flex-wrap items-center justify-between gap-2 py-2">
                                <button type="button" class="min-w-64 flex-1 text-left hover:underline" wire:click="showProduct({{ Js::from($item['product']) }})">{{ $item['text'] }}</button>
                                <span class="{{ $muted }}">{{ __('ai.names.doubtful.looks', ['declared' => __('ai.language.' . $item['declared']), 'detected' => __('ai.language.' . $item['detected'])]) }}</span>
                            </div>
                        @endforeach
                    </div>
                </x-filament::section>
            @endif

            <x-filament::section>
                <div class="overflow-x-auto">
                    <table class="w-full">
                        <thead>
                            <tr>
                                <th class="{{ $cell }}"></th>
                                <th class="{{ $cell }} min-w-56 font-medium">{{ __('ai.names.columns.now') }}</th>
                                @foreach ($picked as $locale)
                                    <th class="{{ $cell }} min-w-56 font-medium">{{ __('ai.language.' . $locale) }}</th>
                                @endforeach
                            </tr>
                        </thead>
                        <tbody>
                            @forelse (array_slice($results, 0, static::SHOWN) as $result)
                                <tr class="{{ $row }}" wire:key="translation-{{ $result->product->key }}">
                                    <td class="{{ $cell }}">
                                        <x-filament::input.checkbox value="{{ $result->product->key }}" wire:model.live="selected" :aria-label="$result->product->name" />
                                    </td>
                                    <td class="{{ $cell }}">
                                        <button type="button" class="text-left hover:underline" wire:click="showProduct({{ Js::from($result->product->key) }})">{{ $result->product->name }}</button>
                                    </td>
                                    @foreach ($picked as $locale)
                                        <td class="{{ $cell }}">
                                            @php $action = $result->action($locale, $settings['keep_manual']); @endphp
                                            @include('filament.pages.ai.partials.name-action', ['action' => $action])
                                            <span class="mt-1 block">{{ $action === AiNameAction::Keep ? $result->product->values[$locale]->text : $result->names[$locale] }}</span>
                                        </td>
                                    @endforeach
                                </tr>
                            @empty
                                <tr class="{{ $row }}"><td class="{{ $cell }}" colspan="6">{{ __('ai.names.no_products') }}</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                @if (count($results) > static::SHOWN)
                    <p class="mt-3 {{ $muted }}">{{ __('ai.names.shown', ['count' => static::SHOWN, 'total' => count($results)]) }}</p>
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
            $checked = $this->results(static::CHECKED);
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
                                $free = array_diff([...array_column(AiNameBlock::cases(), 'value'), ...$this->shownBlocks()], $order);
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
                                                    {{ $this->blockLabel($block) }}
                                                </button>
                                                @if (count($order) > 1)
                                                    <x-filament::icon-button
                                                        icon="heroicon-m-x-mark"
                                                        color="gray"
                                                        size="xs"
                                                        :label="__('ai.names.remove_block', ['block' => $this->blockLabel($block)])"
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
                                        >+ {{ $this->blockLabel($block) }}</button>
                                    @endforeach
                                </div>
                            </div>
                        @endforeach
                        <label class="flex flex-col gap-1 font-medium">
                            {{ __('ai.names.add_field') }}
                            <x-filament::input.wrapper>
                                <x-filament::input.select x-data="" x-on:change="if ($event.target.value) $wire.addField($event.target.value); $event.target.value = ''">
                                    <option value="">{{ __('ai.names.choose_field') }}</option>
                                    @foreach ($this->fields() as $code => $label)
                                        <option value="{{ $code }}" @disabled(in_array(AiNameBlock::FIELD . $code, $this->shownBlocks(), true))>{{ $label }}</option>
                                    @endforeach
                                </x-filament::input.select>
                            </x-filament::input.wrapper>
                        </label>
                        <p class="{{ $muted }}">{{ __('ai.names.rule_hint') }}</p>
                    </div>
                </x-filament::section>

                <x-filament::section collapsible :heading="__('ai.names.look')" :description="__('ai.names.look_hint')">
                    <div class="flex flex-col text-sm">
                        @foreach ($this->shownBlocks() as $block)
                            @php $path = 'data.block_options.' . $block; @endphp
                            <div class="{{ $row }} flex flex-wrap items-center gap-x-4 gap-y-2 py-2" wire:key="look-{{ $block }}">
                                <span class="min-w-32 flex-1 font-medium">{{ $this->blockLabel($block) }}</span>
                                @if ($block !== AiNameBlock::Extra->value)
                                    <label class="flex items-center gap-2">
                                        <x-filament::input.checkbox value="{{ $block }}" wire:model.live="data.required" />
                                        {{ __('ai.names.is_required') }}
                                    </label>
                                @endif
                                <x-filament::input.wrapper class="w-44">
                                    <x-filament::input.select wire:model.live="{{ $path }}.separator" :aria-label="__('ai.names.separator')">
                                        @foreach (AiNameSeparator::cases() as $separator)
                                            <option value="{{ $separator->value }}">{{ $separator->label() }}</option>
                                        @endforeach
                                    </x-filament::input.select>
                                </x-filament::input.wrapper>
                                @if (AiNameBlock::fieldCode($block) !== null)
                                    <details class="w-full">
                                        <summary class="cursor-pointer {{ $muted }}">{{ __('ai.names.affixes') }}</summary>
                                        <div class="mt-2 grid grid-cols-1 gap-2 sm:grid-cols-2">
                                            @foreach ($ordered as $locale)
                                                @foreach (['prefix', 'suffix'] as $affix)
                                                    <label class="flex flex-col gap-1">
                                                        <span class="{{ $muted }}">{{ __('ai.language.' . $locale) }}, {{ __('ai.names.' . $affix) }}</span>
                                                        <x-filament::input.wrapper>
                                                            <x-filament::input type="text" maxlength="30" wire:model.blur="{{ $path }}.{{ $affix }}.{{ $locale }}" />
                                                        </x-filament::input.wrapper>
                                                    </label>
                                                @endforeach
                                            @endforeach
                                        </div>
                                    </details>
                                @endif
                            </div>
                        @endforeach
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
                        <label class="flex items-center gap-2">
                            <x-filament::input.checkbox wire:model.live="data.keep_manual" />
                            {{ __('ai.names.fields.keep_manual') }}
                        </label>
                        <label class="flex items-start gap-2">
                            <x-filament::input.checkbox class="mt-0.5" wire:model.live="data.trust_color_field" />
                            <span>
                                {{ __('ai.names.fields.trust_color_field') }}
                                <span class="block {{ $muted }}">{{ __('ai.names.hints.trust_color_field') }}</span>
                            </span>
                        </label>
                        @if ($this->levelWorkspace() !== null)
                            <label class="flex items-start gap-2">
                                <x-filament::input.checkbox class="mt-0.5" wire:click="togglePreparation" :checked="$settings['prepare_since'] !== ''" />
                                <span>
                                    {{ __('ai.names.fields.prepare_since') }}
                                    <span class="block {{ $muted }}">{{ __('ai.names.hints.prepare_since') }}</span>
                                </span>
                            </label>
                        @endif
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
                                    <dt class="w-32 {{ $muted }}">
                                        @if ($chosen->product->values === [] || ! in_array($locale, $enabled, true))
                                            {{ __('ai.language.' . $locale) }}
                                        @else
                                            <label class="flex items-center gap-2">
                                                <x-filament::input.checkbox value="{{ $locale }}" wire:model.live="languages" />
                                                {{ __('ai.language.' . $locale) }}
                                            </label>
                                        @endif
                                    </dt>
                                    <dd class="min-w-48 flex-1">
                                        <span class="{{ $chosen->names[$locale] === null ? $muted : 'font-semibold' }}">{{ $chosen->names[$locale] ?? __('ai.names.not_composed') }}</span>
                                        @if (isset($chosen->product->values[$locale]) && in_array($locale, $picked, true))
                                            <span class="mt-1 flex flex-wrap items-center gap-2 {{ $muted }}">
                                                @include('filament.pages.ai.partials.name-action', ['action' => $chosen->action($locale, $settings['keep_manual'])])
                                                {{ $chosen->product->values[$locale]->text }}
                                            </span>
                                        @endif
                                    </dd>
                                </div>
                            @endforeach
                        </dl>
                        @include('filament.pages.ai.partials.name-problems', ['result' => $chosen])
                        @if ($chosen->variants !== [])
                            <div>
                                <h3 class="mb-1 font-semibold">{{ __('ai.names.variants', ['count' => count($chosen->variants)]) }}</h3>
                                <p class="{{ $muted }}">{{ __('ai.names.variants_hint') }}</p>
                                @foreach (array_slice($chosen->variants, 0, 20) as $variant)
                                    <div class="{{ $row }} mt-2 flex flex-col gap-1 pt-2">
                                        @foreach ($ordered as $locale)
                                            <span class="{{ $locale === $primary ? 'font-medium' : $muted }}">{{ $variant->names[$locale] ?? __('ai.names.not_composed') }}</span>
                                        @endforeach
                                        @include('filament.pages.ai.partials.name-problems', ['result' => $variant, 'short' => true])
                                    </div>
                                @endforeach
                            </div>
                        @endif
                        <details>
                            <summary class="cursor-pointer font-medium">{{ __('ai.names.facts.title') }}</summary>
                            <dl class="mt-2">
                                @foreach ($this->facts($chosen) as $name => $value)
                                    <div class="{{ $row }} flex flex-wrap gap-x-4 gap-y-1 py-2">
                                        <dt class="w-48 {{ $muted }}">{{ __('ai.names.facts.' . $name) }}</dt>
                                        <dd class="min-w-48 flex-1">{{ $value }}</dd>
                                    </div>
                                @endforeach
                            </dl>
                        </details>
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
