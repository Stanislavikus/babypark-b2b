@php
  $compact = $compact ?? false;
  $finding = $finding ?? [];
  $destinations = $finding['destinations'] ?? [];
  $actionDestination = collect($destinations)->first(
    fn ($destination): bool => is_array($destination)
      && ! empty($destination['action_url'])
      && ! empty($destination['action_label']),
  );
  $statusMessage = collect($destinations)->first(
    fn ($destination): bool => is_array($destination) && ! empty($destination['status_message']),
  );
@endphp

<div @class(['space-y-2', 'text-sm' => ! $compact]) data-testid="product-channel-readiness-finding">
  @if (! $compact)
    @if (! empty($finding['variant_context']))
      <p class="text-xs text-gray-500 dark:text-gray-400">{{ $finding['variant_context'] }}</p>
    @endif
    @if (! empty($finding['field_context']))
      <p class="text-xs text-gray-500 dark:text-gray-400">{{ $finding['field_context'] }}</p>
    @endif
  @endif

  <p class="{{ $compact ? 'text-xs text-gray-800 dark:text-gray-100' : '' }}">{{ $finding['summary'] ?? '—' }}</p>

  @if (is_array($actionDestination))
    <x-filament::button
      tag="a"
      size="xs"
      color="gray"
      :href="$actionDestination['action_url']"
    >
      {{ $actionDestination['action_label'] }}
    </x-filament::button>
  @elseif (is_array($statusMessage) && ! empty($statusMessage['status_message']))
    <p class="text-xs text-gray-500 dark:text-gray-400">{{ $statusMessage['status_message'] }}</p>
  @endif
</div>
