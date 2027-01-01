<x-filament-panels::page>
    <div class="space-y-2">
        @include('filament.resources.product-resource.partials.b2b-workbench-shell', [
            'activeTab' => 'products',
            'canAccessCategories' => $this->b2bWorkbenchCanAccessCategories(),
            'canAccessAttributes' => $this->b2bWorkbenchCanAccessAttributes(),
            'categoriesUrl' => $this->b2bWorkbenchCategoriesUrl(),
            'attributesUrl' => $this->b2bWorkbenchAttributesUrl(),
            'productsUrl' => $this->b2bWorkbenchProductsUrl(),
        ])

        {{ $this->table }}
    </div>
</x-filament-panels::page>