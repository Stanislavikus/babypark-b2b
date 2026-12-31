@use('App\Enums\AttributeScope')
@use('App\Filament\Resources\FieldDefinitionResource')
<div @class(['bp-brand-review bp-measure', 'is-empty' => $field === null, 'is-opened' => $isOpened, 'is-embedded' => $isEmbedded]) @if (! $isEmbedded) x-on:keydown.escape.window="if ($el.classList.contains('is-opened') && ! document.querySelector('.fi-modal-open')) $wire.close()" @endif>
    @if ($field !== null)
        {{-- Marks the row whose field is open here. --}}
        <style>.bp-measure-row[wire\:key$="{{ $field->id }}"] > td { background: color-mix(in oklab, var(--primary-500) 10%, transparent); }</style>
        <section aria-label="{{ __('field_card.title') }}" wire:key="measure-{{ $field->id }}">
            @if (! $isEmbedded)<header class="bp-brand-review-top">
                <span>{{ __('field_measure.number', ['position' => $position, 'total' => $total]) }}</span>
                <x-filament::icon-button icon="heroicon-o-chevron-left" color="gray" wire:click="step(-1)" :label="__('field_measure.previous')" />
                <x-filament::icon-button icon="heroicon-o-chevron-right" color="gray" wire:click="step(1)" :label="__('field_measure.next')" />
                <x-filament::icon-button icon="heroicon-o-x-mark" color="gray" wire:click="close" :label="__('field_measure.close')" />
            </header>@endif

            <div class="bp-brand-review-body">
                <div class="bp-measure-name">
                    <h2>{{ $field->localizedLabel() }}</h2>
                    <div>
                        @if ($symbol !== null)<strong>{{ $symbol }}</strong>@endif
                        @if ($origin !== null)<x-filament::badge :color="$origin->getColor()">{{ $origin->getLabel() }}</x-filament::badge>@endif
                        @if ($field->is_safety)<x-filament::badge color="danger" icon="heroicon-m-shield-check">{{ __('field_measure.safety') }}</x-filament::badge>@endif
                    </div>
                    <p class="bp-brand-review-note">
                        {{ __('field_card.origin') }}: {{ FieldDefinitionResource::originLabel($field) }} · {{ $field->data_type->label() }} · <code>{{ $field->code }}</code>
                    </p>
                </div>

                @if (! $canEdit)
                    <p class="bp-measure-verdict is-differ">
                        <x-filament::icon icon="heroicon-m-lock-closed" />
                        {{ __(match ($field->scope) {
                            AttributeScope::System => 'field_measure.read_only_system',
                            AttributeScope::PlatformLibrary => 'field_measure.read_only_platform',
                            default => 'field_measure.read_only',
                        }) }}
                    </p>
                @endif

                @if ($suggested !== [])
                    <fieldset>
                        <legend><span>{{ __('field_measure.suggested') }}</span></legend>
                        <div class="bp-measure-words">
                            @foreach ($suggested as $id => $name)
                                <x-filament::button color="gray" size="sm" wire:click="choose('{{ $id }}')">{{ $name }}</x-filament::button>
                            @endforeach
                        </div>
                    </fieldset>
                @endif

                {{ $this->form }}

                @if ($symbol !== null)
                    <fieldset>
                        <legend><span>{{ __('field_measure.check') }}</span></legend>
                        <div class="bp-measure-check">
                            <label>
                                <span>{{ __('field_measure.first') }}</span>
                                <x-filament::input.wrapper :suffix="$symbol">
                                    <x-filament::input type="text" inputmode="decimal" maxlength="20" wire:model.live.debounce.400ms="first" />
                                </x-filament::input.wrapper>
                            </label>
                            <label>
                                <span>{{ __('field_measure.second') }}</span>
                                <span class="bp-measure-pair">
                                    <x-filament::input.wrapper>
                                        <x-filament::input type="text" inputmode="decimal" maxlength="20" wire:model.live.debounce.400ms="second" />
                                    </x-filament::input.wrapper>
                                    <x-filament::input.wrapper>
                                        <x-filament::input.select wire:model.live="secondUnit" :aria-label="__('field_measure.unit')">
                                            @foreach ($units as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach
                                        </x-filament::input.select>
                                    </x-filament::input.wrapper>
                                </span>
                            </label>
                        </div>
                        @if ($verdict !== null)
                            <p class="bp-measure-verdict is-{{ $verdict['is'] }}" role="status">
                                <x-filament::icon :icon="$verdict['is'] === 'differ' ? 'heroicon-m-exclamation-triangle' : 'heroicon-m-check-circle'" />
                                {{ __('field_measure.'.$verdict['is'], ['percent' => $verdict['percent']]) }}
                            </p>
                        @endif
                        <p class="bp-brand-review-note">{{ __('field_measure.check_help') }}</p>
                    </fieldset>

                    <fieldset>
                        <legend><span>{{ __('field_measure.written') }}</span></legend>
                        <div class="bp-measure-words">
                            @foreach (array_slice($spellings, 0, 14) as $word)<span>{{ $word }}</span>@endforeach
                            @if (count($spellings) > 14)<em>{{ __('field_measure.written_more', ['count' => count($spellings) - 14]) }}</em>@endif
                        </div>
                        <p class="bp-brand-review-note">{{ __('field_measure.written_help') }}</p>
                    </fieldset>
                @endif

                <fieldset>
                    <legend><span>{{ __('field_card.usage') }}</span></legend>
                    <p class="bp-brand-review-note">{{ __('field_card.filled') }}: {{ __('field_card.filled_count', ['count' => $usage['filled']]) }}</p>
                    <p class="bp-brand-review-note">{{ __('field_card.types') }}:
                        {{ $usage['types'] === [] ? __('field_card.types_none') : implode(', ', array_slice($usage['types'], 0, 6)) }}{{ count($usage['types']) > 6 ? ' '.__('field_card.more', ['count' => count($usage['types']) - 6]) : '' }}
                    </p>
                    @if ($this->archiveAction->isVisible())<div>{{ $this->archiveAction }}</div>@endif
                </fieldset>
            </div>

            @if ($canSave)
                <footer class="bp-brand-review-foot">
                    <div>
                        <x-filament::button wire:click="save" wire:target="save">{{ __('field_measure.save') }}</x-filament::button>
                    </div>
                </footer>
            @endif
        </section>
    @endif
    <x-filament-actions::modals />
</div>
