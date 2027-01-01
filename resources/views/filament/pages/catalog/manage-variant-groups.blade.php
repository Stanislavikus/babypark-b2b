@use('App\Enums\AiProcessVersionStatus')
@use('App\Enums\VariantGroupRole')
@use('App\Enums\VariantGroupTrust')
@use('App\Services\Catalog\VariantGroups\GroupSettings')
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
        $proposals = $this->proposals();
        $rejected = $this->proposals(rejected: true);
        $incomplete = $this->incomplete();
        $cell = 'px-3 py-2 text-left align-top text-sm';
        $muted = 'text-sm text-gray-600 dark:text-gray-400';
        $row = 'border-t border-gray-200 dark:border-gray-700';
        $tabs = ['proposals' => count($proposals), 'rules' => null, 'incomplete' => count($incomplete), 'rejected' => count($rejected), 'versions' => null];
    @endphp

    @include('filament.pages.ai.partials.process-status', ['note' => __('variant_groups.preview')])

    <x-filament::tabs>
        @foreach ($tabs as $name => $count)
            <x-filament::tabs.item :active="$tab === $name" :badge="$isPlatform ? null : $count" wire:click="$set('tab', '{{ $name }}')">
                {{ __('variant_groups.tabs.' . $name) }}
            </x-filament::tabs.item>
        @endforeach
    </x-filament::tabs>

    @if ($tab === 'rules')
        @php
            $typeId = $this->typeId();
            $roles = GroupSettings::rolesFor($settings, $typeId);
            $hasOwn = $typeId !== null && isset($settings['type_roles'][$typeId]);
            $free = array_diff_key($this->characteristics(), array_flip(array_column($roles, 'code')));
        @endphp
        <x-filament::section :heading="__('variant_groups.rule')" :description="__('variant_groups.rule_hint')">
            <div class="flex flex-col gap-5 text-sm">
                <label class="flex max-w-xl flex-col gap-1 font-medium">
                    {{ __('variant_groups.rule_for') }}
                    <x-filament::input.wrapper>
                        <x-filament::input.select wire:model.live="type">
                            <option value="">{{ __('variant_groups.all_types') }}</option>
                            @foreach ($this->types() as $id => $label)
                                <option value="{{ $id }}">{{ $label }}{{ isset($settings['type_roles'][$id]) ? ' (' . __('ai.names.own_rule') . ')' : '' }}</option>
                            @endforeach
                        </x-filament::input.select>
                    </x-filament::input.wrapper>
                </label>
                @if ($hasOwn)
                    <x-filament::link tag="button" class="self-start" wire:click="useCommonRule">{{ __('ai.names.use_common') }}</x-filament::link>
                @elseif ($typeId !== null)
                    <p class="{{ $muted }}">{{ __('variant_groups.common_applies') }}</p>
                @endif
                @if (GroupSettings::isTooWide($roles))
                    <x-filament::badge color="warning" class="w-fit">{{ __('variant_groups.too_wide') }}</x-filament::badge>
                @endif

                <div class="grid grid-cols-1 gap-4 lg:grid-cols-2">
                    @foreach (VariantGroupRole::cases() as $role)
                        <div class="rounded-lg border border-gray-200 p-4 dark:border-gray-700" wire:key="role-{{ $typeId }}-{{ $role->value }}">
                            <h3 class="font-semibold">{{ $role->label() }}</h3>
                            <p class="mb-3 {{ $muted }}">{{ $role->hint() }}</p>
                            <div class="flex flex-wrap items-center gap-2">
                                @foreach (GroupSettings::codes($roles, $role) as $code)
                                    <span class="flex items-center gap-1 rounded-lg border border-gray-300 bg-white py-1 pl-2 pr-1 font-medium dark:border-gray-600 dark:bg-gray-800">
                                        {{ $this->name($code) }}
                                        <x-filament::icon-button
                                            icon="heroicon-m-x-mark"
                                            color="gray"
                                            size="xs"
                                            :label="__('ai.names.remove_block', ['block' => $this->name($code)])"
                                            wire:click="setRole({{ Js::from($code) }}, '')"
                                        />
                                    </span>
                                @endforeach
                            </div>
                            <div class="mt-3 max-w-xs">
                                <x-filament::input.wrapper>
                                    <x-filament::input.select
                                        x-data=""
                                        x-on:change="if ($event.target.value) $wire.setRole($event.target.value, '{{ $role->value }}'); $event.target.value = ''"
                                        :aria-label="__('variant_groups.add_to', ['role' => $role->label()])"
                                    >
                                        <option value="">{{ __('variant_groups.add') }}</option>
                                        @foreach ($free as $code => $label)
                                            <option value="{{ $code }}">{{ $label }}</option>
                                        @endforeach
                                    </x-filament::input.select>
                                </x-filament::input.wrapper>
                            </div>
                        </div>
                    @endforeach
                </div>
                <p class="{{ $muted }}">{{ __('variant_groups.rest_hint') }}</p>

                @if ($typeId !== null && ! str_starts_with($typeId, GroupSettings::CARD_TYPE))
                    <label class="flex max-w-xl flex-col gap-1 font-medium">
                        {{ __('variant_groups.fields.card_types') }}
                        <x-filament::input.wrapper>
                            <x-filament::input.select wire:model.live="data.card_types.{{ $typeId }}">
                                <option value="">{{ __('variant_groups.card_type_unset') }}</option>
                                @foreach ($this->cardTypes() as $id => $label)
                                    <option value="{{ $id }}">{{ $label }}</option>
                                @endforeach
                            </x-filament::input.select>
                        </x-filament::input.wrapper>
                        <span class="font-normal {{ $muted }}">{{ __('variant_groups.card_type_hint') }}</span>
                    </label>
                @endif
            </div>
        </x-filament::section>
        <x-filament::section :heading="__('variant_groups.sources')">
            <div class="grid grid-cols-1 gap-6 text-sm lg:grid-cols-2">
                <fieldset>
                    <legend class="mb-2 font-medium">{{ __('variant_groups.fields.trust') }}</legend>
                    <div class="flex flex-col gap-2">
                        @foreach (VariantGroupTrust::cases() as $case)
                            <label class="flex items-center gap-2">
                                <x-filament::input.radio name="trust" value="{{ $case->value }}" wire:model.live="data.trust" />
                                {{ $case->label() }}
                            </label>
                        @endforeach
                    </div>
                    <p class="mt-2 {{ $muted }}">{{ __('variant_groups.trust_hint') }}</p>
                </fieldset>
                <label class="flex flex-col gap-1 font-medium">
                    {{ __('variant_groups.fields.group_field') }}
                    <x-filament::input.wrapper>
                        <x-filament::input.select wire:model.live="data.group_field">
                            <option value="">{{ __('variant_groups.no_group_field') }}</option>
                            @foreach ($this->characteristics() as $code => $label)
                                @if (GroupSettings::fieldCode($code) !== null)
                                    <option value="{{ GroupSettings::fieldCode($code) }}">{{ $label }}</option>
                                @endif
                            @endforeach
                        </x-filament::input.select>
                    </x-filament::input.wrapper>
                    <span class="font-normal {{ $muted }}">{{ __('variant_groups.group_field_hint') }}</span>
                </label>
            </div>
        </x-filament::section>
    @elseif ($tab === 'versions')
        @include('filament.pages.ai.partials.process-history', ['fields' => 'variant_groups.fields.'])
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
                                    <td class="{{ $cell }}">{{ __('variant_groups.fields.' . $key) }}</td>
                                    <td class="{{ $cell }}">{{ $change['active'] }}</td>
                                    <td class="{{ $cell }} font-medium">{{ $change['edited'] }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </x-filament::section>
        @endif
    @elseif ($isPlatform)
        <x-filament::section>{{ __('ai.names.only_shop') }}</x-filament::section>
    @elseif ($tab === 'incomplete')
        <x-filament::section :description="__('variant_groups.incomplete_hint')" :heading="__('variant_groups.tabs.incomplete')">
            <div class="overflow-x-auto">
                <table class="w-full">
                    <thead>
                        <tr>
                            <th class="{{ $cell }} font-medium">{{ __('variant_groups.columns.product') }}</th>
                            <th class="{{ $cell }} font-medium">{{ __('variant_groups.columns.known') }}</th>
                            <th class="{{ $cell }} font-medium">{{ __('variant_groups.columns.missing') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse (array_slice($incomplete, 0, static::SHOWN * 2) as ['item' => $item, 'missing' => $missing])
                            <tr class="{{ $row }}" wire:key="incomplete-{{ $item->id }}">
                                <td class="{{ $cell }}">{{ $item->product->original() ?? $item->product->name }}</td>
                                <td class="{{ $cell }}">
                                    {{ implode(', ', array_map(fn ($value) => $value->text, array_intersect_key($item->values, array_flip(['type', 'brand', 'model', 'words'])))) }}
                                </td>
                                <td class="{{ $cell }}">
                                    <div class="flex flex-wrap gap-2">
                                        @foreach ($missing as $code)
                                            <x-filament::badge color="warning">{{ $this->name($code) }}</x-filament::badge>
                                        @endforeach
                                    </div>
                                </td>
                            </tr>
                        @empty
                            <tr class="{{ $row }}"><td class="{{ $cell }}" colspan="3">{{ __('ai.names.nothing_missing') }}</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if (count($incomplete) > static::SHOWN * 2)
                <p class="mt-3 {{ $muted }}">{{ __('ai.names.shown', ['count' => static::SHOWN * 2, 'total' => count($incomplete)]) }}</p>
            @endif
        </x-filament::section>
    @else
        @php
            $isRejected = $tab === 'rejected';
            $all = $isRejected ? $rejected : $proposals;
            $counts = array_count_values(array_map(fn ($proposal): string => $proposal->state(), $all));
            $shown = array_filter($all, fn ($proposal): bool => $isRejected || ! in_array($filter, ['ready', 'check', 'decide'], true) || $proposal->state() === $filter);
        @endphp
        @if ($isRejected)
            <p class="{{ $muted }}">{{ __('variant_groups.rejected_hint') }}</p>
        @else
            <div class="flex flex-wrap items-center gap-2">
                @foreach (static::FILTERS as $name)
                    <x-filament::button size="sm" :color="$filter === $name ? 'primary' : 'gray'" wire:click="$set('filter', '{{ $name }}')">
                        {{ __('variant_groups.states.' . $name) }}: {{ $name === 'all' ? count($all) : ($counts[$name] ?? 0) }}
                    </x-filament::button>
                @endforeach
                @if ($this->total() > static::CHECKED)
                    <span class="{{ $muted }}">{{ __('ai.names.checked', ['count' => static::CHECKED, 'total' => $this->total()]) }}</span>
                @endif
            </div>
            @if ($this->usesNameDraft())
                <p class="{{ $muted }}">{{ __('variant_groups.name_draft') }}</p>
            @endif
        @endif

        @forelse (array_slice($shown, 0, static::SHOWN) as $proposal)
            @include('filament.pages.catalog.partials.variant-group', ['proposal' => $proposal, 'names' => $this->names($proposal)])
        @empty
            <x-filament::section>{{ __($isRejected ? 'variant_groups.none_rejected' : 'variant_groups.none') }}</x-filament::section>
        @endforelse
        @if (count($shown) > static::SHOWN)
            <p class="{{ $muted }}">{{ __('ai.names.shown', ['count' => static::SHOWN, 'total' => count($shown)]) }}</p>
        @endif
    @endif
</x-filament-panels::page>
