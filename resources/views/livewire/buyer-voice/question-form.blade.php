<div class="flex flex-col gap-3 py-3">
    <label class="flex flex-col gap-1 font-medium">
        {{ __('buyer_voice.panel.question') }}
        <x-filament::input.wrapper :valid="! $errors->has('question')"><x-filament::input type="text" wire:model="question" /></x-filament::input.wrapper>
        @error('question') <span class="font-normal text-danger-600">{{ $message }}</span> @enderror
    </label>
    <label class="flex flex-col gap-1 font-medium">
        {{ __('buyer_voice.panel.answer') }}
        <x-filament::input.wrapper :valid="! $errors->has('answer')"><textarea wire:model="answer" rows="3" class="block w-full border-none bg-transparent px-3 py-1.5 text-base text-gray-950 focus:ring-0 sm:text-sm dark:text-white"></textarea></x-filament::input.wrapper>
        @error('answer') <span class="font-normal text-danger-600">{{ $message }}</span> @enderror
        <span class="font-normal text-gray-600 dark:text-gray-400">{{ __($editing === 'new' ? 'buyer_voice.panel.answer_new_hint' : 'buyer_voice.panel.answer_hint') }}</span>
    </label>
    <div class="flex gap-2">
        <x-filament::button size="sm" wire:click="save">{{ __('buyer_voice.panel.save') }}</x-filament::button>
        <x-filament::button color="gray" size="sm" wire:click="stop">{{ __('buyer_voice.panel.cancel') }}</x-filament::button>
    </div>
</div>
