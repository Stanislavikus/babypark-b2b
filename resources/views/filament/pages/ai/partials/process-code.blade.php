<div class="space-y-5 text-sm" data-testid="process-code">
  <section class="space-y-2">
    <h3 class="font-medium text-gray-950 dark:text-white">{{ __('ai.code.how') }}</h3>
    <ol class="list-decimal space-y-1 pl-5 text-gray-700 dark:text-gray-200">
      @foreach (explode('|', __('ai.code.steps.'.$process)) as $step)
        <li>{{ $step }}</li>
      @endforeach
    </ol>
  </section>

  <dl class="grid grid-cols-[12rem_1fr] gap-x-3 gap-y-1 rounded-lg bg-gray-50 px-3 py-2 dark:bg-white/5">
    <dt class="text-gray-500 dark:text-gray-400">{{ __('ai.code.release') }}</dt>
    <dd>
      @if ($release === null)
        {{ __('ai.code.no_release') }}
      @else
        <a href="{{ config('app.source_url') }}/commit/{{ $release['commit'] }}" target="_blank" rel="noopener" class="font-mono text-primary-600 underline dark:text-primary-400">{{ substr($release['commit'], 0, 8) }}</a>
        · {{ $release['at']->format('d.m.Y H:i') }}
      @endif
    </dd>
    <dt class="text-gray-500 dark:text-gray-400">{{ __('ai.code.rules') }}</dt>
    <dd>
      @forelse ($versions as $version)
        <span class="block">{{ __($version->workspace_id === null ? 'ai.code.rules_platform' : 'ai.code.rules_workspace', ['number' => $version->version, 'date' => $version->published_at?->timezone(config('app.timezone'))->format('d.m.Y H:i') ?? '—']) }}</span>
      @empty
        {{ __('ai.code.built_in') }}
      @endforelse
    </dd>
  </dl>

  <section class="space-y-2">
    <h3 class="font-medium text-gray-950 dark:text-white">{{ __('ai.code.files') }}</h3>
    <div class="divide-y divide-gray-200 rounded-lg border border-gray-200 dark:divide-white/10 dark:border-white/10">
      @foreach ($files as $file)
        <details class="group" wire:key="code-{{ $file['path'] }}">
          <summary class="flex cursor-pointer items-start gap-2 px-3 py-2 hover:bg-gray-50 dark:hover:bg-white/5">
            <x-filament::icon icon="heroicon-m-chevron-right" class="mt-0.5 size-4 shrink-0 text-gray-400 transition group-open:rotate-90" />
            <span class="min-w-0 flex-1">
              <span class="font-medium text-gray-950 dark:text-white">{{ basename($file['path']) }}</span>
              <span class="text-xs text-gray-500 dark:text-gray-400">{{ trans_choice('ai.code.lines', $file['lines'], ['count' => $file['lines']]) }}</span>
              @if ($file['purpose'] !== '')
                <span class="block text-xs text-gray-600 dark:text-gray-300">{{ $file['purpose'] }}</span>
              @endif
            </span>
          </summary>
          <div class="border-t border-gray-200 dark:border-white/10">
            <p class="flex flex-wrap justify-between gap-2 px-3 py-2 text-xs text-gray-500 dark:text-gray-400">
              <span class="font-mono">{{ $file['path'] }}</span>
              @if ($file['url'] !== null)
                <a href="{{ $file['url'] }}" target="_blank" rel="noopener" class="text-primary-600 underline dark:text-primary-400">{{ __('ai.code.open_github') }}</a>
              @endif
            </p>
            <pre class="max-h-[32rem] overflow-auto bg-gray-50 px-3 py-2 font-mono text-xs leading-5 text-gray-900 dark:bg-black/30 dark:text-gray-100"><code>{{ $file['code'] }}</code></pre>
          </div>
        </details>
      @endforeach
    </div>
  </section>
</div>
