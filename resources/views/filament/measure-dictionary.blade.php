<div class="bp-measure-dictionary" x-data="{ word: '' }">
    <p class="bp-brand-review-note">{{ __('field_measure.dictionary_help', ['units' => $units, 'spellings' => $spellings]) }}</p>
    <x-filament::input.wrapper prefix-icon="heroicon-m-magnifying-glass">
        <x-filament::input type="search" x-model="word" :placeholder="__('field_measure.dictionary_search')" :aria-label="__('field_measure.dictionary_search')" />
    </x-filament::input.wrapper>
    @foreach ($families as $family => $rows)
        <section x-show="word.trim() === '' || $el.textContent.toLowerCase().includes(word.trim().toLowerCase())">
            <h3>{{ $family }}</h3>
            @foreach ($rows as $row)
                <div x-show="word.trim() === '' || $el.textContent.toLowerCase().includes(word.trim().toLowerCase())">
                    <strong>{{ $row['name'] }}</strong>
                    <span class="bp-measure-words">@foreach ($row['words'] as $word)<span>{{ $word }}</span> @endforeach</span>
                </div>
            @endforeach
        </section>
    @endforeach
</div>
