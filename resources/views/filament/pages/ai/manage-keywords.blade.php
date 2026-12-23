@use('App\Enums\AiKeywordDecision')
@use('App\Enums\AiProcessVersionStatus')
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
        $cell = 'px-3 py-2 text-left align-top text-sm';
        $muted = 'text-sm text-gray-600 dark:text-gray-400';
        $row = 'border-t border-gray-200 dark:border-gray-700';
    @endphp

    <div class="flex flex-wrap items-center gap-3 text-sm">
        <x-filament::badge color="warning">{{ __('ai.keywords.demo') }}</x-filament::badge>
        @if (count($levels) > 1)
            <label class="flex items-center gap-2">
                <span class="font-medium">{{ __('ai.keywords.level') }}</span>
                <x-filament::input.wrapper>
                    <x-filament::input.select wire:model.live="level">
                        @foreach ($levels as $key => $name)
                            <option value="{{ $key }}">{{ $name }}</option>
                        @endforeach
                    </x-filament::input.select>
                </x-filament::input.wrapper>
            </label>
        @else
            <span class="font-medium">{{ reset($levels) }}</span>
        @endif
        <span>{{ __('ai.keywords.in_force', ['version' => $activeName]) }}</span>
        @if ($draft !== null)
            <x-filament::badge color="gray">{{ __('ai.keywords.draft', ['number' => $draft->version]) }}</x-filament::badge>
        @endif
        <span class="text-gray-600 dark:text-gray-400">
            {{ $changes === [] ? __('ai.keywords.no_changes') : __('ai.keywords.changes', ['count' => count($changes)]) }}
        </span>
    </div>

    <x-filament::tabs>
        @foreach (['settings', 'test', 'versions'] as $name)
            <x-filament::tabs.item :active="$tab === $name" wire:click="$set('tab', '{{ $name }}')">
                {{ __('ai.keywords.tabs.' . $name) }}
            </x-filament::tabs.item>
        @endforeach
    </x-filament::tabs>

    @if ($tab === 'test')
        @php $result = $this->result($testedVersion === 'active' ? 'active' : 'draft'); @endphp
        <x-filament::section>
            <div class="flex flex-wrap items-end gap-4">
                <label class="flex min-w-64 flex-1 flex-col gap-1 text-sm font-medium">
                    {{ __('ai.keywords.product') }}
                    <x-filament::input.wrapper>
                        <x-filament::input.select wire:model.live="product">
                            @foreach ($this->products() as $key => $name)
                                <option value="{{ $key }}" @selected($key === $this->productKey())>{{ $name }}</option>
                            @endforeach
                        </x-filament::input.select>
                    </x-filament::input.wrapper>
                </label>
                <label class="flex min-w-48 flex-1 flex-col gap-1 text-sm font-medium">
                    {{ __('ai.keywords.tested_version') }}
                    <x-filament::input.wrapper>
                        <x-filament::input.select wire:model.live="testedVersion">
                            <option value="draft">{{ __('ai.keywords.edited_settings') }}</option>
                            <option value="active">{{ $activeName }}</option>
                        </x-filament::input.select>
                    </x-filament::input.wrapper>
                </label>
            </div>
            <p class="mt-3 {{ $muted }}">{{ __('ai.keywords.case.' . $this->productKey()) }}</p>
        </x-filament::section>

        <x-filament::section :heading="__('ai.keywords.funnel.title')">
            <dl class="flex flex-col gap-3">
                @foreach ($result->funnel as $step => $count)
                    <div class="flex flex-wrap items-center gap-x-4 gap-y-1 text-sm">
                        <dt class="w-44 font-medium">{{ __('ai.keywords.funnel.' . $step) }}</dt>
                        <dd class="flex min-w-48 flex-1 items-center gap-3">
                            <span
                                class="h-5 rounded {{ $loop->last ? 'bg-primary-600' : 'bg-primary-300' }}"
                                style="width: {{ round($count / max(1, $result->funnel['found']) * 85, 1) }}%"
                                aria-hidden="true"
                            ></span>
                            <span class="font-semibold">{{ $count }}</span>
                        </dd>
                    </div>
                @endforeach
            </dl>
        </x-filament::section>

        <x-filament::section :heading="__('ai.keywords.rows.title')" :description="__('ai.keywords.rows.hint')">
            <x-slot name="afterHeader">
                <x-filament::link tag="button" wire:click="$toggle('onlyLeftOut')">
                    {{ $onlyLeftOut ? __('ai.keywords.actions.show_all') : __('ai.keywords.actions.only_left_out') }}
                </x-filament::link>
            </x-slot>
            <div class="overflow-x-auto">
                <table class="w-full">
                    <thead>
                        <tr>
                            @foreach (['phrase', 'language', 'demand', 'intent', 'group', 'decision', 'reason'] as $column)
                                <th class="{{ $cell }} font-medium">{{ __('ai.keywords.rows.' . $column) }}</th>
                            @endforeach
                            <th class="{{ $cell }}"></th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($onlyLeftOut ? $result->having(AiKeywordDecision::Removed, AiKeywordDecision::OtherPage) : $result->rows as $item)
                            <tr class="{{ $row }}">
                                <td class="{{ $cell }} font-medium">{{ $item->phrase }}</td>
                                <td class="{{ $cell }}">{{ $item->language }}</td>
                                <td class="{{ $cell }}">
                                    {{ $item->demand->label() }}
                                    @if ($item->demand->correctedTo !== null)
                                        <span class="block text-xs text-gray-600 dark:text-gray-400">{{ __('ai.demand.corrected', ['phrase' => $item->demand->correctedTo]) }}</span>
                                    @endif
                                    @if ($item->demand->failure !== null)
                                        <span class="block text-xs text-gray-600 dark:text-gray-400">{{ $item->demand->failure->message() }}</span>
                                    @endif
                                </td>
                                <td class="{{ $cell }}">{{ $item->intent->label() }}</td>
                                <td class="{{ $cell }}">
                                    {{ $item->group === null ? '' : ($item->group === $item->phrase ? __('ai.keywords.rows.leader') : $item->group) }}
                                </td>
                                <td class="{{ $cell }} min-w-36">
                                    <x-filament::badge class="w-fit" :color="$item->decision->color()">{{ $item->decision->label() }}</x-filament::badge>
                                </td>
                                <td class="{{ $cell }}">{{ $item->reason->label() }}</td>
                                <td class="{{ $cell }} whitespace-nowrap">
                                    @if ($testedVersion !== 'active' && $this->canBeKept($item))
                                        <x-filament::link tag="button" wire:click="keepPhrase({{ \Illuminate\Support\Js::from($item->phrase) }})">
                                            {{ __('ai.keywords.actions.keep') }}
                                        </x-filament::link>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </x-filament::section>
    @elseif ($tab === 'versions')
        <x-filament::section>
            <div class="overflow-x-auto">
                <table class="w-full">
                    <thead>
                        <tr>
                            @foreach (['version', 'author', 'changed', 'state'] as $column)
                                <th class="{{ $cell }} font-medium">{{ __('ai.keywords.history.' . $column) }}</th>
                            @endforeach
                            <th class="{{ $cell }}"></th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($this->history() as $version)
                            <tr class="{{ $row }}" wire:key="version-{{ $version->id }}">
                                <td class="{{ $cell }} font-medium">{{ __('ai.keywords.version', ['number' => $version->version]) }}</td>
                                <td class="{{ $cell }}">
                                    {{ ($version->publisher ?? $version->creator)?->name }},
                                    {{ ($version->published_at ?? $version->updated_at)->timezone('Europe/Kyiv')->format('d.m.Y H:i') }}
                                </td>
                                <td class="{{ $cell }}">
                                    {{ implode(', ', array_map(fn (string $key): string => __('ai.keywords.fields.' . $key), array_keys($version->settings))) ?: __('ai.keywords.history.as_below') }}
                                </td>
                                <td class="{{ $cell }}">
                                    <x-filament::badge :color="$version->status->color()">{{ $version->status->label() }}</x-filament::badge>
                                </td>
                                <td class="{{ $cell }} whitespace-nowrap">
                                    @if ($version->status === AiProcessVersionStatus::Archived)
                                        {{ ($this->activateVersionAction)(['version' => $version->id]) }}
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr class="{{ $row }}">
                                <td class="{{ $cell }}" colspan="5">{{ __('ai.keywords.history.empty', ['version' => $activeName]) }}</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </x-filament::section>

        @if ($changes !== [])
            @php $totals = $this->totals(); @endphp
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
                                    <td class="{{ $cell }}">{{ __('ai.keywords.fields.' . $key) }}</td>
                                    <td class="{{ $cell }}">{{ $change['active'] }}</td>
                                    <td class="{{ $cell }} font-medium">{{ $change['edited'] }}</td>
                                </tr>
                            @endforeach
                            <tr class="{{ $row }}">
                                <td class="{{ $cell }}">{{ __('ai.keywords.compare.selected', ['count' => count($this->products())]) }}</td>
                                <td class="{{ $cell }}">{{ $totals['active'] }}</td>
                                <td class="{{ $cell }} font-medium">{{ $totals['edited'] }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </x-filament::section>
        @endif
    @else
        @php
            $active = $this->result('active');
            $edited = $this->result('draft');
            $difference = $this->difference($active, $edited);
            $plan = $this->demandPlan();
        @endphp
        <div class="grid grid-cols-1 items-start gap-6 lg:grid-cols-2">
            <div class="flex min-w-0 flex-col gap-4">
                {{ $this->form }}
                <p class="{{ $muted }}">{{ __('ai.keywords.always_on') }}</p>
            </div>
            <div class="min-w-0 lg:sticky lg:top-20">
                <x-filament::section :heading="__('ai.keywords.result.title')">
                    <div class="flex flex-col gap-5 text-sm">
                        <label class="flex flex-col gap-1 font-medium">
                            {{ __('ai.keywords.product') }}
                            <x-filament::input.wrapper>
                                <x-filament::input.select wire:model.live="product">
                                    @foreach ($this->products() as $key => $name)
                                        <option value="{{ $key }}" @selected($key === $this->productKey())>{{ $name }}</option>
                                    @endforeach
                                </x-filament::input.select>
                            </x-filament::input.wrapper>
                        </label>
                        <dl class="grid grid-cols-2 gap-4 sm:grid-cols-4">
                            @foreach ([AiKeywordDecision::Selected, AiKeywordDecision::Faq, AiKeywordDecision::OtherPage, AiKeywordDecision::Removed] as $decision)
                                <div>
                                    <dt class="{{ $muted }}">{{ $decision->label() }}</dt>
                                    <dd class="text-2xl font-bold">{{ count($edited->having($decision)) }}</dd>
                                    <dd class="text-xs text-gray-600 dark:text-gray-400">{{ __('ai.keywords.result.was', ['count' => count($active->having($decision))]) }}</dd>
                                </div>
                            @endforeach
                        </dl>
                        <div>
                            <h3 class="{{ $muted }}">{{ __('ai.keywords.result.main') }}</h3>
                            @foreach ($edited->mainPhrases as $language => $phrase)
                                <p>
                                    <span class="{{ $muted }}">{{ __('ai.language.' . $language) }}:</span>
                                    <span class="font-semibold">{{ $phrase ?? __('ai.keywords.result.no_main') }}</span>
                                </p>
                            @endforeach
                        </div>
                        @foreach ($edited->conflicts as $conflict)
                            <p class="rounded-lg bg-warning-50 p-3 text-warning-800 dark:bg-warning-950 dark:text-warning-200">
                                {{ __('ai.keywords.conflict.' . $conflict['relation'], ['product' => $conflict['product'], 'phrase' => $conflict['phrase']]) }}
                            </p>
                        @endforeach
                        <p>{{ __('ai.keywords.result.measured', ['measured' => $edited->measured, 'selected' => $edited->funnel['selected']]) }}</p>
                        @foreach (['added' => ['+', 'text-success-700 dark:text-success-400'], 'gone' => ['−', 'text-danger-700 dark:text-danger-400']] as $kind => [$sign, $color])
                            @if ($difference[$kind] !== [])
                                <div>
                                    <h3 class="font-semibold">{{ __('ai.keywords.result.' . $kind, ['count' => count($difference[$kind])]) }}</h3>
                                    <ul>
                                        @foreach ($difference[$kind] as $item)
                                            <li class="{{ $row }} flex flex-wrap justify-between gap-2 py-2">
                                                <span><span class="font-bold {{ $color }}">{{ $sign }}</span> {{ $item->phrase }}</span>
                                                <span class="{{ $muted }}">{{ $kind === 'added' ? __('ai.keywords.result.demand', ['demand' => $item->demand->label()]) : $item->reason->label() }}</span>
                                            </li>
                                        @endforeach
                                    </ul>
                                </div>
                            @endif
                        @endforeach
                        <div class="{{ $row }} pt-4">
                            <p>{{ __('ai.keywords.plan', ['products' => count($this->products()), 'phrases' => $plan->phrases, 'requests' => count($plan->requests)]) }}</p>
                            <p class="{{ $muted }}">{{ __('ai.keywords.plan_hint') }}</p>
                        </div>
                    </div>
                </x-filament::section>
            </div>
        </div>
    @endif
</x-filament-panels::page>
