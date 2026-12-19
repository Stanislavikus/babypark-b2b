<x-filament-panels::page>
  @php
    $rows = collect($categoriesModel['rows'] ?? []);
    $filteredRows = match ($categoryFilter) {
      'unmapped' => $rows->where('status', 'unmapped'),
      'new' => $rows->where('status', 'new'),
      'missing' => $rows->where('status', 'missing'),
      'conflict' => $rows->where('status', 'conflict'),
      default => $rows,
    };
    $masterOptions = collect($categoriesModel['master_categories'] ?? [])->pluck('name', 'id');
    $setOptions = collect($categoriesModel['attribute_set_options'] ?? [])->pluck('name', 'id');
    $selectedRow = $selectedExternalCategoryId
      ? $rows->firstWhere('external_category_id', $selectedExternalCategoryId)
      : null;
    $greenCount = collect($categoriesModel['suggestions'] ?? [])->where('is_green', true)->count();
  @endphp

  <div class="space-y-4" data-testid="magento-structure-page">
    @include('filament.pages.sync.partials.product-workbench-shell', [
      'activeView' => 'structure',
      'accountId' => $accountId,
      'canAccessSetup' => $canAccessWorkbenchSetup,
      'canAccessStructure' => $canAccessWorkbenchStructure,
      'canAccessAttributes' => $canAccessWorkbenchAttributes,
      'workbenchAttributesUrl' => $workbenchAttributesUrl,
    ])

  <x-filament::section>
      <p class="text-sm text-gray-700 dark:text-gray-200" data-testid="magento-structure-context">
        {{ __('magento_structure.context', ['platform' => $platformName, 'account' => $accountName]) }}
      </p>
    </x-filament::section>

    <x-filament::tabs>
      <x-filament::tabs.item :active="$activeTab === 'categories'" wire:click="switchTab('categories')">
        {{ __('magento_structure.tabs.categories') }}
      </x-filament::tabs.item>
      <x-filament::tabs.item :active="$activeTab === 'attribute_sets'" wire:click="switchTab('attribute_sets')">
        {{ __('magento_structure.tabs.attribute_sets') }}
      </x-filament::tabs.item>
      <x-filament::tabs.item :active="$activeTab === 'refresh'" wire:click="switchTab('refresh')">
        {{ __('magento_structure.tabs.refresh') }}
      </x-filament::tabs.item>
    </x-filament::tabs>

    @if ($activeTab === 'categories')
      <div class="grid gap-4 lg:grid-cols-[1fr_20rem]">
        <div class="space-y-3">
          <div class="flex flex-wrap items-center gap-2 text-sm">
            <span data-testid="magento-structure-unmapped-master-count">
              {{ __('magento_structure.categories.unmapped_master_count', ['count' => $categoriesModel['unmapped_master_count'] ?? 0]) }}
            </span>
            @if ($canManageMappings && $greenCount > 0)
              <x-filament::button size="xs" color="success" wire:click="openAcceptGreenModal" data-testid="magento-structure-accept-green">
                {{ __('magento_structure.categories.accept_green', ['count' => $greenCount]) }}
              </x-filament::button>
            @endif
          </div>

          <div class="flex flex-wrap gap-2">
            @foreach (['all', 'unmapped', 'new', 'missing', 'conflict'] as $filter)
              <x-filament::button
                size="xs"
                :color="$categoryFilter === $filter ? 'primary' : 'gray'"
                wire:click="setCategoryFilter('{{ $filter }}')"
              >
                {{ __('magento_structure.filters.'.$filter) }}
                ({{ $categoriesModel['counters'][$filter] ?? ($filter === 'all' ? ($categoriesModel['counters']['all'] ?? 0) : ($categoriesModel['counters'][$filter] ?? 0)) }})
              </x-filament::button>
            @endforeach
          </div>

          <div class="overflow-x-auto rounded-lg border border-gray-200 dark:border-gray-700">
            <table class="min-w-full text-sm" data-testid="magento-structure-category-table">
              <thead class="bg-gray-50 dark:bg-gray-900/40">
                <tr>
                  <th class="px-3 py-2 text-left">{{ __('magento_structure.categories.columns.magento') }}</th>
                  <th class="px-3 py-2 text-left">{{ __('magento_structure.categories.columns.status') }}</th>
                  <th class="px-3 py-2 text-left">{{ __('magento_structure.categories.columns.products') }}</th>
                  <th class="px-3 py-2 text-left">{{ __('magento_structure.categories.columns.master') }}</th>
                  <th class="px-3 py-2 text-left">{{ __('magento_structure.categories.columns.attribute_set') }}</th>
                  <th class="px-3 py-2 text-left"></th>
                </tr>
              </thead>
              <tbody>
                @foreach ($filteredRows as $row)
                  @php
                    $masterId = $row['mapped_master_category_ids'][0] ?? null;
                    $suggestion = collect($categoriesModel['suggestions'] ?? [])->first(
                      fn ($item): bool => is_array($item) && ($item['external_category_id'] ?? null) === $row['external_category_id'],
                    );
                  @endphp
                  <tr
                    wire:key="magento-cat-{{ $row['external_category_id'] }}"
                    class="border-t border-gray-100 dark:border-gray-800 @if($selectedExternalCategoryId === $row['external_category_id']) bg-primary-50/40 dark:bg-primary-950/20 @endif"
                    wire:click="selectCategoryRow('{{ $row['external_category_id'] }}')"
                  >
                    <td class="px-3 py-2">
                      <div class="font-medium">{{ $row['name'] }}</div>
                      <div class="text-xs text-gray-500">{{ $row['breadcrumb'] ?: $row['external_category_id'] }}</div>
                      @if (is_array($suggestion) && ($suggestion['name_score'] ?? null))
                        <span class="mt-1 inline-flex rounded-full bg-success-100 px-2 py-0.5 text-xs text-success-700 dark:bg-success-500/10 dark:text-success-300">
                          {{ __('magento_structure.categories.suggestion_chip', ['percent' => (int) round(($suggestion['name_score'] ?? 0) * 100)]) }}
                        </span>
                      @endif
                    </td>
                    <td class="px-3 py-2">{{ __('magento_structure.status.'.$row['status']) }}</td>
                    <td class="px-3 py-2">{{ $row['product_count'] }}</td>
                    <td class="px-3 py-2" wire:click.stop>
                      <select
                        class="fi-select-input block w-full rounded-lg border-gray-300 text-sm"
                        @disabled(! $canManageMappings)
                        wire:model="draftMasterByExternal.{{ $row['external_category_id'] }}"
                      >
                        <option value="">{{ __('magento_structure.categories.none') }}</option>
                        @foreach ($masterOptions as $id => $name)
                          <option value="{{ $id }}" @selected((int) $masterId === (int) $id)>{{ $name }}</option>
                        @endforeach
                      </select>
                    </td>
                    <td class="px-3 py-2" wire:click.stop>
                      <select
                        class="fi-select-input block w-full rounded-lg border-gray-300 text-sm"
                        @disabled(! $canManageMappings)
                        wire:model="draftSetByExternal.{{ $row['external_category_id'] }}"
                      >
                        <option value="">{{ __('magento_structure.categories.none') }}</option>
                        @foreach ($setOptions as $id => $name)
                          <option value="{{ $id }}" @selected((string) $row['default_attribute_set_id'] === (string) $id)>{{ $name }}</option>
                        @endforeach
                      </select>
                    </td>
                    <td class="px-3 py-2" wire:click.stop>
                      @if ($canManageMappings)
                        <x-filament::button
                          size="xs"
                          wire:click="saveMappingForExternal('{{ $row['external_category_id'] }}')"
                        >
                          {{ __('magento_structure.actions.save') }}
                        </x-filament::button>
                        @if ($masterId)
                          <x-filament::button
                            size="xs"
                            color="gray"
                            wire:click="clearMapping({{ (int) $masterId }})"
                          >
                            {{ __('magento_structure.actions.clear') }}
                          </x-filament::button>
                        @endif
                      @endif
                    </td>
                  </tr>
                @endforeach
              </tbody>
            </table>
          </div>
        </div>

        <x-filament::section>
          <x-slot name="heading">{{ __('magento_structure.categories.side_panel_heading') }}</x-slot>
          @if ($selectedRow)
            @php $setId = $selectedRow['default_attribute_set_id'] ?? null; $summary = $setId ? ($categoriesModel['attribute_set_summaries'][$setId] ?? null) : null; @endphp
            <div class="space-y-2 text-sm">
              <p>{{ $selectedRow['name'] }}</p>
              @if ($summary)
                <p data-testid="magento-structure-set-summary">
                  {{ __('magento_structure.categories.set_summary', [
                    'name' => $summary['name'],
                    'groups' => $summary['group_count'],
                    'fields' => $summary['field_count'],
                    'required' => $summary['required_count'],
                  ]) }}
                </p>
                <x-filament::link wire:click="switchTab('attribute_sets'); selectAttributeSet(@js($setId))">
                  {{ __('magento_structure.actions.open_attribute_sets_tab') }}
                </x-filament::link>
              @else
                <p class="text-gray-500">{{ __('magento_structure.categories.no_set_selected') }}</p>
              @endif
            </div>
          @else
            <p class="text-sm text-gray-500">{{ __('magento_structure.categories.select_row') }}</p>
          @endif
        </x-filament::section>
      </div>
    @endif

    @if ($activeTab === 'attribute_sets')
      <div class="grid gap-4 lg:grid-cols-[14rem_1fr]">
        <div class="space-y-1">
          @foreach (($attributeSetsModel['sets'] ?? []) as $set)
            <button
              type="button"
              class="w-full rounded-lg px-3 py-2 text-left text-sm @if($selectedAttributeSetId === $set['id']) bg-primary-50 text-primary-700 dark:bg-primary-500/10 @endif"
              wire:click="selectAttributeSet('{{ $set['id'] }}')"
            >
              {{ $set['name'] }}
            </button>
          @endforeach
        </div>
        <div class="space-y-3">
          @if ($detail = $attributeSetsModel['detail'] ?? null)
            <p class="text-sm" data-testid="magento-structure-attribute-set-counters">
              {{ __('magento_structure.attribute_sets.counters', [
                'required' => $detail['required_count'] ?? 0,
                'mapped' => $detail['mapped_count'] ?? 0,
              ]) }}
            </p>
            @foreach (($detail['groups'] ?? []) as $group)
              <x-filament::section collapsible>
                <x-slot name="heading">{{ $group['name'] }} ({{ count($group['attributes'] ?? []) }})</x-slot>
                <div class="overflow-x-auto">
                  <table class="min-w-full text-sm">
                    <thead>
                      <tr class="text-left">
                        <th class="py-1 pr-3">{{ __('magento_structure.attribute_sets.columns.code') }}</th>
                        <th class="py-1 pr-3">{{ __('magento_structure.attribute_sets.columns.label') }}</th>
                        <th class="py-1 pr-3">{{ __('magento_structure.attribute_sets.columns.type') }}</th>
                        <th class="py-1 pr-3">{{ __('magento_structure.attribute_sets.columns.master') }}</th>
                      </tr>
                    </thead>
                    <tbody>
                      @foreach (($group['attributes'] ?? []) as $attribute)
                        <tr class="border-t border-gray-100 dark:border-gray-800">
                          <td class="py-1 pr-3">
                            @if ($attribute['is_required'] ?? false)
                              <span class="mr-1 inline-block h-2 w-2 rounded-full bg-warning-500" title="{{ __('magento_structure.attribute_sets.required') }}"></span>
                            @endif
                            {{ $attribute['external_field_key'] }}
                          </td>
                          <td class="py-1 pr-3">{{ $attribute['label'] }}</td>
                          <td class="py-1 pr-3">{{ $attribute['normalized_data_type'] ?? '—' }}</td>
                          <td class="py-1 pr-3">{{ $attribute['master_field_label'] ?? '—' }}</td>
                        </tr>
                      @endforeach
                    </tbody>
                  </table>
                </div>
              </x-filament::section>
            @endforeach
          @endif
        </div>
      </div>
    @endif

    @if ($activeTab === 'refresh')
      <x-filament::section>
        @if ($refreshModel['stale'] ?? false)
          <p class="mb-3 text-sm text-warning-600 dark:text-warning-400" data-testid="magento-structure-stale-banner">
            {{ __('magento_structure.refresh.stale_banner') }}
          </p>
        @endif
        <div class="space-y-2 text-sm">
          <p>{{ __('magento_structure.refresh.last_started', ['time' => $refreshModel['latest_started_at'] ?? '—']) }}</p>
          <p>{{ __('magento_structure.refresh.last_finished', ['time' => $refreshModel['latest_finished_at'] ?? '—']) }}</p>
          <p>{{ __('magento_structure.refresh.duration', ['duration' => $refreshModel['latest_duration_display'] ?? '—']) }}</p>
          <p>{{ __('magento_structure.refresh.status', ['status' => $refreshModel['latest_status_label'] ?? '—']) }}</p>
          @if (! empty($refreshModel['latest_error']))
            <p class="text-danger-600">{{ $refreshModel['latest_error'] }}</p>
          @endif
          @if (! empty($refreshModel['diff_counts']))
            <pre class="rounded bg-gray-50 p-3 text-xs dark:bg-gray-900" data-testid="magento-structure-diff-counts">{{ json_encode($refreshModel['diff_counts'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) }}</pre>
          @endif
        </div>
        @if ($canManageMappings)
          <div class="mt-4">
            <x-filament::button
              wire:click="refreshStructure"
              :disabled="$refreshModel['running'] ?? false"
              data-testid="magento-structure-refresh-now"
            >
              {{ ($refreshModel['running'] ?? false)
                ? __('magento_structure.refresh.running')
                : __('magento_structure.refresh.action') }}
            </x-filament::button>
          </div>
        @endif
      </x-filament::section>
    @endif
  </div>

  @if ($showAcceptGreenModal)
    <x-filament::modal id="accept-green-modal" width="md" wire:model="showAcceptGreenModal">
      <x-slot name="heading">{{ __('magento_structure.categories.accept_green_modal_title') }}</x-slot>
      <p class="text-sm">{{ __('magento_structure.categories.accept_green_modal_body', ['count' => $greenCount]) }}</p>
      <x-slot name="footerActions">
        <x-filament::button wire:click="$set('showAcceptGreenModal', false)" color="gray">{{ __('magento_structure.actions.cancel') }}</x-filament::button>
        <x-filament::button wire:click="acceptGreenSuggestions" color="success">{{ __('magento_structure.actions.confirm') }}</x-filament::button>
      </x-slot>
    </x-filament::modal>
  @endif
</x-filament-panels::page>
