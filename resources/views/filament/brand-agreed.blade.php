<div class="bp-brand-agreed-list">
    <table>
        <thead><tr><th scope="col">{{ __('brand_card.brand') }}</th><th scope="col">{{ __('brand_card.country_column') }}</th><th scope="col">{{ __('brand_card.website_column') }}</th></tr></thead>
        <tbody>
            @foreach ($brands as $brand)
                @php($values = \App\Services\Catalog\Brands\BrandProposals::values($brand, $brand->lookup))
                <tr>
                    <th scope="row">{{ $brand->name }}</th>
                    <td>{{ isset($values['country_code']) ? \App\Filament\Resources\BrandResource\Support\BrandLookupUi::country($values['country_code']) : __('brand_card.already_filled') }}</td>
                    <td>@isset($values['website_url'])<a href="{{ $values['website_url'] }}" target="_blank" rel="noopener noreferrer">{{ \App\Filament\Resources\BrandResource\Support\BrandLookupUi::site($values['website_url']) }}</a>@else{{ __('brand_card.already_filled') }}@endisset</td>
                </tr>
            @endforeach
        </tbody>
    </table>
</div>
