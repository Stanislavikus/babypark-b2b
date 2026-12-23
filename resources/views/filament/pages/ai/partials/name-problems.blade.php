<div class="flex flex-wrap gap-2">
    @forelse ($result->problems as ['problem' => $problem, 'detail' => $detail])
        @continue(($short ?? false) && ! $problem->isMissingData())
        <x-filament::badge class="w-fit" :color="$problem->isMissingData() ? 'danger' : 'warning'">
            {{ $problem->label() }}{{ $detail === '' ? '' : ': ' . ($problem === \App\Enums\AiNameProblem::NoField ? ($this->fields()[$detail] ?? $detail) : $detail) }}
        </x-filament::badge>
    @empty
        <x-filament::badge class="w-fit" color="success">{{ __('ai.names.states.ready') }}</x-filament::badge>
    @endforelse
</div>
