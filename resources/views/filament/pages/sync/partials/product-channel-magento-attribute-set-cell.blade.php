@php
    $presentation = $presentation ?? null;
@endphp

<div class="whitespace-normal break-words">
@if ($presentation === null)
    <span class="text-sm text-gray-500">{{ __('product_channels.workbench.classification.not_selected') }}</span>
@else
    @php
        $name = $presentation['attribute_set_name'] ?? null;
        $sourceLabel = $presentation['attribute_set_source_label'] ?? null;
    @endphp

    @if (! is_string($name) || $name === '')
        <span class="text-sm text-gray-500">{{ __('product_channels.workbench.classification.not_selected') }}</span>
    @else
        <span class="text-sm text-gray-800 dark:text-gray-100">{{ $name }}</span>
    @endif

    @if (is_string($sourceLabel) && $sourceLabel !== '')
        <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ $sourceLabel }}</p>
    @endif
@endif
</div>
