@php
    $activeView = $activeView ?? 'publication';
    $canAccessSetup = $canAccessSetup ?? false;
    $canAccessStructure = $canAccessStructure ?? false;
    $canAccessAttributes = $canAccessAttributes ?? false;
    $workbenchAttributesUrl = $workbenchAttributesUrl ?? null;
@endphp

<nav
    class="relative flex items-end gap-0 border-b border-gray-200 ps-2 dark:border-white/10"
    aria-label="{{ __('product_channels.workbench.title') }}"
    data-testid="product-workbench-shell"
>
    <a
        href="{{ \App\Filament\Pages\Sync\ManageAdobeProductsChannel::getUrl(['account' => $accountId]) }}"
        @class([
            'relative -mb-px rounded-t-xl border px-5 py-2 text-sm font-medium transition',
            'z-10 border-gray-200 border-b-white bg-white text-primary-600 shadow-sm dark:border-white/10 dark:border-b-gray-900 dark:bg-gray-900 dark:text-primary-400' => $activeView === 'publication',
            'border-transparent bg-gray-50/80 text-gray-500 hover:border-gray-200 hover:bg-gray-100 hover:text-gray-800 dark:bg-white/5 dark:text-gray-400 dark:hover:border-white/10 dark:hover:bg-white/10 dark:hover:text-gray-200' => $activeView !== 'publication',
        ])
        data-testid="product-workbench-tab-publication"
    >
        {{ __('product_channels.workbench.tabs.publication') }}
    </a>

    <a
        href="{{ \App\Filament\Pages\Sync\ManageAdobeRemoteCatalog::getUrl(['account' => $accountId]) }}"
        @class([
            'relative -mb-px -ms-px rounded-t-xl border px-5 py-2 text-sm font-medium transition',
            'z-10 border-gray-200 border-b-white bg-white text-primary-600 shadow-sm dark:border-white/10 dark:border-b-gray-900 dark:bg-gray-900 dark:text-primary-400' => $activeView === 'overview',
            'border-transparent bg-gray-50/80 text-gray-500 hover:border-gray-200 hover:bg-gray-100 hover:text-gray-800 dark:bg-white/5 dark:text-gray-400 dark:hover:border-white/10 dark:hover:bg-white/10 dark:hover:text-gray-200' => $activeView !== 'overview',
        ])
        data-testid="product-workbench-tab-overview"
    >
        {{ __('product_channels.workbench.tabs.overview') }}
    </a>

    @if ($canAccessAttributes && $workbenchAttributesUrl)
        <a
            href="{{ $workbenchAttributesUrl }}"
            @class([
                'relative -mb-px -ms-px rounded-t-xl border px-5 py-2 text-sm font-medium transition',
                'z-10 border-gray-200 border-b-white bg-white text-primary-600 shadow-sm dark:border-white/10 dark:border-b-gray-900 dark:bg-gray-900 dark:text-primary-400' => $activeView === 'attributes',
                'border-transparent bg-gray-50/80 text-gray-500 hover:border-gray-200 hover:bg-gray-100 hover:text-gray-800 dark:bg-white/5 dark:text-gray-400 dark:hover:border-white/10 dark:hover:bg-white/10 dark:hover:text-gray-200' => $activeView !== 'attributes',
            ])
            data-testid="product-workbench-tab-attributes"
        >
            {{ __('product_channels.workbench.tabs.attributes') }}
        </a>
    @endif

    @if ($canAccessSetup)
        <a
            href="{{ \App\Filament\Pages\Sync\ManageAdobeProductsExportSetup::getUrl(['account' => $accountId]) }}"
            @class([
                'relative -mb-px -ms-px rounded-t-xl border px-5 py-2 text-sm font-medium transition',
                'z-10 border-gray-200 border-b-white bg-white text-primary-600 shadow-sm dark:border-white/10 dark:border-b-gray-900 dark:bg-gray-900 dark:text-primary-400' => $activeView === 'setup',
                'border-transparent bg-gray-50/80 text-gray-500 hover:border-gray-200 hover:bg-gray-100 hover:text-gray-800 dark:bg-white/5 dark:text-gray-400 dark:hover:border-white/10 dark:hover:bg-white/10 dark:hover:text-gray-200' => $activeView !== 'setup',
            ])
            data-testid="product-workbench-tab-setup"
        >
            {{ __('product_channels.workbench.tabs.setup') }}
        </a>
    @endif

    @if ($canAccessStructure)
        <a
            href="{{ \App\Filament\Pages\Sync\ManageAdobeStructure::getUrl(['account' => $accountId]) }}"
            @class([
                'relative -mb-px -ms-px rounded-t-xl border px-5 py-2 text-sm font-medium transition',
                'z-10 border-gray-200 border-b-white bg-white text-primary-600 shadow-sm dark:border-white/10 dark:border-b-gray-900 dark:bg-gray-900 dark:text-primary-400' => $activeView === 'structure',
                'border-transparent bg-gray-50/80 text-gray-500 hover:border-gray-200 hover:bg-gray-100 hover:text-gray-800 dark:bg-white/5 dark:text-gray-400 dark:hover:border-white/10 dark:hover:bg-white/10 dark:hover:text-gray-200' => $activeView !== 'structure',
            ])
            data-testid="product-workbench-tab-structure"
        >
            {{ __('product_channels.workbench.tabs.structure') }}
        </a>
    @endif
</nav>
