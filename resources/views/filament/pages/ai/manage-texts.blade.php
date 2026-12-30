@use('App\Enums\AiProcessVersionStatus')
<x-filament-panels::page>
    @php
        $levels = $this->levels();
        $isPlatform = $this->levelWorkspace() === null;
        $activeVersion = $this->version(AiProcessVersionStatus::Active);
        $draft = $this->version(AiProcessVersionStatus::Draft);
        $changes = $this->changes();
        $activeName = $activeVersion === null
            ? ($isPlatform ? __('ai.keywords.built_in') : __('ai.keywords.level_platform'))
            : __('ai.keywords.version', ['number' => $activeVersion->version]);
        $cell = 'px-3 py-2 text-left align-top text-sm';
        $row = 'border-t border-gray-200 dark:border-gray-700';
    @endphp

    @include('filament.pages.ai.partials.process-status', ['note' => __('ai.texts.free')])

    <x-filament::tabs>
        @foreach (['settings', 'versions'] as $name)
            <x-filament::tabs.item :active="$tab === $name" wire:click="$set('tab', '{{ $name }}')">
                {{ __('ai.keywords.tabs.' . $name) }}
            </x-filament::tabs.item>
        @endforeach
    </x-filament::tabs>

    @if ($tab === 'versions')
        @include('filament.pages.ai.partials.process-history', ['fields' => 'ai.texts.fields.'])
    @else
        <x-filament::section :heading="__('ai.texts.order.title')" :description="__('ai.texts.order.hint')" compact>
            <ol class="flex flex-wrap items-center gap-2 text-sm">
                @foreach (['product', 'brand', 'category', 'channel', 'shop', 'platform'] as $level)
                    <li class="flex items-center gap-2">
                        <span class="rounded-md bg-gray-100 px-2 py-1 font-medium dark:bg-gray-800">{{ $loop->iteration }}. {{ __('ai.texts.levels.' . $level) }}</span>
                        @unless ($loop->last)
                            <x-filament::icon icon="heroicon-m-chevron-right" class="h-4 w-4 text-gray-400" />
                        @endunless
                    </li>
                @endforeach
            </ol>
        </x-filament::section>
        {{ $this->form }}
    @endif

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
                                <td class="{{ $cell }}">{{ __('ai.texts.fields.' . $key) }}</td>
                                <td class="{{ $cell }}">{{ $change['active'] }}</td>
                                <td class="{{ $cell }} font-medium">{{ $change['edited'] }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </x-filament::section>
    @endif
</x-filament-panels::page>
