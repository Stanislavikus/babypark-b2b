@php
    $presentation = $presentation ?? null;
@endphp

<div class="whitespace-normal break-words">
@if ($presentation === null)
    <span class="text-sm text-gray-500">{{ __('product_channels.workbench.classification.not_selected') }}</span>
@else
    @php
        $chips = $presentation['category_chips'] ?? [];
        $sourceLabel = $presentation['category_source_label'] ?? null;
        $unresolved = (bool) ($presentation['category_unresolved'] ?? false);
    @endphp

    @if ($chips === [])
        <span
            @class(['text-sm text-gray-500', 'cursor-help' => $unresolved])
            @if ($unresolved) title="{{ __('product_channels.workbench.classification.category_source.unresolved') }}" @endif
        >{{ __('product_channels.workbench.classification.not_selected') }}</span>
    @else
        <div class="flex flex-wrap gap-1">
            @foreach ($chips as $chip)
                <span class="inline-flex max-w-full items-center rounded-md bg-gray-100 px-2 py-0.5 text-xs font-medium text-gray-800 dark:bg-white/10 dark:text-gray-100">
                    <span class="truncate">{{ $chip }}</span>
                </span>
            @endforeach
        </div>
    @endif

    @if (is_string($sourceLabel) && $sourceLabel !== '')
        <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ $sourceLabel }}</p>
    @endif
@endif
</div>
