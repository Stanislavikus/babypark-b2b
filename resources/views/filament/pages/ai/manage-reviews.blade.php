@use('App\Enums\AiProcessVersionStatus')
@use('App\Enums\BuyerVoiceStatus')
@use('App\Filament\Resources\ProductResource')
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
        $muted = 'text-sm text-gray-600 dark:text-gray-400';
        $row = 'border-t border-gray-200 dark:border-gray-700';
        $texts = $this->texts();
        $locale = $this->locale();
    @endphp

    @include('filament.pages.ai.partials.buyer-voice-head')

    @if ($tab === 'test')
        @php
            $comparison = $this->comparison();
            ['rows' => $rows, 'counts' => $counts, 'pages' => $pages] = $this->table();
        @endphp
        @include('filament.pages.ai.partials.buyer-voice-trial')

        @if ($changes !== [])
            <x-filament::section :heading="__('ai.reviews.compare.title')">
                <dl class="flex flex-wrap gap-x-12 gap-y-4">
                    @foreach (['ready', 'lost', 'shorter', 'asks'] as $name)
                        <div>
                            <dt class="{{ $muted }}">{{ __('ai.reviews.compare.' . $name) }}</dt>
                            <dd class="text-2xl font-bold">{{ $comparison[$name] }}</dd>
                            @if ($name === 'ready')
                                <dd class="text-xs text-gray-600 dark:text-gray-400">{{ __('ai.keywords.result.was', ['count' => $comparison['was']]) }}</dd>
                            @endif
                        </div>
                    @endforeach
                </dl>
                <p class="pt-4 {{ $muted }}">{{ __('ai.reviews.compare.hint', ['count' => $counts['all']]) }}</p>
            </x-filament::section>
        @endif

        @include('filament.pages.ai.partials.buyer-voice-filters')
        <x-filament::section :heading="__('ai.reviews.table.title')">
            <div class="overflow-x-auto">
                <table class="w-full">
                    <thead>
                        <tr>
                            @foreach (['product', 'active', 'draft', 'why'] as $column)
                                <th class="{{ $cell }} font-medium">{{ __('ai.reviews.table.' . $column) }}</th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($rows as $item)
                            @php $gone = $this->gone($item['active'], $item['edited']); @endphp
                            <tr class="{{ $row }}" wire:key="model-{{ $item['id'] ?? $loop->index }}">
                                <td class="{{ $cell }} font-medium">
                                    @if ($item['id'] === null)
                                        {{ $item['name'] }}
                                    @else
                                        <x-filament::link :href="ProductResource::getUrl('edit', ['record' => $item['id']])">{{ $item['name'] }}</x-filament::link>
                                    @endif
                                </td>
                                @foreach (['active', 'edited'] as $version)
                                    <td class="{{ $cell }}">
                                        {{ $item[$version]->isReady() ? __('ai.reviews.table.statements', ['count' => count($item[$version]->having(BuyerVoiceStatus::Shown))]) : __('ai.reviews.table.nothing') }}
                                    </td>
                                @endforeach
                                <td class="{{ $cell }}">
                                    <div class="flex flex-wrap gap-1">
                                        @if ($item['edited']->needsPerson())
                                            <x-filament::badge color="warning">{{ BuyerVoiceStatus::Asks->label() }}</x-filament::badge>
                                        @endif
                                        @if (! $item['edited']->isReady())
                                            <span>{{ $this->obstacle($item['edited']) }}</span>
                                        @elseif ($gone !== [])
                                            @foreach ($gone as $lost)
                                                <x-filament::badge color="gray">{{ $lost['text'] }}: {{ $lost['why'] }}</x-filament::badge>
                                            @endforeach
                                        @elseif (! $item['edited']->needsPerson())
                                            <x-filament::badge color="success">{{ __('ai.reviews.table.ready') }}</x-filament::badge>
                                        @endif
                                    </div>
                                </td>
                            </tr>
                        @empty
                            <tr class="{{ $row }}"><td class="{{ $cell }}" colspan="4">{{ __('buyer_voice.nothing_collected') }}</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @include('filament.pages.ai.partials.buyer-voice-pages')
        </x-filament::section>
    @elseif ($tab === 'versions')
        @include('filament.pages.ai.partials.buyer-voice-versions')
    @else
        <div class="grid grid-cols-1 items-start gap-6 lg:grid-cols-2">
            <div class="flex min-w-0 flex-col gap-4">{{ $this->form }}</div>
            <div class="min-w-0 lg:sticky lg:top-20">
                <x-filament::section :heading="__('ai.keywords.result.title')">
                    <div class="flex flex-col gap-5 text-sm">
                        @php $chosen = $this->chosen(); @endphp
                        @if ($chosen === null)
                            <p>{{ __('buyer_voice.nothing_collected') }}</p>
                        @else
                            @php
                                ['active' => $active, 'edited' => $edited] = $chosen;
                                $html = $edited->html($locale);
                                $asks = $edited->having(BuyerVoiceStatus::Asks);
                                $gone = $this->gone($active, $edited);
                            @endphp
                            @include('filament.pages.ai.partials.buyer-voice-product')
                            <dl class="grid grid-cols-2 gap-4 sm:grid-cols-4">
                                @foreach ([BuyerVoiceStatus::Shown, BuyerVoiceStatus::Few, BuyerVoiceStatus::Skipped, BuyerVoiceStatus::Asks] as $status)
                                    <div>
                                        <dt class="{{ $muted }}">{{ $status->label() }}</dt>
                                        <dd class="text-2xl font-bold">{{ count($edited->having($status)) }}</dd>
                                        <dd class="text-xs text-gray-600 dark:text-gray-400">{{ __('ai.keywords.result.was', ['count' => count($active->having($status))]) }}</dd>
                                    </div>
                                @endforeach
                            </dl>
                            @if ($html === '')
                                <p class="rounded-lg bg-warning-50 p-3 text-warning-800 dark:bg-warning-950 dark:text-warning-200">{{ $this->obstacle($edited) ?? __('buyer_voice.no_headings') }}</p>
                            @else
                                <div class="fi-prose max-w-none rounded-xl border border-gray-200 p-4 dark:border-gray-700" lang="{{ $locale }}">{{ str($html)->sanitizeHtml()->toHtmlString() }}</div>
                            @endif
                            @if ($asks !== [])
                                <p class="rounded-lg bg-warning-50 p-3 text-warning-800 dark:bg-warning-950 dark:text-warning-200">
                                    <strong>{{ BuyerVoiceStatus::Asks->label() }}:</strong>
                                    {{ implode(', ', array_map(fn (array $item): string => ($item['texts'][$locale] ?? reset($item['texts'])) . ' (' . $item['count'] . ')', $asks)) }}
                                </p>
                            @endif
                            @if ($gone !== [])
                                <div>
                                    <h3 class="font-semibold">{{ __('ai.keywords.result.gone', ['count' => count($gone)]) }}</h3>
                                    <ul>
                                        @foreach ($gone as $item)
                                            <li class="{{ $row }} flex flex-wrap justify-between gap-2 py-2">
                                                <span><span class="font-bold text-danger-700 dark:text-danger-400">−</span> {{ $item['text'] }}</span>
                                                <span class="{{ $muted }}">{{ $item['why'] }}</span>
                                            </li>
                                        @endforeach
                                    </ul>
                                </div>
                            @endif
                            <details>
                                <summary class="cursor-pointer font-medium">{{ __('ai.reviews.why.title') }}</summary>
                                <ul class="pt-2">
                                    <li class="flex justify-between gap-3 py-1.5"><span>{{ __('ai.reviews.why.reviews') }}</span><strong>{{ $edited->insight->reviews }}</strong></li>
                                    <li class="{{ $row }} flex justify-between gap-3 py-1.5"><span>{{ __('ai.reviews.why.shops') }}</span><strong>{{ $edited->insight->shops }}</strong></li>
                                    @foreach ($edited->statements as $item)
                                        <li class="{{ $row }} flex justify-between gap-3 py-1.5">
                                            <span>{{ $item['texts'][$locale] ?? reset($item['texts']) }}<span class="block {{ $muted }}">{{ $item['status']->label() }}</span></span>
                                            <strong>{{ $item['count'] }}</strong>
                                        </li>
                                    @endforeach
                                </ul>
                            </details>
                        @endif
                        @include('filament.pages.ai.partials.buyer-voice-plan')
                    </div>
                </x-filament::section>
            </div>
        </div>
    @endif
</x-filament-panels::page>
