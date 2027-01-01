@use('App\Enums\VariantGroupTrust')
@use('Illuminate\Support\Js')
@php
    $state = $proposal->state();
    $common = $names['common']->names[$primary] ?? null;
    $variantNames = array_map(fn ($result): ?string => $result->names[$primary] ?? null, $names['variants']);
    $reasons = $common === null
        ? array_unique(array_map(fn (array $item): string => $item['problem']->label(), array_filter($names['common']->problems, fn (array $item): bool => $item['problem']->isMissingData())))
        : [];
    $repeated = count(array_filter($variantNames)) > count(array_unique(array_filter($variantNames)));
    $existing = $proposal->existing();
    $conflicts = array_column(array_filter($proposal->problems, fn (array $item): bool => $item['problem']->needsDecision()), 'code');
    $agreed = array_diff_key($proposal->common, array_flip($conflicts));
@endphp
<x-filament::section collapsible :collapsed="! $loop->first" wire:key="group-{{ $proposal->fingerprint }}">
    <x-slot name="heading">
        <span class="flex flex-wrap items-center gap-2">
            {{ $this->heading($proposal, $names['common']) }}
            <x-filament::badge :color="['ready' => 'success', 'check' => 'warning', 'decide' => 'danger'][$state]">{{ __('variant_groups.states.' . $state) }}</x-filament::badge>
            @if ($proposal->fromSource)
                <x-filament::badge color="info">{{ __('variant_groups.from_source') }}</x-filament::badge>
            @endif
            @if (! $isRejected && $this->wasRejected($proposal))
                <x-filament::badge color="gray">{{ __('variant_groups.changed_since') }}</x-filament::badge>
            @endif
        </span>
    </x-slot>
    <x-slot name="description">
        {{ __($existing === null ? 'variant_groups.new_group' : 'variant_groups.add_group', ['count' => count($proposal->items) - ($existing === null ? 0 : 1)]) }}
        {{ __('variant_groups.chosen_by', ['names' => implode(', ', array_map($this->name(...), $proposal->axes)) ?: '…']) }}
    </x-slot>
    <x-slot name="afterHeader">
        @if ($isRejected)
            <x-filament::button color="gray" size="sm" wire:click="restore('{{ $proposal->fingerprint }}')">{{ __('variant_groups.restore') }}</x-filament::button>
        @else
            <x-filament::button color="gray" size="sm" wire:click="reject('{{ $proposal->fingerprint }}')">{{ __('variant_groups.reject') }}</x-filament::button>
        @endif
    </x-slot>

    <div class="flex flex-col gap-5">
        <div class="overflow-x-auto">
            <table class="w-full">
                <thead>
                    <tr>
                        <th class="{{ $cell }}"></th>
                        <th class="{{ $cell }} font-medium">{{ __('variant_groups.columns.sku') }}</th>
                        @foreach ($proposal->axes as $code)
                            <th class="{{ $cell }} font-medium">{{ $this->name($code) }}</th>
                        @endforeach
                        <th class="{{ $cell }} min-w-64 font-medium">{{ __('variant_groups.columns.variant_name') }}</th>
                        <th class="{{ $cell }} min-w-64 font-medium">{{ __('variant_groups.columns.source_name') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($proposal->items as $item)
                        @foreach ($item->units as $unit)
                            <tr class="{{ $row }}" wire:key="unit-{{ $unit->id }}">
                                <td class="{{ $cell }} w-14">
                                    @if ($item->image !== null)
                                        <img src="{{ $item->image }}" alt="" loading="lazy" class="h-10 w-10 rounded object-cover" />
                                    @else
                                        <span class="flex h-10 w-10 items-center justify-center rounded bg-gray-100 dark:bg-gray-800" title="{{ __('variant_groups.no_photo') }}">
                                            <x-filament::icon icon="heroicon-o-photo" class="h-5 w-5 text-gray-400" />
                                        </span>
                                    @endif
                                </td>
                                <td class="{{ $cell }} whitespace-nowrap font-medium">
                                    {{ $unit->sku }}
                                    @if (filled($unit->barcode))
                                        <span class="block text-xs font-normal text-gray-600 dark:text-gray-400">{{ $unit->barcode }}</span>
                                    @endif
                                </td>
                                @foreach ($proposal->axes as $code)
                                    @php $value = $unit->values[$code] ?? null; @endphp
                                    <td class="{{ $cell }}">
                                        @if ($value === null)
                                            <span class="whitespace-nowrap font-medium text-danger-600 dark:text-danger-400">{{ __('variant_groups.empty') }}</span>
                                        @else
                                            {{ $value->text }}
                                            <span class="block text-xs text-gray-600 dark:text-gray-400">{{ __('variant_groups.from.' . $value->from->value) }}</span>
                                            @if ($value->other !== null)
                                                <span class="block text-xs text-danger-600 dark:text-danger-400">
                                                    {{ __('variant_groups.other.' . ($value->from === VariantGroupTrust::Card ? 'name' : 'card'), ['value' => $value->other]) }}
                                                </span>
                                            @endif
                                        @endif
                                    </td>
                                @endforeach
                                <td class="{{ $cell }}">{{ $variantNames[$unit->id] ?? __('variant_groups.no_name') }}</td>
                                <td class="{{ $cell }} text-gray-600 dark:text-gray-400">{{ $item->product->original() ?? $item->product->name }}</td>
                            </tr>
                        @endforeach
                    @endforeach
                </tbody>
            </table>
        </div>

        <div class="grid grid-cols-1 gap-5 lg:grid-cols-2">
            <div>
                <h4 class="mb-2 text-sm font-semibold">{{ __('variant_groups.common_card') }}</h4>
                <p class="text-sm font-medium">{{ $common ?? __('variant_groups.no_name') }}</p>
                @if ($reasons !== [])
                    <p class="{{ $muted }}">{{ implode(', ', $reasons) }}</p>
                @endif
                @if ($repeated)
                    <p class="{{ $muted }}">{{ __('variant_groups.same_names') }}</p>
                @endif
                <p class="mt-2 {{ $muted }}">{{ __('variant_groups.kept') }}</p>
            </div>
            <div>
                <h4 class="mb-2 text-sm font-semibold">{{ __('variant_groups.checks') }}</h4>
                <ul class="flex flex-col gap-2 text-sm">
                    @foreach ($proposal->problems as ['problem' => $problem, 'code' => $code, 'detail' => $detail])
                        <li class="flex items-start gap-2">
                            <x-filament::icon
                                :icon="$problem->needsDecision() ? 'heroicon-m-x-circle' : 'heroicon-m-exclamation-triangle'"
                                class="mt-0.5 h-4 w-4 shrink-0 {{ $problem->needsDecision() ? 'text-danger-600 dark:text-danger-400' : 'text-warning-600 dark:text-warning-400' }}"
                            />
                            <span>{{ $code === '' ? '' : $this->name($code) . ': ' }}{{ $problem->label() }}{{ $detail === '' ? '' : ' (' . $detail . ')' }}</span>
                        </li>
                    @endforeach
                    @foreach ($agreed as $code => $value)
                        <li class="flex items-start gap-2">
                            <x-filament::icon icon="heroicon-m-check-circle" class="mt-0.5 h-4 w-4 shrink-0 text-success-600 dark:text-success-400" />
                            <span>{{ __('variant_groups.agreed', ['name' => $this->name($code), 'value' => $value->text]) }}</span>
                        </li>
                    @endforeach
                </ul>
                <x-filament::link tag="button" class="mt-3" wire:click="openRule({{ Js::from((string) $proposal->items[0]->typeId) }})">{{ __('variant_groups.open_rule') }}</x-filament::link>
            </div>
        </div>
    </div>
</x-filament::section>
