@use('App\Filament\Resources\ProductResource')
<x-filament-panels::page>
    @php
        $receiver = $this->receiver();
        $chosen = $this->chosenLink();
        $tree = $this->treeAt();
        $cell = 'px-3 py-2 text-left align-top text-sm';
        $muted = 'text-sm text-gray-600 dark:text-gray-400';
        $row = 'border-t border-gray-200 dark:border-gray-700';
    @endphp

    @if ($link !== null)
        @if ($chosen === null)
            <x-filament::section>{{ __('classification.not_found') }}</x-filament::section>
        @else
            @php($versions = $this->history($chosen))
            @php($sent = $this->sent($chosen))
            <x-filament::section :heading="$chosen->product?->name" :description="__('classification.history_of', ['card' => $chosen->template_id])">
                <div class="overflow-x-auto">
                    <table class="w-full">
                        <thead>
                            <tr>
                                @foreach (['version', 'category', 'source', 'state', 'person', 'at', 'sent'] as $column)
                                    <th class="{{ $cell }}">{{ __('classification.column.' . $column) }}</th>
                                @endforeach
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($versions as $fact)
                                <tr @class([$row, 'bg-primary-50 dark:bg-primary-950' => (string) $fact->version === $version]) wire:key="version-{{ $fact->version }}">
                                    <td class="{{ $cell }}">{{ $fact->version }}</td>
                                    <td class="{{ $cell }}">{{ $this->pathAt($fact) }}</td>
                                    <td class="{{ $cell }}">{{ __('classification.source.' . $fact->source->value) }}</td>
                                    <td class="{{ $cell }}">
                                        {{ __('classification.state.' . $fact->state->value) }}
                                        @if ($this->isRevocable($fact, $versions->first()->version))
                                            <div><x-filament::link tag="button" color="gray" size="sm" wire:click="revoke({{ $fact->version }})">{{ __('classification.revoke') }}</x-filament::link></div>
                                        @endif
                                    </td>
                                    <td class="{{ $cell }}">{{ $fact->decided_by === null ? __('classification.unknown_person') : ($this->people()[$fact->decided_by] ?? __('classification.unknown_person')) }}</td>
                                    <td class="{{ $cell }}">{{ $fact->created_at->timezone(config('app.timezone'))->format('d.m.Y H:i') }}</td>
                                    <td class="{{ $cell }}">{{ $sent[$fact->version] ?? '' }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </x-filament::section>
        @endif
        <div><x-filament::link :href="static::getUrl()">{{ __('classification.back') }}</x-filament::link></div>
    @elseif ($catalog !== null)
        <x-filament::section :heading="__('classification.tree')">
            @forelse ($tree ?? [] as $node)
                <div class="py-1 text-sm" wire:key="node-{{ $node->public_id }}">
                    {{ $node->parent_public_id === null ? '' : ($tree->get($node->parent_public_id)?->name . ' / ') }}{{ $node->name }}
                    @unless ($node->is_active)
                        <span class="{{ $muted }}">{{ __('classification.inactive') }}</span>
                    @endunless
                </div>
            @empty
                {{ __('classification.not_found') }}
            @endforelse
        </x-filament::section>
        <div><x-filament::link :href="static::getUrl()">{{ __('classification.back') }}</x-filament::link></div>
    @elseif ($receiver === null)
        <x-filament::section>{{ __('classification.no_receiver') }}</x-filament::section>
    @else
        @php($state = $this->state($receiver))
        <div class="flex flex-wrap items-center gap-3 text-sm">
            <x-filament::badge :color="$receiver->status->value === 'active' && ! config('classification.sending') ? 'gray' : ['off' => 'gray', 'active' => 'success', 'stopped' => 'danger'][$receiver->status->value]">{{ __('classification.receiver.' . $receiver->status->value) }}</x-filament::badge>
            @if ($receiver->stop_reason !== null)
                <span>{{ __('classification.reason.' . $receiver->stop_reason) }}</span>
            @endif
            <span>{{ __('classification.linked', ['count' => $state['links']]) }}</span>
            @foreach ($state['statuses'] as $status => $number)
                <span class="{{ $muted }}">{{ __('classification.delivery.' . $status) }}: {{ $number }}</span>
            @endforeach
        </div>
        @unless (config('classification.sending'))
            <p class="{{ $muted }}">{{ __('classification.locked') }}</p>
        @endunless

        @if ($state['reasons'] !== [])
            <x-filament::section :heading="__('classification.problems')">
                <x-slot name="afterHeader">
                    <x-filament::button size="sm" color="gray" wire:click="repeat">{{ __('classification.repeat') }}</x-filament::button>
                </x-slot>
                @foreach ($state['reasons'] as $reason => $number)
                    <p class="text-sm">{{ \Illuminate\Support\Facades\Lang::has('classification.reason.' . $reason) ? __('classification.reason.' . $reason) : __('classification.reason.other', ['code' => $reason]) }}: {{ $number }}</p>
                @endforeach
            </x-filament::section>
        @endif

        <x-filament::section :heading="__('classification.comparison')">
            <p class="text-sm">
                @if ($state['isCompared'])
                    {{ __('classification.compared', ['count' => $state['comparison']?->links ?? 0]) }}
                @elseif ($state['comparison'] === null || $state['comparison']->is_matched)
                    {{ __('classification.not_compared') }}
                @else
                    {{ __('classification.differs', ['count' => count($state['comparison']->differences)]) }}
                @endif
            </p>
        </x-filament::section>

        @if ($this->candidates() !== [])
            <x-filament::section :heading="__('classification.candidates')" :description="__('classification.candidates_hint')" collapsible collapsed>
                @foreach ($this->candidates() as $category => $products)
                    <div class="flex flex-wrap items-center gap-3 py-1 text-sm" wire:key="candidates-{{ $category }}">
                        <span>{{ $this->categoryName($category) }}: {{ count($products) }}</span>
                        {{ ($this->addAction)(['category' => $category]) }}
                    </div>
                @endforeach
            </x-filament::section>
        @endif

        <x-filament::section :heading="__('classification.links')">
            @forelse ($this->links($receiver) as $pair)
                <div class="flex flex-wrap items-center gap-3 py-1 text-sm" wire:key="link-{{ $pair->id }}">
                    <x-filament::link :href="static::getUrl(['link' => $pair->id])">{{ $pair->product?->name }}</x-filament::link>
                    <span class="{{ $muted }}">{{ __('classification.card', ['id' => $pair->template_id]) }}, {{ $pair->product?->category_id === null ? __('categories_page.none') : $this->categoryName((int) $pair->product->category_id) }}</span>
                    @if ($pair->product?->category_confirmed)
                        <x-filament::badge color="success" size="sm">{{ __('classification.state.verified') }}</x-filament::badge>
                    @endif
                </div>
            @empty
                <p class="text-sm">{{ __('classification.no_links') }}</p>
            @endforelse
            @if ($state['links'] > 100)
                <p class="mt-3 {{ $muted }}">{{ __('ai.names.shown', ['count' => 100, 'total' => $state['links']]) }}</p>
            @endif
        </x-filament::section>
    @endif
    <x-filament-actions::modals />
</x-filament-panels::page>
