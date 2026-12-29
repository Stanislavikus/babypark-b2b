@use('App\Services\Ai\BuyerVoice\ReviewSettings')
@use('Illuminate\Support\Js')
{{-- The parts of the summary in the order a buyer sees them. The same chips as in the names. --}}
<x-dynamic-component :component="$getFieldWrapperView()" :field="$field">
    @php
        $order = ReviewSettings::normalize(['blocks' => $getState() ?? []])['blocks'];
        $free = array_values(array_diff([ReviewSettings::BLOCK_SHORT, ReviewSettings::BLOCK_LIST], $order));
    @endphp
    <div class="flex flex-wrap items-center gap-2 text-sm" wire:key="blocks-{{ implode('-', $order) }}">
        <ul class="contents" x-data x-sortable x-on:end.stop="$wire.setBlocks($event.target.sortable.toArray())">
            @foreach ($order as $block)
                <li x-sortable-item="{{ $block }}" class="flex items-center gap-1 rounded-lg border border-gray-300 bg-white py-1 pl-2 pr-1 dark:border-gray-600 dark:bg-gray-800">
                    <button
                        type="button"
                        x-sortable-handle
                        class="flex cursor-grab items-center gap-1 rounded py-1 font-medium"
                        title="{{ __('ai.names.move') }}"
                        wire:keydown.arrow-left.prevent="setBlocks({{ Js::from(array_reverse($order)) }})"
                        wire:keydown.arrow-right.prevent="setBlocks({{ Js::from(array_reverse($order)) }})"
                    >
                        <x-filament::icon icon="heroicon-m-bars-2" class="h-4 w-4 text-gray-400" />
                        {{ __('ai.reviews.block.'.$block) }}
                    </button>
                    @if (count($order) > 1)
                        <x-filament::icon-button
                            icon="heroicon-m-x-mark"
                            color="gray"
                            size="xs"
                            :label="__('ai.names.remove_block', ['block' => __('ai.reviews.block.'.$block)])"
                            wire:click="setBlocks({{ Js::from(array_values(array_diff($order, [$block]))) }})"
                        />
                    @endif
                </li>
            @endforeach
        </ul>
        @foreach ($free as $block)
            <button
                type="button"
                class="rounded-lg border border-dashed border-gray-300 px-2 py-2 text-gray-600 hover:text-gray-950 dark:border-gray-600 dark:text-gray-400 dark:hover:text-white"
                wire:click="setBlocks({{ Js::from([...$order, $block]) }})"
            >+ {{ __('ai.reviews.block.'.$block) }}</button>
        @endforeach
    </div>
</x-dynamic-component>
