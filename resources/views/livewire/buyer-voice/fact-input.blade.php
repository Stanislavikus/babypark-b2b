@use('App\Enums\AttributeDataType')
{{-- One characteristic the answer waits for. --}}
<div wire:keydown.enter.prevent="fillFact('{{ $code }}')" class="flex flex-col gap-2" wire:key="fact-{{ $code }}">
    <label class="flex flex-col gap-1 font-medium">
        {{ $definition->localizedLabel(app()->getLocale()) }}
        <x-filament::input.wrapper :valid="! $errors->has('values.'.$code)">
            @if ($definition->data_type === AttributeDataType::Boolean)
                <x-filament::input.select wire:model="values.{{ $code }}">
                    <option value="">—</option>
                    <option value="1">{{ __('ai.keywords.yes') }}</option>
                    <option value="0">{{ __('ai.keywords.no') }}</option>
                </x-filament::input.select>
            @elseif (in_array($definition->data_type, [AttributeDataType::Select, AttributeDataType::MultiSelect], true))
                <x-filament::input.select wire:model="values.{{ $code }}" :multiple="$definition->data_type === AttributeDataType::MultiSelect">
                    @if ($definition->data_type === AttributeDataType::Select)
                        <option value="">—</option>
                    @endif
                    @foreach ((array) ($definition->validation_rules['options'] ?? []) as $option)
                        <option value="{{ $option['code'] }}">{{ $option['labels'][app()->getLocale()] ?? $option['labels']['uk'] ?? $option['code'] }}</option>
                    @endforeach
                </x-filament::input.select>
            @else
                <x-filament::input type="text" :inputmode="$definition->data_type === AttributeDataType::Text ? 'text' : 'decimal'" wire:model="values.{{ $code }}" />
            @endif
        </x-filament::input.wrapper>
        @error('values.'.$code) <span class="font-normal text-danger-600">{{ $message }}</span> @enderror
    </label>
    <div><x-filament::button size="sm" wire:click="fillFact('{{ $code }}')">{{ __('buyer_voice.panel.fact_save') }}</x-filament::button></div>
</div>
