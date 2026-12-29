@include('filament.pages.ai.partials.process-history', ['fields' => $texts.'.fields.'])

@if ($changes !== [])
    <x-filament::section :heading="__('ai.keywords.compare.title')">
        <div class="overflow-x-auto">
            <table class="w-full">
                <thead>
                    <tr>
                        <th class="{{ $cell }} font-medium">{{ __('ai.keywords.compare.setting') }}</th>
                        <th class="{{ $cell }} font-medium">{{ $activeName }}</th>
                        <th class="{{ $cell }} font-medium">{{ __('ai.keywords.edited_settings') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($changes as $key => $change)
                        <tr class="{{ $row }}">
                            <td class="{{ $cell }}">{{ __($texts.'.fields.'.$key) }}</td>
                            <td class="{{ $cell }}">{{ $change['active'] }}</td>
                            <td class="{{ $cell }} font-medium">{{ $change['edited'] }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </x-filament::section>
@endif
