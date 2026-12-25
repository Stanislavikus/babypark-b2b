@php
    $activeView = $activeView ?? 'publication';
    $canAccessSetup = $canAccessSetup ?? false;
    $canAccessStructure = $canAccessStructure ?? false;
    $canAccessAttributes = $canAccessAttributes ?? false;
    $workbenchAttributesUrl = $workbenchAttributesUrl ?? null;
    $activeSection = $activeSection ?? $activeView;
    $isSettings = in_array($activeView, ['setup', 'structure', 'attributes'], true);

    // Everything that is set once stands behind one tab; each section keeps its own page and its own permission.
    $sections = [];

    if ($canAccessSetup) {
        $sections[] = ['key' => 'setup', 'url' => \App\Filament\Pages\Sync\ManageAdobeProductsExportSetup::getUrl(['account' => $accountId])];
    }

    if ($canAccessStructure) {
        $sections[] = ['key' => 'categories', 'url' => \App\Filament\Pages\Sync\ManageAdobeStructure::getUrl(['account' => $accountId])];
        $sections[] = ['key' => 'attribute_sets', 'url' => \App\Filament\Pages\Sync\ManageAdobeStructure::getUrl(['account' => $accountId, 'tab' => 'attribute_sets'])];
    }

    if ($canAccessAttributes && $workbenchAttributesUrl) {
        $sections[] = ['key' => 'attributes', 'url' => $workbenchAttributesUrl];
    }

    if ($canAccessStructure) {
        $sections[] = ['key' => 'refresh', 'url' => \App\Filament\Pages\Sync\ManageAdobeStructure::getUrl(['account' => $accountId, 'tab' => 'refresh'])];
    }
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

    @if ($sections !== [])
        <a
            href="{{ $sections[0]['url'] }}"
            @class([
                'relative -mb-px -ms-px rounded-t-xl border px-5 py-2 text-sm font-medium transition',
                'z-10 border-gray-200 border-b-white bg-white text-primary-600 shadow-sm dark:border-white/10 dark:border-b-gray-900 dark:bg-gray-900 dark:text-primary-400' => $isSettings,
                'border-transparent bg-gray-50/80 text-gray-500 hover:border-gray-200 hover:bg-gray-100 hover:text-gray-800 dark:bg-white/5 dark:text-gray-400 dark:hover:border-white/10 dark:hover:bg-white/10 dark:hover:text-gray-200' => ! $isSettings,
            ])
            data-testid="product-workbench-tab-settings"
        >
            {{ __('product_channels.workbench.tabs.settings') }}
        </a>
    @endif
</nav>

@if ($isSettings && count($sections) > 1)
    <nav
        class="flex flex-wrap gap-1 pt-2"
        aria-label="{{ __('product_channels.workbench.tabs.settings') }}"
        data-testid="product-workbench-settings-sections"
    >
        @foreach ($sections as $section)
            <a
                href="{{ $section['url'] }}"
                @if ($section['key'] === $activeSection) aria-current="page" @endif
                @class([
                    'rounded-lg px-3 py-1.5 text-sm font-medium transition',
                    'bg-primary-50 text-primary-700 dark:bg-primary-500/10 dark:text-primary-300' => $section['key'] === $activeSection,
                    'text-gray-600 hover:bg-gray-100 dark:text-gray-300 dark:hover:bg-white/10' => $section['key'] !== $activeSection,
                ])
                data-testid="product-workbench-section-{{ $section['key'] }}"
            >
                {{ __('product_channels.workbench.sections.'.$section['key']) }}
            </a>
        @endforeach
    </nav>
@endif
