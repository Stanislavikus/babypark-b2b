@if (count($report->languages) > 1)
    <div class="flex flex-wrap gap-1.5" role="group" aria-label="{{ __('buyer_voice.language') }}">
        @foreach ($report->languages as $code)
            <button
                type="button"
                wire:click="choose('{{ $code }}')"
                aria-pressed="{{ $language === $code ? 'true' : 'false' }}"
                class="rounded-md px-2.5 py-1 text-sm font-medium {{ $language === $code ? 'bg-primary-600 text-white' : 'bg-gray-100 text-gray-700 hover:bg-gray-200 dark:bg-gray-800 dark:text-gray-300' }}"
            >{{ \Illuminate\Support\Facades\Lang::has('ai.language.'.$code) ? __('ai.language.'.$code) : mb_strtoupper($code) }}</button>
        @endforeach
    </div>
@endif
