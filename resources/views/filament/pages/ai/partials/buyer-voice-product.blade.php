<label class="flex flex-col gap-1 font-medium">
    {{ __('ai.keywords.product') }}
    <x-filament::input.wrapper>
        <x-filament::input.select wire:model.live="product">
            @foreach ($this->products() as $id => $name)
                <option value="{{ $id }}" @selected($id === $this->productKey())>{{ $name }}</option>
            @endforeach
        </x-filament::input.select>
    </x-filament::input.wrapper>
</label>
