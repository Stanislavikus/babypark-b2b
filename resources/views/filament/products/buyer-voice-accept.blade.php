{{-- Which cards the ready texts change, before anything is written. --}}
<div class="text-sm">
    <p class="font-semibold">{{ __('buyer_voice.accept_many.cards', ['cards' => $cards, 'chosen' => $chosen]) }}</p>
    @if ($count > 0)
        <p class="mt-3 text-warning-700 dark:text-warning-400">{{ __('buyer_voice.accept_many.others', ['count' => $count]) }}</p>
        <ul class="mt-2 list-disc pl-5">
            @foreach ($others as $id => $name)
                <li>{{ $name }}</li>
            @endforeach
        </ul>
        @if ($count > count($others))
            <p class="mt-1 text-gray-600 dark:text-gray-400">{{ __('buyer_voice.accept_many.more', ['count' => $count - count($others)]) }}</p>
        @endif
    @endif
</div>
