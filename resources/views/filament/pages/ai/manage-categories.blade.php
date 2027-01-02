@use('App\Filament\Resources\ProductResource')
@use('App\Filament\Resources\CategoryResource')
@use('Illuminate\Support\Js')
<x-filament-panels::page>
    @php
        $state = $this->state();
        $changes = $this->changes();
        $asked = array_sum(array_map(fn (array $question): int => count($question['products']), $state['questions']));
        $counts = ['proposals' => $this->waiting(), 'questions' => count($state['questions']), 'confirm' => array_sum(array_map('count', $state['unchecked'])), 'changes' => count($changes)];
        $cell = 'px-3 py-2 text-left align-top text-sm';
        $muted = 'text-sm text-gray-600 dark:text-gray-400';
        $row = 'border-t border-gray-200 dark:border-gray-700';
        $percent = $state['checked'] === 0 ? 0 : floor($state['right'] * 1000 / $state['checked']) / 10;
    @endphp

    <div class="flex flex-wrap items-center gap-3 text-sm">
        <x-filament::badge :color="$percent >= 95 ? 'success' : 'warning'">
            {{ __('categories_page.right', ['count' => $state['right'], 'total' => $state['checked'], 'percent' => str_replace('.', ',', (string) $percent)]) }}
        </x-filament::badge>
        <span>{{ __('categories_page.waiting', ['proposals' => $counts['proposals'], 'questions' => $asked]) }}</span>
        @if ($state['total'] > $state['checked'])
            <span class="{{ $muted }}">{{ __('ai.names.checked', ['count' => $state['checked'], 'total' => $state['total']]) }}</span>
        @endif
        <x-filament::link :href="CategoryResource::getUrl()">{{ __('categories_page.open_categories') }}</x-filament::link>
        <x-filament::link :href="\App\Filament\Pages\Ai\ManageNames::getUrl(['tab' => 'dictionary'])">{{ __('categories_page.open_dictionary') }}</x-filament::link>
    </div>

    <x-filament::tabs>
        @foreach (static::TABS as $name)
            <x-filament::tabs.item :active="$tab === $name" :badge="$counts[$name]" wire:click="$set('tab', '{{ $name }}')">
                {{ __('categories_page.tabs.' . $name) }}
            </x-filament::tabs.item>
        @endforeach
    </x-filament::tabs>

    @if ($tab === 'questions')
        <p class="{{ $muted }}">{{ __('categories_page.questions_hint') }}</p>
        @forelse ($state['questions'] as $key => $question)
            <x-filament::section :heading="__('categories_page.cause.' . $question['cause'], ['label' => $question['label']])" wire:key="question-{{ $key }}">
                <div class="flex flex-wrap items-center gap-2 text-sm">
                    <x-filament::input.wrapper>
                        <x-filament::input.select wire:model="answers.{{ $key }}" :aria-label="__('ai.names.category')">
                            <option value="">{{ __('categories_page.choose') }}</option>
                            @foreach ($this->categories() as $id => $label)
                                <option value="{{ $id }}">{{ $label }}</option>
                            @endforeach
                        </x-filament::input.select>
                    </x-filament::input.wrapper>
                    <x-filament::button size="sm" wire:click="answer({{ Js::from($key) }})">
                        {{ $question['cause'] === 'product' ? __('categories_page.save') : __('categories_page.save_all', ['count' => count($question['products'])]) }}
                    </x-filament::button>
                    @if ($question['cause'] === 'product' && $question['products'][0]['now'] !== null)
                        <x-filament::link tag="button" wire:click="keep({{ $question['products'][0]['id'] }})">
                            {{ __('categories_page.keep', ['category' => $this->categoryName($question['products'][0]['now'])]) }}
                        </x-filament::link>
                    @endif
                </div>
                @if ($question['cause'] !== 'product')
                    <details class="mt-3 text-sm">
                        <summary class="cursor-pointer">{{ __('categories_page.products', ['count' => count($question['products'])]) }}</summary>
                        <table class="w-full">
                            <tbody>
                                @foreach (array_slice($question['products'], 0, static::SHOWN) as $product)
                                    <tr class="{{ $row }}" wire:key="asked-{{ $product['id'] }}">
                                        <td class="{{ $cell }}">
                                            <x-filament::link :href="ProductResource::getUrl('edit', ['record' => $product['id']])">{{ $product['name'] }}</x-filament::link>
                                            <span class="block {{ $muted }}">{{ $product['sku'] }}, {{ $this->categoryName($product['now']) }}</span>
                                        </td>
                                        <td class="{{ $cell }}">
                                            <div class="flex flex-wrap items-center gap-2">
                                                <x-filament::input.wrapper>
                                                    <x-filament::input.select wire:model="answers.product-{{ $product['id'] }}" :aria-label="__('ai.names.category')">
                                                        <option value="">{{ __('categories_page.only_this') }}</option>
                                                        @foreach ($this->categories() as $id => $label)
                                                            <option value="{{ $id }}">{{ $label }}</option>
                                                        @endforeach
                                                    </x-filament::input.select>
                                                </x-filament::input.wrapper>
                                                <x-filament::button size="sm" color="gray" wire:click="answerProduct({{ $product['id'] }})">{{ __('categories_page.save') }}</x-filament::button>
                                            </div>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </details>
                @endif
            </x-filament::section>
        @empty
            <x-filament::section>{{ __('categories_page.no_questions') }}</x-filament::section>
        @endforelse
    @elseif ($tab === 'confirm')
        <p class="{{ $muted }}">{{ __('categories_page.confirm_hint') }}</p>
        @forelse ($state['unchecked'] as $category => $products)
            <x-filament::section :heading="$this->categoryName($category)" :description="__('categories_page.products', ['count' => count($products)])" collapsible collapsed wire:key="confirm-{{ $category }}">
                <table class="w-full">
                    <tbody>
                        @foreach (array_slice($products, 0, static::SHOWN) as $product)
                            <tr class="{{ $row }}" wire:key="unchecked-{{ $product['id'] }}">
                                <td class="{{ $cell }}">
                                    <x-filament::link :href="ProductResource::getUrl('edit', ['record' => $product['id']])">{{ $product['name'] }}</x-filament::link>
                                    <span class="block {{ $muted }}">{{ $product['sku'] }}</span>
                                </td>
                                <td class="{{ $cell }}">
                                    <label class="flex items-center gap-2">
                                        <x-filament::input.checkbox wire:model="excluded.{{ $product['id'] }}" />
                                        {{ __('categories_page.leave_out') }}
                                    </label>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
                <div class="mt-3 flex flex-wrap items-center gap-3">
                    <x-filament::button size="sm" wire:click="confirmGroup({{ $category }})">{{ __('categories_page.confirm_group', ['count' => min(count($products), static::SHOWN)]) }}</x-filament::button>
                    @if (count($products) > static::SHOWN)
                        <span class="{{ $muted }}">{{ __('ai.names.shown', ['count' => static::SHOWN, 'total' => count($products)]) }}</span>
                    @endif
                </div>
            </x-filament::section>
        @empty
            <x-filament::section>{{ __('categories_page.nothing_to_confirm') }}</x-filament::section>
        @endforelse
    @elseif ($tab === 'changes')
        @if ($changes === [])
            <x-filament::section>{{ __('categories_page.no_changes') }}</x-filament::section>
        @else
            <x-filament::section :heading="__('categories_page.tabs.changes')" :description="__('categories_page.changes_hint')">
                <x-slot name="afterHeader">{{ $this->undoAllAction }}</x-slot>
                <div class="overflow-x-auto">
                    <table class="w-full">
                        <tbody>
                            @foreach (array_slice($changes, 0, static::SHOWN * 2) as $change)
                                <tr class="{{ $row }}" wire:key="change-{{ $change['id'] }}">
                                    <td class="{{ $cell }}">
                                        <x-filament::link :href="ProductResource::getUrl('edit', ['record' => $change['id']])">{{ $change['name'] }}</x-filament::link>
                                        <span class="block {{ $muted }}">{{ $change['sku'] }}</span>
                                    </td>
                                    <td class="{{ $cell }}">{{ __('categories_page.from_to', ['from' => $this->categoryName($change['before']), 'to' => $this->categoryName($change['after'])]) }}</td>
                                    <td class="{{ $cell }}"><x-filament::link tag="button" wire:click="undo({{ $change['id'] }})">{{ __('categories_page.undo') }}</x-filament::link></td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                @if (count($changes) > static::SHOWN * 2)
                    <p class="mt-3 {{ $muted }}">{{ __('ai.names.shown', ['count' => static::SHOWN * 2, 'total' => count($changes)]) }}</p>
                @endif
            </x-filament::section>
        @endif
    @else
        @forelse ($state['proposals'] as $key => $group)
            <x-filament::section
                :heading="__('categories_page.from_to', ['from' => $this->categoryName($group['from']), 'to' => $this->categoryName($group['to'])])"
                :description="__('categories_page.products', ['count' => count($group['products'])])"
                wire:key="group-{{ $key }}"
            >
                <x-slot name="afterHeader">
                    <x-filament::button size="sm" wire:click="acceptGroup('{{ $key }}')">{{ __('categories_page.accept_group', ['count' => count($group['products'])]) }}</x-filament::button>
                </x-slot>
                <div class="overflow-x-auto">
                    <table class="w-full">
                        <tbody>
                            @foreach (array_slice($group['products'], 0, static::SHOWN) as $product)
                                <tr class="{{ $row }}" wire:key="proposal-{{ $product['id'] }}">
                                    <td class="{{ $cell }}">
                                        <x-filament::link :href="ProductResource::getUrl('edit', ['record' => $product['id']])">{{ $product['name'] }}</x-filament::link>
                                        <span class="block {{ $muted }}">{{ $product['sku'] }}</span>
                                    </td>
                                    <td class="{{ $cell }}">{{ __('categories_page.because', ['reason' => $product['reason']]) }}</td>
                                    <td class="{{ $cell }}">
                                        <div class="flex flex-wrap gap-3">
                                            <x-filament::link tag="button" wire:click="acceptOne({{ $product['id'] }})">{{ __('categories_page.accept') }}</x-filament::link>
                                            @if ($product['now'] !== null)
                                                <x-filament::link tag="button" color="gray" wire:click="keep({{ $product['id'] }})">{{ __('categories_page.leave') }}</x-filament::link>
                                            @endif
                                        </div>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                @if (count($group['products']) > static::SHOWN)
                    <p class="mt-3 {{ $muted }}">{{ __('ai.names.shown', ['count' => static::SHOWN, 'total' => count($group['products'])]) }}</p>
                @endif
            </x-filament::section>
        @empty
            <x-filament::section>{{ __('categories_page.no_proposals') }}</x-filament::section>
        @endforelse
    @endif
    <x-filament-actions::modals />
</x-filament-panels::page>
