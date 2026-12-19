<div class="space-y-4 text-sm">
  @foreach (($row['findings'] ?? []) as $finding)
    @include('filament.pages.sync.partials.product-channel-readiness-finding', [
      'finding' => $finding,
      'compact' => false,
    ])
  @endforeach
</div>
