<x-filament-panels::page>
  <div
    x-data
    x-init="
      const restoreSidebar = () => $store.sidebar.open();
      $nextTick(() => $store.sidebar.close());
      document.addEventListener('livewire:navigating', restoreSidebar, { once: true });
      window.addEventListener('pagehide', restoreSidebar, { once: true });
    "
    class="space-y-2"
    data-testid="product-workbench-focus-mode"
  >
    <x-filament.product-workbench-header
      :account-name="$accountName"
      :status-items="[
        [
          'icon' => 'heroicon-o-check-badge',
          'label' => __('product_channels.workbench.header.in_channel'),
          'value' => __('product_channels.workbench.publication.selected_value', [
            'selected' => $selectedProductCount,
            'total' => $masterProductCount,
          ]),
          'tooltip' => __('product_channels.workbench.publication.selected_tooltip', [
            'selected' => $selectedProductCount,
            'total' => $masterProductCount,
          ]),
          'tone' => $selectedProductCount < $masterProductCount ? 'warning' : null,
        ],
      ]"
    >
      <x-slot name="actions">
        @if ($canManageSelection && $selectedProductCount > 0)
          <x-filament::button
            size="sm"
            wire:click="mountAction('addProducts')"
            data-testid="product-channel-add-products"
          >
            {{ __('product_channels.workbench.add_products.action') }}
          </x-filament::button>
        @endif

        @if ($canManageSelection && $configurationId !== null)
          <x-filament::button
            size="sm"
            color="gray"
            wire:click="mountAction('newProductsRule')"
            data-testid="product-channel-new-products-rule"
          >
            {{ __('product_channels.workbench.new_products.button.'.$this->newProductsRule()->mode->value) }}
          </x-filament::button>
        @endif

        @if ($canRunPreview)
          @php($readinessCheckTip = $this->readinessCheckDisabledTooltip())
          <span
            title="{{ filled($readinessCheckTip) ? $readinessCheckTip : '' }}"
            aria-label="{{ filled($readinessCheckTip) ? trim(__('product_channels.workbench.readiness.actions.check').': '.$readinessCheckTip) : __('product_channels.workbench.readiness.actions.check') }}"
          >
            <x-filament::button
              size="sm"
              color="gray"
              icon="heroicon-o-check-circle"
              wire:click="startReadinessCheck"
              :disabled="! $readinessCanStartPreview || $readinessPollActive"
              data-testid="product-channel-start-readiness"
            >
              {{ __('product_channels.workbench.readiness.actions.check') }}
            </x-filament::button>
          </span>
        @endif

        @if ($canOpenExecution && $selectedProductCount > 0)
          <x-filament::button
            size="sm"
            tag="a"
            color="gray"
            :href="\App\Filament\Pages\Sync\ManageAdobeProductsExportPreview::getUrl(['account' => $accountId])"
            data-testid="product-channel-open-preview"
          >
            {{ __('product_channels.workbench.readiness.detail_report') }}
          </x-filament::button>
        @endif

        @if ($canAccessLiveTransfer)
          @php($transferTip = $this->transferDisabledTooltip())
          <span
            title="{{ filled($transferTip) ? $transferTip : '' }}"
            aria-label="{{ filled($transferTip) ? trim(__('product_channels.workbench.transfer.action').': '.$transferTip) : __('product_channels.workbench.transfer.action') }}"
          >
            <x-filament::button
              size="sm"
              color="primary"
              wire:click="mountAction('transferToMagento')"
              :disabled="! $readinessCanTransfer || $readinessPollActive"
              @class([
                'opacity-50 cursor-not-allowed' => ! $readinessCanTransfer || $readinessPollActive,
              ])
              data-testid="product-channel-transfer-magento"
            >
              {{ __('product_channels.workbench.transfer.action') }}
            </x-filament::button>
          </span>
        @endif
      </x-slot>
    </x-filament.product-workbench-header>

    @include('filament.pages.sync.partials.product-workbench-shell', [
      'activeView' => 'publication',
      'accountId' => $accountId,
      'canAccessSetup' => $canAccessWorkbenchSetup,
      'canAccessStructure' => $canAccessWorkbenchStructure,
      'canAccessAttributes' => $canAccessWorkbenchAttributes,
      'workbenchAttributesUrl' => $workbenchAttributesUrl,
    ])

    @include('filament.pages.sync.partials.product-channel-readiness-panel', [
      'accountId' => $accountId,
      'selectedProductCount' => $selectedProductCount,
      'canOpenExecution' => $canOpenExecution,
      'canAccessLiveTransfer' => $canAccessLiveTransfer,
      'readinessCanTransfer' => $readinessCanTransfer,
      'readinessPollActive' => $readinessPollActive,
      'readinessPanelState' => $readinessPanelState,
      'readinessCompletedAtLabel' => $readinessCompletedAtLabel,
      'readinessTotalInChannel' => $readinessTotalInChannel,
      'readinessReadyCount' => $readinessReadyCount,
      'readinessWarningCount' => $readinessWarningCount,
      'readinessBlockedCount' => $readinessBlockedCount,
      'readinessNotCheckedCount' => $readinessNotCheckedCount,
      'readinessReadyAwaitingTrustCount' => $readinessReadyAwaitingTrustCount,
      'readinessFilter' => $readinessFilter,
      'liveCompletedAtLabel' => $liveCompletedAtLabel,
      'liveSynchronizedCount' => $liveSynchronizedCount,
      'liveNotAppliedCount' => $liveNotAppliedCount,
      'liveNeedsAttentionCount' => $liveNeedsAttentionCount,
      'transferDisabledReasonText' => $this->transferDisabledTooltip(),
    ])

    @if ($selectedProductCount === 0)
      <div class="rounded-xl border border-gray-200 px-3 py-2 dark:border-white/10" data-testid="product-channel-empty-selection">
        <p class="text-sm font-medium text-gray-950 dark:text-white">
          {{ __('product_channels.channel.empty_title') }}
        </p>
        <p class="mt-1 text-xs text-gray-600 dark:text-gray-300">
          {{ __('product_channels.channel.empty_body') }}
        </p>
        @if ($canManageSelection)
          <div class="mt-3">
            <x-filament::button
              size="sm"
              wire:click="mountAction('addProducts')"
              data-testid="product-channel-add-products-empty"
            >
              {{ __('product_channels.workbench.add_products.action') }}
            </x-filament::button>
          </div>
        @endif
      </div>
    @elseif (! $canManageSelection)
      <p class="text-sm text-gray-600 dark:text-gray-300">
        {{ __('product_channels.channel.selection_permission_required') }}
      </p>
    @endif

    @if ($selectedProductCount > 0)
      @include('filament.pages.sync.partials.product-channel-problem-views')

      {{ $this->table }}
    @endif

    <x-filament-actions::modals />
  </div>
</x-filament-panels::page>
