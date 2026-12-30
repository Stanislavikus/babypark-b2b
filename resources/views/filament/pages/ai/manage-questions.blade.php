@use('App\Enums\AiProcessVersionStatus')
@use('App\Enums\BuyerVoiceSource')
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
            $wanted = $this->wanted();
            ['rows' => $rows, 'counts' => $counts, 'pages' => $pages] = $this->table();
        @endphp
        @if ($wanted !== [])
            <x-filament::section :heading="__('ai.questions.fill.title')" :description="__('ai.questions.fill.about')">
                <div class="overflow-x-auto">
                    <table class="w-full">
                        <thead>
                            <tr>
                                @foreach (['field', 'question', 'products'] as $column)
                                    <th class="{{ $cell }} font-medium">{{ __('ai.questions.fill.' . $column) }}</th>
                                @endforeach
                                <th class="{{ $cell }}"></th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($wanted as $code => $item)
                                <tr class="{{ $row }}" wire:key="wanted-{{ md5($code) }}">
                                    <td class="{{ $cell }} font-medium">
                                        {{ $item['label'] }}
                                        @if ($item['is_safety'])
                                            <x-filament::badge class="w-fit" color="warning">{{ __('ai.questions.fill.safety') }}</x-filament::badge>
                                        @endif
                                    </td>
                                    <td class="{{ $cell }}">{{ $item['question'] }}</td>
                                    <td class="{{ $cell }}">{{ count($item['products']) }}</td>
                                    <td class="{{ $cell }} text-right">
                                        @if ($item['is_field'])
                                            {{ ($this->fillFactAction)(['code' => $code]) }}
                                        @else
                                            <span class="{{ $muted }}">{{ __('ai.questions.fill.no_field') }}</span>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </x-filament::section>
        @endif

        @include('filament.pages.ai.partials.buyer-voice-trial')
        @include('filament.pages.ai.partials.buyer-voice-filters')
        <x-filament::section :heading="__('ai.reviews.table.title')">
            <div class="overflow-x-auto">
                <table class="w-full">
                    <thead>
                        <tr>
                            <th class="{{ $cell }} font-medium">{{ __('ai.reviews.table.product') }}</th>
                            @foreach ([BuyerVoiceStatus::Shown, BuyerVoiceStatus::Missing, BuyerVoiceStatus::Asks] as $status)
                                <th class="{{ $cell }} font-medium">{{ __('ai.questions.status.' . $status->value) }}</th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($rows as $item)
                            <tr class="{{ $row }}" wire:key="product-{{ $item['id'] }}">
                                <td class="{{ $cell }} font-medium"><x-filament::link :href="ProductResource::getUrl('edit', ['record' => $item['id']])">{{ $item['name'] }}</x-filament::link></td>
                                <td class="{{ $cell }}">{{ count($item['questions']->having(BuyerVoiceStatus::Shown)) }}</td>
                                <td class="{{ $cell }}">
                                    <div class="flex flex-wrap gap-1">
                                        @foreach (array_unique(array_map(fn (array $question): string => $question['missing'] ?: $this->in($question['question'], $locale), $item['questions']->having(BuyerVoiceStatus::Missing))) as $missing)
                                            <x-filament::badge color="danger">{{ $missing }}</x-filament::badge>
                                        @endforeach
                                    </div>
                                </td>
                                <td class="{{ $cell }}">
                                    <div class="flex flex-wrap gap-1">
                                        @foreach ([...$item['questions']->having(BuyerVoiceStatus::Asks), ...$item['questions']->having(BuyerVoiceStatus::Outdated)] as $question)
                                            <x-filament::badge color="warning">{{ $this->in($question['question'], $locale) }}</x-filament::badge>
                                        @endforeach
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
                            @php ['active' => $active, 'edited' => $edited] = $chosen; @endphp
                            @include('filament.pages.ai.partials.buyer-voice-product')
                            <dl class="grid grid-cols-2 gap-4 sm:grid-cols-4">
                                @foreach ([BuyerVoiceStatus::Shown, BuyerVoiceStatus::Missing, BuyerVoiceStatus::Asks, BuyerVoiceStatus::Skipped] as $status)
                                    <div>
                                        <dt class="{{ $muted }}">{{ __('ai.questions.status.' . $status->value) }}</dt>
                                        <dd class="text-2xl font-bold">{{ count($edited->having($status)) }}</dd>
                                        <dd class="text-xs text-gray-600 dark:text-gray-400">{{ __('ai.keywords.result.was', ['count' => count($active->having($status))]) }}</dd>
                                    </div>
                                @endforeach
                            </dl>
                            <ul>
                                @forelse ($edited->items as $item)
                                    <li class="{{ $row }} py-3" wire:key="question-{{ md5($item['key']) }}">
                                        <div class="flex items-start justify-between gap-3">
                                            <span class="font-semibold">{{ $this->in($item['question'], $locale) }}</span>
                                            <x-filament::badge class="shrink-0" :color="$item['status']->color()">{{ __('ai.questions.status.' . $item['status']->value) }}</x-filament::badge>
                                        </div>
                                        @if (in_array($item['status'], [BuyerVoiceStatus::Shown, BuyerVoiceStatus::Asks], true))
                                            <p>{{ $this->in($item['answer'], $locale) }}</p>
                                        @endif
                                        <p class="{{ $muted }}">
                                            {{ match (true) {
                                                $item['status'] === BuyerVoiceStatus::Skipped => __('ai.questions.skipped'),
                                                $item['status'] === BuyerVoiceStatus::Missing => $edited->reason($item),
                                                $item['source'] === BuyerVoiceSource::Experience => __('buyer_voice.panel.answer_said'),
                                                $item['facts'] !== [] => __('buyer_voice.answer_from', ['fields' => implode(', ', $item['facts'])]),
                                                default => '',
                                            } }}
                                        </p>
                                    </li>
                                @empty
                                    <li>{{ __('ai.questions.nothing') }}</li>
                                @endforelse
                            </ul>
                        @endif
                        @include('filament.pages.ai.partials.buyer-voice-plan')
                    </div>
                </x-filament::section>
            </div>
        </div>
    @endif
</x-filament-panels::page>
