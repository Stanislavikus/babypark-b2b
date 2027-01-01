<x-filament-panels::page>
  @if ($showMagentoWorkbenchShell)
    <div class="mb-4 space-y-2" data-testid="product-workbench-focus-mode">
      <x-filament.product-workbench-header :account-name="$accountNameForWorkbench" />
      @include('filament.pages.sync.partials.product-workbench-shell', [
        'activeView' => 'attributes',
        'accountId' => $accountId,
        'canAccessSetup' => $canAccessWorkbenchSetup,
        'canAccessStructure' => $canAccessWorkbenchStructure,
        'canAccessAttributes' => $canAccessWorkbenchAttributes,
        'workbenchAttributesUrl' => $workbenchAttributesUrl,
      ])
    </div>
  @endif

  <div class="space-y-4">
    @if (! empty($attributeSetAttentionRows))
      <x-filament::section data-testid="sync-mappings-attribute-set-attention">
        @foreach ($attributeSetAttentionRows as $attention)
          <p class="text-sm text-warning-700 dark:text-warning-400">{{ $attention['message'] }}</p>
        @endforeach
      </x-filament::section>
    @endif

    @if ($showMagentoWorkbenchShell && ! empty($magentoAttributeSetCards))
      <x-filament::section data-testid="sync-mappings-magento-sets">
        <x-filament::section.heading>{{ __('sync_mappings.magento_sets.heading') }}</x-filament::section.heading>
        <div class="mt-3 flex flex-wrap gap-3">
          @foreach ($magentoAttributeSetCards as $card)
            <div
              class="rounded-lg border border-gray-200 bg-white px-4 py-3 text-left text-sm shadow-sm dark:border-white/10 dark:bg-gray-900"
              data-testid="sync-mappings-magento-set-card"
            >
              <button
                type="button"
                class="w-full text-left transition hover:text-primary-600"
                wire:click="applyAttributeSetCardFilter({{ \Illuminate\Support\Js::from($card['id']) }})"
              >
                <div class="font-medium text-gray-950 dark:text-white">{{ $card['name'] }}</div>
                <div class="mt-1 text-gray-600 dark:text-gray-300">
                  {{ __('sync_mappings.magento_sets.attributes_in_set', ['count' => $card['attribute_count']]) }}
                </div>
                <div class="text-gray-600 dark:text-gray-300">
                  {{ __('sync_mappings.magento_sets.mapped_in_set', ['count' => $card['mapped_count']]) }}
                </div>
              </button>
              @if ($canMutate)
                <button
                  type="button"
                  class="mt-3 text-sm font-medium text-primary-600 hover:underline dark:text-primary-400"
                  wire:click="mountAction('materializeSetFields', {{ \Illuminate\Support\Js::from(['setId' => $card['id']]) }})"
                  data-testid="sync-mappings-magento-set-materialize"
                >
                  {{ __('sync_mappings.magento_sets.materialize_action') }}
                </button>
              @endif
            </div>
          @endforeach
        </div>
      </x-filament::section>
    @endif

    @if ($attributeSetEffectiveSummary)
      <p class="text-sm text-gray-600 dark:text-gray-300" data-testid="sync-mappings-attribute-set-effective-summary">
        {{ $attributeSetEffectiveSummary }}
      </p>
    @endif

    @if (! $discoveryAvailable)
      <x-filament::section>
        <p class="text-sm text-gray-700 dark:text-gray-200">
          {{ __('sync_mappings.no_discovery_notice', ['platform' => $platformName]) }}
        </p>
      </x-filament::section>
    @endif

    <x-filament.data-list-toolbar
      :filters-count="($statusFilter !== 'all' ? 1 : 0) + ($setFilter !== 'all' ? 1 : 0)"
      :has-filters="true"
      :filters-label="__('sync_mappings.filters.label')"
      panel-id="sync-mappings-toolbar-panel"
    >
      <x-slot name="search">
        <label for="sync-mappings-search" class="sr-only">{{ __('sync_mappings.search_label') }}</label>
        <x-filament::input.wrapper>
          <x-filament::input
            id="sync-mappings-search"
            type="search"
            placeholder="{{ __('sync_mappings.search_placeholder') }}"
            aria-label="{{ __('sync_mappings.search_label') }}"
            wire:model.live.debounce.300ms="search"
          />
        </x-filament::input.wrapper>
      </x-slot>

      <x-slot name="actions">
        @if ($progressSummary)
          <span class="text-sm text-gray-600 dark:text-gray-300" data-testid="sync-mappings-progress">
            {{ $progressSummary }}
          </span>
        @endif

        @if ($canMutate && $discoveryAvailable)
          <x-filament::button
            size="sm"
            color="primary"
            wire:click="mountAction('addMapping')"
            data-testid="sync-mapping-add"
          >
            {{ __('sync_mappings.actions.add_mapping') }}
          </x-filament::button>
        @endif

        @if ($showDiscoveryRefreshAction)
          <x-filament::button
            color="gray"
            icon="heroicon-m-arrow-path"
            wire:click="runDiscovery"
            :disabled="! $discoveryActionState['enabled']"
            :title="$discoveryActionState['disabled_reason']"
            data-testid="sync-mappings-refresh-available-fields"
          >
            {{ $discoveryActionState['label'] }}
          </x-filament::button>
        @endif

        @if ($availableFieldsUrl)
          <x-filament::button
            tag="a"
            :href="$availableFieldsUrl"
            color="gray"
            icon="heroicon-m-list-bullet"
            data-testid="sync-mappings-available-fields-link"
          >
            {{ __('sync_mappings.available_fields_action', ['platform' => $platformName]) }}
          </x-filament::button>
        @endif
      </x-slot>

      <x-slot name="panel">
        <div class="space-y-4 p-4" data-testid="sync-mappings-filter-panel">
          <h3 class="text-sm font-semibold text-gray-900 dark:text-white">{{ __('sync_mappings.filters.label') }}</h3>
          <div>
            <label for="sync-mappings-status-filter" class="mb-1 block text-sm font-medium text-gray-700 dark:text-gray-200">
              {{ __('sync_mappings.filters.status') }}
            </label>
            <x-filament::input.wrapper>
              <x-filament::input.select id="sync-mappings-status-filter" wire:model.live="statusFilter">
                <option value="all">{{ __('sync_mappings.filters.all') }}</option>
                <option value="needs_attention">{{ __('sync_mappings.filters.needs_attention') }}</option>
                <option value="mapped">{{ __('sync_mappings.filters.mapped') }}</option>
                <option value="unmapped">{{ __('sync_mappings.filters.unmapped') }}</option>
              </x-filament::input.select>
            </x-filament::input.wrapper>
          </div>
          <div>
            <label for="sync-mappings-set-filter" class="mb-1 block text-sm font-medium text-gray-700 dark:text-gray-200">
              {{ __('sync_mappings.filters.attribute_set') }}
            </label>
            <x-filament::input.wrapper>
              <x-filament::input.select id="sync-mappings-set-filter" wire:model.live="setFilter" data-testid="sync-mappings-set-filter">
                @foreach ($attributeSetFilterOptions as $value => $label)
                  <option value="{{ $value }}">{{ $label }}</option>
                @endforeach
              </x-filament::input.select>
            </x-filament::input.wrapper>
          </div>
        </div>
      </x-slot>
    </x-filament.data-list-toolbar>

    @if ($showDiscoveryRefreshAction)
      <div @if ($availableFieldsHasActiveRefresh) wire:poll.5s="refreshDiscoveryState" @endif>
        <x-filament::section>
        <x-filament::section.heading>
          {{ __('connectors.ui.sections.available_fields') }}
        </x-filament::section.heading>

        <x-filament::section.description>
          {{ __('sync_mappings.available_fields_supporting_notice', ['platform' => $platformName]) }}
        </x-filament::section.description>

        <div class="mt-4">
          <div class="space-y-3">
            @if ($availableFieldsNeverChecked)
              <p class="text-sm text-gray-600 dark:text-gray-400">
                {{ __('connectors.ui.available_fields.never_checked') }}
              </p>
            @elseif ($availableFieldsRefreshingLabel !== null)
              <div class="flex flex-wrap items-center gap-2">
                <x-filament::badge :color="$availableFieldsRefreshingColor">
                  {{ $availableFieldsRefreshingLabel }}
                </x-filament::badge>
              </div>
            @else
              @if ($availableFieldsFailureMessage !== null)
                <p class="text-sm text-danger-600 dark:text-danger-400">
                  {{ $availableFieldsFailureMessage }}
                </p>
              @endif

              @if ($availableFieldsCheckedAt !== null)
                <p class="text-sm text-gray-600 dark:text-gray-400">
                  <span class="font-medium text-gray-950 dark:text-white">{{ __('connectors.ui.available_fields.checked_at') }}:</span>
                  {{ $availableFieldsCheckedAt }}
                </p>
              @endif

              @if ($availableFieldsFieldCount !== null)
                <p class="text-sm text-gray-600 dark:text-gray-400">
                  <span class="font-medium text-gray-950 dark:text-white">{{ __('connectors.ui.available_fields.field_count') }}:</span>
                  {{ $availableFieldsFieldCount }}
                </p>
              @endif
            @endif
          </div>
        </div>
        </x-filament::section>
      </div>
    @endif

    <div class="overflow-hidden rounded-xl bg-white shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
      <table class="min-w-full divide-y divide-gray-200 dark:divide-white/10">
        <thead class="bg-gray-50 dark:bg-white/5">
          <tr>
            <th class="px-4 py-3 text-left text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">
              {{ __('sync_mappings.columns.catalog_field') }}
            </th>
            <th class="px-4 py-3 text-left text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">
              {{ __('sync_mappings.columns.scope') }}
            </th>
            <th class="px-4 py-3 text-left text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">
              {{ __('sync_mappings.columns.platform_field', ['platform' => $platformName]) }}
            </th>
            <th class="px-4 py-3 text-left text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">
              {{ __('field_card.mapping_unit') }}
            </th>
            <th class="px-4 py-3 text-left text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">
              {{ __('sync_mappings.columns.status') }}
            </th>
            <th class="px-4 py-3 text-right text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">
              {{ __('sync_mappings.columns.actions') }}
            </th>
          </tr>
        </thead>
        <tbody class="divide-y divide-gray-200 dark:divide-white/10">
          @forelse ($displayRows as $row)
            <tr
              data-testid="sync-mapping-row"
              data-state="{{ $row['semantic_state'] }}"
              @if (! empty($row['mapping_id'])) data-mapping-id="{{ $row['mapping_id'] }}" @endif
            >
              <td class="px-4 py-3 text-sm text-gray-950 dark:text-white">
                @if ($row['field_id'] !== null)
                  <button
                    type="button"
                    class="text-left font-medium text-primary-700 hover:underline dark:text-primary-400"
                    wire:click="mountAction('openField', {{ \Illuminate\Support\Js::from(['fieldId' => $row['field_id']]) }})"
                    data-testid="sync-mapping-open-field"
                  >
                    {{ $row['internal_label'] }}
                  </button>
                @else
                  {{ $row['internal_label'] }}
                @endif
              </td>
              <td class="px-4 py-3 text-sm text-gray-600 dark:text-gray-300">
                {{ $row['scope_label'] }}
              </td>
              <td class="px-4 py-3 text-sm text-gray-700 dark:text-gray-200">
                {{ $row['external_label'] ?? __('sync_mappings.external_field_empty') }}
              </td>
              <td class="whitespace-nowrap px-4 py-3 text-sm text-gray-700 dark:text-gray-200" data-testid="sync-mapping-unit">
                {{ $row['unit'] ?? '—' }}
              </td>
              <td class="px-4 py-3 text-sm">
                <span class="inline-flex items-center gap-1 text-gray-700 dark:text-gray-200">
                  @if ($row['status_icon'] === 'check')
                    <x-heroicon-m-check class="h-4 w-4 text-success-600" />
                  @elseif ($row['status_icon'] === 'warning')
                    <x-heroicon-m-exclamation-triangle class="h-4 w-4 text-warning-600" />
                  @endif
                  <span>{{ $row['status_label'] }}</span>
                </span>
              </td>
              <td class="px-4 py-3 text-right text-sm">
                <div class="flex flex-wrap justify-end gap-2">
                  @if (! empty($row['option_mapping_url']))
                    <x-filament::button
                      tag="a"
                      :href="$row['option_mapping_url']"
                      size="xs"
                      color="gray"
                      data-testid="sync-mapping-option-values"
                    >
                      {{ $canMutate
                        ? __('sync_mappings.actions.option_values_count', ['count' => $row['option_mapping_count'] ?? 0])
                        : __('sync_mappings.actions.view_option_values_count', ['count' => $row['option_mapping_count'] ?? 0]) }}
                    </x-filament::button>
                  @endif

                  @if ($canMutate)
                    @if ($discoveryAvailable)
                      @if ($row['semantic_state'] === 'suggested')
                        <x-filament::button
                          size="xs"
                          color="primary"
                          wire:click="confirmMapping({{ \Illuminate\Support\Js::from($row['field_binding_id']) }}, {{ \Illuminate\Support\Js::from($row['suggested_external_field_key']) }}, {{ \Illuminate\Support\Js::from($row['adobe_product_attribute_set_id']) }})"
                          data-testid="sync-mapping-confirm"
                        >
                          {{ __('sync_mappings.actions.confirm') }}
                        </x-filament::button>
                      @endif

                      @if ($row['semantic_state'] === 'mapped' || $row['semantic_state'] === 'needs_attention')
                        <x-filament::button
                          size="xs"
                          color="gray"
                          wire:click="mountAction('changeMapping', {{ \Illuminate\Support\Js::from(['fieldBindingId' => $row['field_binding_id'], 'externalFieldKey' => $row['existing_external_field_key'], 'adobeProductAttributeSetId' => $row['adobe_product_attribute_set_id']]) }})"
                          data-testid="sync-mapping-change"
                        >
                          {{ __('sync_mappings.actions.change_attribute') }}
                        </x-filament::button>

                        <x-filament::button
                          size="xs"
                          color="gray"
                          wire:click="mountAction('changeSet', {{ \Illuminate\Support\Js::from(['fieldBindingId' => $row['field_binding_id'], 'externalFieldKey' => $row['existing_external_field_key'], 'adobeProductAttributeSetId' => $row['adobe_product_attribute_set_id'], 'optionMappingCount' => $row['option_mapping_count'] ?? 0]) }})"
                          data-testid="sync-mapping-change-set"
                        >
                          {{ __('sync_mappings.actions.change_set') }}
                        </x-filament::button>

                        <x-filament::button
                          size="xs"
                          color="danger"
                          wire:click="mountAction('removeMapping', {{ \Illuminate\Support\Js::from(['fieldBindingId' => $row['field_binding_id'], 'externalFieldKey' => $row['existing_external_field_key'], 'adobeProductAttributeSetId' => $row['adobe_product_attribute_set_id'], 'internalLabel' => $row['internal_label'], 'scopeLabel' => $row['scope_label'], 'optionMappingCount' => $row['option_mapping_count'] ?? 0]) }})"
                          data-testid="sync-mapping-remove"
                        >
                          {{ __('sync_mappings.actions.remove') }}
                        </x-filament::button>
                      @endif

                      @if ($row['semantic_state'] === 'unmapped')
                        <x-filament::button
                          size="xs"
                          color="gray"
                          wire:click="mountAction('changeMapping', {{ \Illuminate\Support\Js::from(['fieldBindingId' => $row['field_binding_id'], 'externalFieldKey' => '', 'adobeProductAttributeSetId' => $row['adobe_product_attribute_set_id']]) }})"
                          data-testid="sync-mapping-choose"
                        >
                          {{ __('sync_mappings.actions.choose') }}
                        </x-filament::button>
                      @endif
                    @elseif ($row['semantic_state'] === 'mapped' || $row['semantic_state'] === 'needs_attention')
                      <x-filament::button
                        size="xs"
                        color="danger"
                        wire:click="mountAction('removeMapping', {{ \Illuminate\Support\Js::from(['fieldBindingId' => $row['field_binding_id'], 'externalFieldKey' => $row['existing_external_field_key'], 'adobeProductAttributeSetId' => $row['adobe_product_attribute_set_id'], 'internalLabel' => $row['internal_label'], 'scopeLabel' => $row['scope_label'], 'optionMappingCount' => $row['option_mapping_count'] ?? 0]) }})"
                        data-testid="sync-mapping-remove"
                      >
                        {{ __('sync_mappings.actions.remove') }}
                      </x-filament::button>
                    @endif
                  @endif
                </div>
              </td>
            </tr>
          @empty
            <tr>
              <td colspan="6" class="px-4 py-8 text-center text-sm text-gray-500 dark:text-gray-400">
                {{ __('sync_mappings.empty') }}
              </td>
            </tr>
          @endforelse
        </tbody>
      </table>
    </div>
  </div>

  <x-filament-actions::modals />
</x-filament-panels::page>
