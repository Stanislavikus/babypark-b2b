<x-filament-panels::page>
  <div class="space-y-4">
    <x-filament.product-workbench-header :account-name="$accountName" />
    @include('filament.pages.sync.partials.product-workbench-shell', [
      'activeView' => 'setup',
      'accountId' => $accountId,
      'canAccessSetup' => $canAccessWorkbenchSetup,
      'canAccessStructure' => $canAccessWorkbenchStructure,
      'canAccessAttributes' => $canAccessWorkbenchAttributes,
      'workbenchAttributesUrl' => $workbenchAttributesUrl,
    ])
    <x-filament::section>
      <div class="space-y-2 text-sm text-gray-700 dark:text-gray-200">
        <p data-testid="sync-data-setup-context">
          {{ __('sync_data_setup.adobe_products_export.context', [
            'platform' => $platformName,
            'account' => $accountName,
          ]) }}
        </p>

        @if ($metadataUnavailable)
          <p class="text-warning-600 dark:text-warning-400" data-testid="sync-data-setup-metadata-unavailable">
            {{ __('sync_data_setup.errors.remote_unavailable') }}
          </p>
        @elseif (! $setupUsable)
          <p class="text-warning-600 dark:text-warning-400" data-testid="sync-data-setup-unusable">
            {{ __('sync_data_setup.adobe_products_export.account_unavailable') }}
          </p>
        @elseif ($setupRequired)
          <p class="text-warning-600 dark:text-warning-400" data-testid="sync-data-setup-required">
            {{ __('sync_data_setup.adobe_products_export.setup_required') }}
          </p>
        @elseif ($configuredAttributeSetName)
          <p data-testid="sync-data-setup-configured">
            {{ __('sync_data_setup.adobe_products_export.current_selection', [
              'name' => $configuredAttributeSetName,
            ]) }}
          </p>
        @endif

        @if ($configuredSetStale)
          <p class="text-warning-600 dark:text-warning-400" data-testid="sync-data-setup-stale">
            {{ __('sync_data_setup.adobe_products_export.stale_selection') }}
          </p>
        @endif

        @if ($configurationPaused)
          <p class="text-warning-600 dark:text-warning-400" data-testid="sync-data-setup-paused">
            {{ __('sync_data_setup.adobe_products_export.configuration_paused') }}
          </p>
        @endif
      </div>
    </x-filament::section>

    @if ($this->newProductsRuleAction->isVisible())
      <x-filament::section>
        <div class="flex flex-wrap items-center justify-between gap-3" data-testid="channel-new-products-rule">
          <div class="text-sm">
            <p class="font-medium text-gray-950 dark:text-white">{{ __('product_channels.workbench.new_products.heading') }}</p>
            <p class="text-gray-600 dark:text-gray-300">{{ __('product_channels.workbench.new_products.now.'.$this->newProductsRule()->mode->value) }}</p>
          </div>
          {{ $this->newProductsRuleAction }}
        </div>
      </x-filament::section>
    @endif

    @if ($this->storeViewLanguagesAction->isVisible())
      <x-filament::section>
        <div class="flex flex-wrap items-center justify-between gap-3" data-testid="channel-store-view-languages">
          <div class="text-sm">
            <p class="font-medium text-gray-950 dark:text-white">{{ __('product_channels.workbench.languages.heading') }}</p>
            <p class="text-gray-600 dark:text-gray-300">
              @php($shopLanguages = $this->storeViewLanguages())
              {{ $shopLanguages === []
                ? __('product_channels.workbench.languages.now_none')
                : __('product_channels.workbench.languages.now', ['list' => implode(', ', array_map(fn ($code, $locale) => $code.' ('.$locale.')', array_keys($shopLanguages), $shopLanguages))]) }}
            </p>
          </div>
          {{ $this->storeViewLanguagesAction }}
        </div>
      </x-filament::section>
    @endif

    <form wire:submit="save" novalidate>
      {{ $this->form }}

      <div class="mt-4">
        <x-filament::button
          type="submit"
          data-testid="sync-data-setup-save"
          :disabled="! $setupUsable || $metadataUnavailable"
        >
          {{ __('sync_data_setup.actions.save') }}
        </x-filament::button>
      </div>
    </form>
  </div>
</x-filament-panels::page>
