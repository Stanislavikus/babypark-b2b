@use('App\Enums\AiProcessVersionStatus')
<x-filament::section>
    <div class="overflow-x-auto">
        <table class="w-full">
            <thead>
                <tr>
                    @foreach (['version', 'author', 'changed', 'state'] as $column)
                        <th class="{{ $cell }} font-medium">{{ __('ai.keywords.history.' . $column) }}</th>
                    @endforeach
                    <th class="{{ $cell }}"></th>
                </tr>
            </thead>
            <tbody>
                @forelse ($this->history() as $version)
                    <tr class="{{ $row }}" wire:key="version-{{ $version->id }}">
                        <td class="{{ $cell }} font-medium">{{ __('ai.keywords.version', ['number' => $version->version]) }}</td>
                        <td class="{{ $cell }}">
                            {{ ($version->publisher ?? $version->creator)?->name }},
                            {{ ($version->published_at ?? $version->updated_at)->timezone('Europe/Kyiv')->format('d.m.Y H:i') }}
                        </td>
                        <td class="{{ $cell }}">
                            {{ implode(', ', array_map(fn (string $key): string => __($fields . $key), array_keys($version->settings))) ?: __('ai.keywords.history.as_below') }}
                        </td>
                        <td class="{{ $cell }}">
                            <x-filament::badge :color="$version->status->color()">{{ $version->status->label() }}</x-filament::badge>
                        </td>
                        <td class="{{ $cell }} whitespace-nowrap">
                            @if ($version->status === AiProcessVersionStatus::Archived)
                                {{ ($this->activateVersionAction)(['version' => $version->id]) }}
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr class="{{ $row }}">
                        <td class="{{ $cell }}" colspan="5">{{ __('ai.keywords.history.empty', ['version' => $activeName]) }}</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>
</x-filament::section>
