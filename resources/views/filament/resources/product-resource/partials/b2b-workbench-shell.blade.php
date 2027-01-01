@php
    $activeTab = $activeTab ?? 'products';
@endphp

<nav
    class="relative flex items-end gap-0 border-b border-gray-200 ps-2 dark:border-white/10"
    aria-label="{{ __('products.b2b_workbench.title') }}"
    data-testid="b2b-workbench-shell"
>
    @if ($activeTab === 'products')
        <span
            @class([
                'relative -mb-px rounded-t-xl border px-5 py-2 text-sm font-medium transition',
                'z-10 border-gray-200 border-b-white bg-white text-primary-600 shadow-sm dark:border-white/10 dark:border-b-gray-900 dark:bg-gray-900 dark:text-primary-400',
            ])
            data-testid="b2b-workbench-tab-products"
        >
            {{ __('products.b2b_workbench.tabs.products') }}
        </span>
    @else
        <a
            href="{{ $productsUrl }}"
            @class([
                'relative -mb-px rounded-t-xl border px-5 py-2 text-sm font-medium transition',
                'border-transparent bg-gray-50/80 text-gray-500 hover:border-gray-200 hover:bg-gray-100 hover:text-gray-800 dark:bg-white/5 dark:text-gray-400 dark:hover:border-white/10 dark:hover:bg-white/10 dark:hover:text-gray-200',
            ])
            data-testid="b2b-workbench-tab-products"
        >
            {{ __('products.b2b_workbench.tabs.products') }}
        </a>
    @endif

    @if ($canAccessCategories ?? false)
        <a
            href="{{ $categoriesUrl }}"
            @class([
                'relative -mb-px -ms-px rounded-t-xl border px-5 py-2 text-sm font-medium transition',
                'z-10 border-gray-200 border-b-white bg-white text-primary-600 shadow-sm dark:border-white/10 dark:border-b-gray-900 dark:bg-gray-900 dark:text-primary-400' => $activeTab === 'categories',
                'border-transparent bg-gray-50/80 text-gray-500 hover:border-gray-200 hover:bg-gray-100 hover:text-gray-800 dark:bg-white/5 dark:text-gray-400 dark:hover:border-white/10 dark:hover:bg-white/10 dark:hover:text-gray-200' => $activeTab !== 'categories',
            ])
            data-testid="b2b-workbench-tab-categories"
        >
            {{ __('products.b2b_workbench.tabs.categories') }}
        </a>
    @endif

    @if ($canAccessAttributes ?? false)
        <a
            href="{{ $attributesUrl }}"
            @class([
                'relative -mb-px -ms-px rounded-t-xl border px-5 py-2 text-sm font-medium transition',
                'z-10 border-gray-200 border-b-white bg-white text-primary-600 shadow-sm dark:border-white/10 dark:border-b-gray-900 dark:bg-gray-900 dark:text-primary-400' => $activeTab === 'attributes',
                'border-transparent bg-gray-50/80 text-gray-500 hover:border-gray-200 hover:bg-gray-100 hover:text-gray-800 dark:bg-white/5 dark:text-gray-400 dark:hover:border-white/10 dark:hover:bg-white/10 dark:hover:text-gray-200' => $activeTab !== 'attributes',
            ])
            data-testid="b2b-workbench-tab-attributes"
        >
            {{ __('products.b2b_workbench.tabs.attributes') }}
        </a>
    @endif
</nav>