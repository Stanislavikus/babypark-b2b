<?php

namespace App\Support\Sync\Preview\Presentation;

use App\Filament\Pages\Sync\ManageAdobeProductsExportSetup;
use App\Filament\Pages\Sync\ManageAdobeStructure;
use App\Filament\Pages\Sync\ManageSyncFieldMappings;
use App\Filament\Pages\Sync\ManageSyncFieldOptionMappings;
use App\Filament\Resources\ProductResource;
use App\Models\FieldBinding;
use App\Models\FieldMapping;
use App\Models\ProductVariant;
use App\Models\SyncConfiguration;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Sync\FieldOptionMappingEligibilityResolver;
use App\Support\Sync\FieldMappingScopeIndex;

final readonly class SyncPreviewPresentationContext
{
    /**
     * @param  array<string, FieldBinding>  $bindingsById
     * @param  array<string, array{external_field_key: string, attribute_set_scope: ?int, option_mappings: list<array<string, mixed>>}>  $historicalMappingsByBindingId
     * @param  array<string, array{external_field_key: string, attribute_set_scope: ?int, option_mappings: list<array<string, mixed>>}>  $currentMappingsByBindingId
     * @param  array<string, ProductVariant>  $variantsById
     */
    public function __construct(
        public User $actor,
        public Workspace $workspace,
        public string $accountId,
        public ?SyncConfiguration $configuration,
        public array $configurationSnapshot,
        public array $bindingsById,
        public array $historicalMappingsByBindingId,
        public array $currentMappingsByBindingId,
        public array $variantsById,
        public bool $canManageSetup,
        public bool $canViewMappings,
        public bool $canManageMappings,
        public ?int $historicalAttributeSetId,
        public ?int $currentAttributeSetId,
    ) {}

    public function binding(?string $bindingId): ?FieldBinding
    {
        if ($bindingId === null || $bindingId === '') {
            return null;
        }

        return $this->bindingsById[$bindingId] ?? null;
    }

    public function variant(?string $variantId): ?ProductVariant
    {
        if ($variantId === null || $variantId === '') {
            return null;
        }

        return $this->variantsById[$variantId] ?? null;
    }

    public function mappingChanged(string $bindingId): bool
    {
        return $this->fieldMappingChanged($bindingId);
    }

    public function fieldMappingChanged(string $bindingId, ?int $attributeSetScope = null): bool
    {
        if ($attributeSetScope !== null) {
            $indexKey = FieldMappingScopeIndex::key($bindingId, $attributeSetScope);
            $historical = $this->historicalMappingsByBindingId[$indexKey] ?? null;
            $current = $this->currentMappingsByBindingId[$indexKey] ?? null;

            if ($historical === null && $current === null) {
                return false;
            }

            if ($historical === null || $current === null) {
                return true;
            }

            return $historical['external_field_key'] !== $current['external_field_key'];
        }

        $historicalEntries = $this->entriesForBinding($this->historicalMappingsByBindingId, $bindingId);
        $currentEntries = $this->entriesForBinding($this->currentMappingsByBindingId, $bindingId);

        if ($historicalEntries === [] && $currentEntries === []) {
            return false;
        }

        $allKeys = array_unique(array_merge(array_keys($historicalEntries), array_keys($currentEntries)));
        sort($allKeys);

        foreach ($allKeys as $indexKey) {
            $historical = $historicalEntries[$indexKey] ?? null;
            $current = $currentEntries[$indexKey] ?? null;

            if ($historical === null || $current === null) {
                return true;
            }

            if ($historical['external_field_key'] !== $current['external_field_key']) {
                return true;
            }
        }

        return false;
    }

    public function optionMappingChanged(string $bindingId, ?string $internalOptionKey = null, ?int $attributeSetScope = null): bool
    {
        if ($attributeSetScope !== null) {
            return $this->optionMappingChangedInScope($bindingId, $internalOptionKey, $attributeSetScope);
        }

        if ($this->fieldMappingChanged($bindingId)) {
            return true;
        }

        $historicalEntries = $this->entriesForBinding($this->historicalMappingsByBindingId, $bindingId);
        $currentEntries = $this->entriesForBinding($this->currentMappingsByBindingId, $bindingId);

        if ($historicalEntries === [] && $currentEntries === []) {
            return false;
        }

        $allKeys = array_unique(array_merge(array_keys($historicalEntries), array_keys($currentEntries)));
        sort($allKeys);

        foreach ($allKeys as $indexKey) {
            $historical = $historicalEntries[$indexKey] ?? null;
            $current = $currentEntries[$indexKey] ?? null;

            if ($historical === null || $current === null) {
                return true;
            }

            if ($internalOptionKey === null) {
                if ($this->canonicalizeOptions($historical['option_mappings'])
                    !== $this->canonicalizeOptions($current['option_mappings'])) {
                    return true;
                }

                continue;
            }

            if ($this->optionMappingForKey($historical['option_mappings'], $internalOptionKey)
                !== $this->optionMappingForKey($current['option_mappings'], $internalOptionKey)) {
                return true;
            }
        }

        return false;
    }

    public function externalOptionTargetChanged(
        string $bindingId,
        ?string $externalFieldKey,
        ?string $externalOptionValue,
        ?int $attributeSetScope = null,
    ): bool {
        if ($attributeSetScope !== null) {
            foreach ([$attributeSetScope, null] as $scope) {
                if ($this->exactEntryFieldChanged($bindingId, $scope)) {
                    return true;
                }
            }
        } elseif ($this->fieldMappingChanged($bindingId)) {
            return true;
        }

        $historicalEntries = $this->entriesForBinding($this->historicalMappingsByBindingId, $bindingId);
        $currentEntries = $this->entriesForBinding($this->currentMappingsByBindingId, $bindingId);

        if ($historicalEntries === [] && $currentEntries === []) {
            return false;
        }

        if ($externalOptionValue === null) {
            return false;
        }

        $allowedScopes = $attributeSetScope !== null ? [$attributeSetScope, null] : null;

        foreach ($historicalEntries as $indexKey => $historical) {
            if ($externalFieldKey !== null && $historical['external_field_key'] !== $externalFieldKey) {
                continue;
            }

            if ($allowedScopes !== null) {
                [, $scope] = $this->parseIndexKey($indexKey);

                if (! in_array($scope, $allowedScopes, true)) {
                    continue;
                }
            }

            $current = $currentEntries[$indexKey] ?? null;
            $historicalOptions = $this->canonicalizeOptions($historical['option_mappings']);

            foreach ($historicalOptions as $option) {
                if ($option['external_option_value'] !== $externalOptionValue) {
                    continue;
                }

                if ($current === null) {
                    return true;
                }

                $currentExternal = $this->optionMappingForKey($current['option_mappings'], $option['internal_option_key']);

                if ($currentExternal === null) {
                    return true;
                }

                return $currentExternal !== $option['external_option_value'];
            }
        }

        return false;
    }

    public function mappingSetChanged(): bool
    {
        $historicalKeys = array_keys($this->historicalMappingsByBindingId);
        $currentKeys = array_keys($this->currentMappingsByBindingId);

        sort($historicalKeys);
        sort($currentKeys);

        if ($historicalKeys !== $currentKeys) {
            return true;
        }

        foreach ($historicalKeys as $indexKey) {
            [$bindingId, $scope] = $this->parseIndexKey($indexKey);

            if ($this->fullMappingPayloadChanged($bindingId, $scope)) {
                return true;
            }
        }

        return false;
    }

    public function fullMappingPayloadChanged(string $bindingId, ?int $attributeSetScope = null): bool
    {
        if ($attributeSetScope !== null) {
            if ($this->fieldMappingChanged($bindingId, $attributeSetScope)) {
                return true;
            }

            return $this->optionMappingChangedInScope($bindingId, null, $attributeSetScope);
        }

        return $this->fieldMappingChanged($bindingId)
            || $this->optionMappingChanged($bindingId);
    }

    public function connectorSetupChanged(): bool
    {
        if ($this->historicalAttributeSetId === null || $this->currentAttributeSetId === null) {
            return $this->historicalAttributeSetId !== $this->currentAttributeSetId;
        }

        return $this->historicalAttributeSetId !== $this->currentAttributeSetId;
    }

    public function fieldMappingUrl(): ?string
    {
        if ($this->configuration === null) {
            return null;
        }

        return ManageSyncFieldMappings::getUrl([
            'account' => $this->accountId,
            'configuration' => $this->configuration->id,
        ]);
    }

    public function fieldMappingSearchUrl(?string $search): ?string
    {
        if ($this->configuration === null) {
            return null;
        }

        $parameters = [
            'account' => $this->accountId,
            'configuration' => $this->configuration->id,
        ];

        if (is_string($search) && $search !== '') {
            $parameters['search'] = $search;
        }

        return ManageSyncFieldMappings::getUrl($parameters);
    }

    public function optionMappingUrl(?string $fieldBindingId, ?int $attributeSetScope = null): ?string
    {
        if ($this->configuration === null || $fieldBindingId === null || $fieldBindingId === '') {
            return null;
        }

        if ($attributeSetScope !== null) {
            $mapping = FieldMapping::withoutWorkspaceScope()
                ->where('sync_configuration_id', $this->configuration->id)
                ->where('field_binding_id', $fieldBindingId)
                ->whereHas('adobeProductAttributeSet', function ($query) use ($attributeSetScope): void {
                    $query->where('provider_attribute_set_id', $attributeSetScope);
                })
                ->first();

            if ($mapping === null) {
                return null;
            }

            return $this->eligibleOptionMappingUrl($mapping);
        }

        $mappings = FieldMapping::withoutWorkspaceScope()
            ->where('sync_configuration_id', $this->configuration->id)
            ->where('field_binding_id', $fieldBindingId)
            ->get();

        if ($mappings->isEmpty()) {
            return null;
        }

        if ($mappings->count() === 1) {
            return $this->eligibleOptionMappingUrl($mappings->first());
        }

        $binding = $this->binding($fieldBindingId);
        $search = $binding?->fieldDefinition?->localizedLabel() ?? '';

        if ($search === '') {
            return $this->fieldMappingUrl();
        }

        return $this->fieldMappingSearchUrl($search);
    }

    public function connectorSetupUrl(): ?string
    {
        return ManageAdobeProductsExportSetup::getUrl(['account' => $this->accountId]);
    }

    public function magentoStructureUrl(): string
    {
        return ManageAdobeStructure::getUrl(['account' => $this->accountId]);
    }

    public function productViewUrl(string $productId): string
    {
        return ProductResource::getUrl('view', ['record' => $productId]);
    }

    /**
     * @param  array<string, array{external_field_key: string, attribute_set_scope: ?int, option_mappings: list<array<string, mixed>>}>  $index
     * @return array<string, array{external_field_key: string, attribute_set_scope: ?int, option_mappings: list<array<string, mixed>>}>
     */
    private function entriesForBinding(array $index, string $bindingId): array
    {
        $prefix = $bindingId.'|';
        $entries = [];

        foreach ($index as $key => $value) {
            if (str_starts_with($key, $prefix)) {
                $entries[$key] = $value;
            }
        }

        return $entries;
    }

    private function exactEntryFieldChanged(string $bindingId, ?int $scope): bool
    {
        $indexKey = FieldMappingScopeIndex::key($bindingId, $scope);
        $historical = $this->historicalMappingsByBindingId[$indexKey] ?? null;
        $current = $this->currentMappingsByBindingId[$indexKey] ?? null;

        if ($historical === null && $current === null) {
            return false;
        }

        if ($historical === null || $current === null) {
            return true;
        }

        return $historical['external_field_key'] !== $current['external_field_key'];
    }

    private function optionMappingChangedInScope(
        string $bindingId,
        ?string $internalOptionKey,
        int $attributeSetScope,
    ): bool {
        $indexKey = FieldMappingScopeIndex::key($bindingId, $attributeSetScope);
        $historical = $this->historicalMappingsByBindingId[$indexKey] ?? null;
        $current = $this->currentMappingsByBindingId[$indexKey] ?? null;

        if ($historical === null && $current === null) {
            return false;
        }

        if ($historical === null || $current === null) {
            return true;
        }

        if ($historical['external_field_key'] !== $current['external_field_key']) {
            return true;
        }

        if ($internalOptionKey === null) {
            return $this->canonicalizeOptions($historical['option_mappings'])
                !== $this->canonicalizeOptions($current['option_mappings']);
        }

        $historicalOption = $this->optionMappingForKey($historical['option_mappings'], $internalOptionKey);
        $currentOption = $this->optionMappingForKey($current['option_mappings'], $internalOptionKey);

        return $historicalOption !== $currentOption;
    }

    private function eligibleOptionMappingUrl(FieldMapping $mapping): ?string
    {
        if (! app(FieldOptionMappingEligibilityResolver::class)->isEligibleMapping($mapping)) {
            return null;
        }

        return ManageSyncFieldOptionMappings::getUrl([
            'account' => $this->accountId,
            'configuration' => $this->configuration->id,
            'mapping' => $mapping->id,
        ]);
    }

    /**
     * @param  list<array<string, mixed>>  $options
     * @return list<array{internal_option_key: string, external_option_value: string}>
     */
    private function canonicalizeOptions(array $options): array
    {
        $normalized = [];

        foreach ($options as $option) {
            if (! is_array($option)) {
                continue;
            }

            $internal = $option['internal_option_key'] ?? null;
            $external = $option['external_option_value'] ?? null;

            if (! is_string($internal) || ! is_string($external)) {
                continue;
            }

            $normalized[] = [
                'internal_option_key' => $internal,
                'external_option_value' => $external,
            ];
        }

        usort(
            $normalized,
            static fn (array $left, array $right): int => [$left['internal_option_key'], $left['external_option_value']]
                <=> [$right['internal_option_key'], $right['external_option_value']],
        );

        return $normalized;
    }

    /**
     * @param  list<array<string, mixed>>  $options
     */
    private function optionMappingForKey(array $options, string $internalOptionKey): ?string
    {
        foreach ($options as $option) {
            if (! is_array($option)) {
                continue;
            }

            if (($option['internal_option_key'] ?? null) === $internalOptionKey) {
                $external = $option['external_option_value'] ?? null;

                return is_string($external) ? $external : null;
            }
        }

        return null;
    }

    /**
     * @return array{0: string, 1: ?int}
     */
    private function parseIndexKey(string $indexKey): array
    {
        $parts = explode('|', $indexKey, 2);
        $bindingId = $parts[0];
        $scopePart = $parts[1] ?? '';
        $scope = $scopePart === '' ? null : (int) $scopePart;

        return [$bindingId, $scope];
    }
}
