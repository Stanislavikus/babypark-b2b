<?php

namespace App\Support\Connectors\AdobePaaS\Semantic;

use App\Enums\AttributeDataType;
use App\Enums\FieldObjectType;
use App\Services\Connectors\ProductExportFieldOwnershipResolver;
use App\Services\Pricing\ResolvedPrice;
use App\Support\Connectors\AdobePaaS\AdobeMagentoWeightUnitNormalizer;
use App\Support\Connectors\AdobePaaS\AdobeProductExportExecutionMetadata;
use App\Support\Connectors\AdobePaaS\AdobeProductPlatformMassUnit;
use App\Support\Connectors\AdobePaaS\AdobeProductRoutingFieldPolicy;
use App\Support\Connectors\AdobePaaS\AdobeProductShippingWeightResolver;
use App\Support\Connectors\AdobePaaS\AdobeStoreCommerceConfig;
use App\Support\Sync\EffectiveFieldMappingResolver;
use App\Support\Sync\Preview\MappedFieldValue;
use App\Support\Sync\Preview\ProductExecutionAggregate;
use App\Support\Sync\Preview\ProductVariantExecutionSlice;

final class AdobeProductExportSemanticPlanner
{
    public function __construct(
        private readonly ProductExportFieldOwnershipResolver $fieldOwnershipResolver = new ProductExportFieldOwnershipResolver,
    ) {}

    private const string VISIBILITY_CATALOG_SEARCH = 'catalog_search';

    private const int VISIBILITY_CATALOG_SEARCH_NUMERIC = 4;

    private const string VISIBILITY_NOT_VISIBLE = 'not_visible';

    private const int VISIBILITY_NOT_VISIBLE_NUMERIC = 1;

    /**
     * @param  array<string, mixed>  $configurationSnapshot
     */
    public function evaluate(
        ProductExecutionAggregate $aggregate,
        array $configurationSnapshot,
        ?AdobeProductExportExecutionMetadata $metadata = null,
        ?AdobeStoreCommerceConfig $storeCommerceConfig = null,
    ): AdobeProductExportSemanticResult {
        /** @var list<AdobeProductExportSemanticFinding> $findings */
        $findings = [];

        $classification = $this->classificationForProduct($aggregate, $configurationSnapshot);
        $attributeSetId = $this->resolveAttributeSetId(
            $aggregate,
            $configurationSnapshot,
            $classification,
            $findings,
        );

        if ($metadata !== null && $attributeSetId !== null) {
            $metadata = $metadata->forAttributeSetId($attributeSetId);

            if (! $metadata->hasAttributeSet($attributeSetId)) {
                $findings[] = $this->finding(
                    'attribute_set_invalid',
                    subject: (string) $attributeSetId,
                );
            }
        }

        /** @var list<array<string, mixed>> $allFieldMappings */
        $allFieldMappings = $configurationSnapshot['field_mappings'] ?? [];

        foreach ($allFieldMappings as $mapping) {
            $externalKey = $mapping['external_field_key'] ?? null;
            $bindingId = $mapping['field_binding_id'] ?? null;

            if (AdobeProductRoutingFieldPolicy::isRoutingExternalKey($externalKey)) {
                $findings[] = $this->finding(
                    'routing_field_mapping_not_supported',
                    subject: is_string($externalKey) ? $externalKey : '',
                    context: is_string($bindingId) ? ['field_binding_id' => $bindingId] : [],
                );
            }
        }

        /** @var list<array<string, mixed>> $fieldMappings */
        $fieldMappings = EffectiveFieldMappingResolver::forAttributeSet($allFieldMappings, $attributeSetId);
        $findings = array_merge($findings, $this->findEffectiveExternalKeyConflicts($fieldMappings));

        $effectiveBindingIds = [];
        foreach ($fieldMappings as $mapping) {
            $bindingId = $mapping['field_binding_id'] ?? null;

            if (is_string($bindingId) && $bindingId !== '') {
                $effectiveBindingIds[] = $bindingId;
            }
        }

        $aggregate = $aggregate->restrictedToBindings($effectiveBindingIds);
        $mappedBindings = $this->indexedFieldMappings($fieldMappings);

        $nameBindingId = $this->findBindingIdByExternalKey($fieldMappings, 'name');
        $skuBindingId = $this->findBindingIdByExternalKey($fieldMappings, 'sku');
        $statusBindingId = $this->findBindingIdByExternalKey($fieldMappings, 'status');

        if ($nameBindingId === null) {
            $findings[] = $this->finding('missing_required_field_mapping', subject: 'name');
        }

        if ($skuBindingId === null) {
            $findings[] = $this->finding('missing_required_field_mapping', subject: 'sku');
        }

        $exportWriteStatus = $this->fieldOwnershipResolver->platformWritesForAggregate($aggregate, 'status');
        $exportPlatformWritesPrice = $this->fieldOwnershipResolver->platformWritesForAggregate($aggregate, 'price');

        if (! $exportPlatformWritesPrice) {
            $exportWriteStatus = false;
        }

        if ($exportWriteStatus && $statusBindingId === null) {
            $findings[] = $this->finding('missing_required_field_mapping', subject: 'status');
        }

        if ($metadata !== null) {
            foreach ($fieldMappings as $mapping) {
                $externalKey = $mapping['external_field_key'] ?? null;
                $bindingId = $mapping['field_binding_id'] ?? null;

                if (! is_string($externalKey) || $externalKey === '') {
                    continue;
                }

                if ($metadata->attributeByCode($externalKey) === null) {
                    $findings[] = $this->finding(
                        'mapped_field_absent_from_selected_set',
                        subject: $externalKey,
                        context: is_string($bindingId) ? ['field_binding_id' => $bindingId] : [],
                    );
                }
            }
        }

        $findings = array_merge($findings, $this->evaluateRequiredProductMappedValues($aggregate));

        if ($metadata !== null && $attributeSetId !== null) {
            $findings = array_merge(
                $findings,
                $this->evaluateDefaultSetStrollerColorRequirement(
                    $aggregate,
                    $mappedBindings,
                    $metadata,
                    $attributeSetId,
                ),
            );
        }

        $findings = array_merge(
            $findings,
            $this->evaluateCategories($aggregate, $configurationSnapshot, $classification),
        );

        if ($nameBindingId !== null) {
            $nameMapped = $aggregate->productValues[$nameBindingId] ?? null;

            if ($nameMapped === null || $this->isEmptyMappedValue($nameMapped->value)) {
                $findings[] = $this->finding('missing_name', subject: $aggregate->productId);
            }
        }

        if (! $aggregate->hasSellableVariants()) {
            $findings[] = $this->finding('no_sellable_variant', subject: $aggregate->productId);

            return new AdobeProductExportSemanticResult(findings: $findings);
        }

        $shippingWeightFindings = $this->evaluateShippingWeightUnitFindings($aggregate, $storeCommerceConfig);
        $findings = array_merge($findings, $shippingWeightFindings);
        $resolvedShippingWeight = $shippingWeightFindings === []
            ? AdobeProductShippingWeightResolver::resolveFromAggregate($aggregate)
            : null;

        $adobeStatus = $this->resolveAdobeStatus($aggregate, $statusBindingId);

        if ($aggregate->hasMultipleSellableVariants()) {
            $configurableResult = $this->evaluateConfigurablePath(
                $aggregate,
                $mappedBindings,
                $skuBindingId,
                $attributeSetId,
                $adobeStatus,
                $metadata,
                $resolvedShippingWeight,
                $exportWriteStatus,
                $exportPlatformWritesPrice,
                $storeCommerceConfig,
            );

            $findings = array_merge($findings, $configurableResult['findings']);

            return new AdobeProductExportSemanticResult(
                findings: $findings,
                operations: $configurableResult['operations'],
            );
        }

        $simpleResult = $this->evaluateSimplePath(
            $aggregate,
            $mappedBindings,
            $skuBindingId,
            $attributeSetId,
            $nameBindingId,
            $adobeStatus,
            $metadata,
            $resolvedShippingWeight,
            $exportWriteStatus,
            $exportPlatformWritesPrice,
            $storeCommerceConfig,
        );
        $findings = array_merge($findings, $simpleResult['findings']);

        return new AdobeProductExportSemanticResult(
            findings: $findings,
            operations: $simpleResult['operations'],
        );
    }

    /**
     * @param  array<string, mixed>  $configurationSnapshot
     * @param  array<string, mixed>|null  $classification
     * @param  list<AdobeProductExportSemanticFinding>  $findings
     */
    private function resolveAttributeSetId(
        ProductExecutionAggregate $aggregate,
        array $configurationSnapshot,
        ?array $classification,
        array &$findings,
    ): ?int {
        if (array_key_exists('adobe_product_classifications', $configurationSnapshot)) {
            if ($classification === null) {
                $findings[] = $this->finding('attribute_set_unconfigured', subject: $aggregate->productId);

                return null;
            }

            $rawAttributeSetId = $classification['provider_attribute_set_id'] ?? null;

            if (is_int($rawAttributeSetId) && $rawAttributeSetId > 0) {
                return $rawAttributeSetId;
            }

            if (is_string($rawAttributeSetId) && ctype_digit($rawAttributeSetId) && (int) $rawAttributeSetId > 0) {
                return (int) $rawAttributeSetId;
            }

            $blockers = $classification['blockers'] ?? [];
            $hasInvalidRemoteSet = is_array($blockers) && array_intersect($blockers, [
                'trusted_remote_attribute_set_unresolved',
                'trusted_remote_attribute_set_conflict',
                'product_attribute_set_override_unavailable',
                'product_type_attribute_set_default_unavailable',
            ]) !== [];

            $findings[] = $this->finding(
                $hasInvalidRemoteSet ? 'attribute_set_invalid' : 'attribute_set_unconfigured',
                subject: $aggregate->productId,
            );

            return null;
        }

        $connectorConfig = $configurationSnapshot['connector_execution_configuration'] ?? [];

        if (! is_array($connectorConfig) || ! isset($connectorConfig['attribute_set_id'])) {
            $findings[] = $this->finding('attribute_set_unconfigured');

            return null;
        }

        $rawAttributeSetId = $connectorConfig['attribute_set_id'];

        if (is_int($rawAttributeSetId) || (is_string($rawAttributeSetId) && ctype_digit($rawAttributeSetId))) {
            return (int) $rawAttributeSetId;
        }

        $findings[] = $this->finding('attribute_set_invalid');

        return null;
    }

    /**
     * @param  array<string, array<string, mixed>>  $mappedBindings
     * @return array{findings: list<AdobeProductExportSemanticFinding>, operations: list<AdobeProductExportSemanticOperation>}
     */
    private function evaluateSimplePath(
        ProductExecutionAggregate $aggregate,
        array $mappedBindings,
        ?string $skuBindingId,
        ?int $attributeSetId,
        ?string $nameBindingId,
        ?int $adobeStatus,
        ?AdobeProductExportExecutionMetadata $metadata,
        ?float $resolvedShippingWeight,
        bool $exportWriteStatus,
        bool $exportPlatformWritesPrice,
        ?AdobeStoreCommerceConfig $storeCommerceConfig,
    ): array {
        $findings = [];
        $operations = [];
        $variantSlice = $aggregate->variants[0] ?? null;

        if ($variantSlice === null) {
            return ['findings' => $findings, 'operations' => $operations];
        }

        $findings = array_merge(
            $findings,
            $this->evaluateVariantCommon($aggregate, $variantSlice, $skuBindingId),
            $this->evaluateRequiredVariantMappedValues($variantSlice),
        );

        $findings = array_merge(
            $findings,
            $this->evaluateSourceOwnedPriceAdvisories($aggregate, $exportPlatformWritesPrice),
        );

        $projectedProduct = $this->projectMappedValues(
            $aggregate->productValues,
            $mappedBindings,
            $metadata,
        );
        $findings = array_merge($findings, $projectedProduct['findings']);

        $projectedVariant = $this->projectMappedValues(
            $variantSlice->values,
            $mappedBindings,
            $metadata,
        );
        $findings = array_merge($findings, $projectedVariant['findings']);

        if ($this->hasBlockingFindings($findings)) {
            return ['findings' => $findings, 'operations' => $operations];
        }

        $sku = $skuBindingId !== null
            ? $this->mappedScalarValue($variantSlice->values[$skuBindingId] ?? null)
            : null;

        $name = $nameBindingId !== null
            ? $this->mappedScalarValue($aggregate->productValues[$nameBindingId] ?? null)
            : null;

        $operations[] = new AdobeProductExportSemanticOperation(
            operation: 'simple_product',
            context: array_merge([
                'product_id' => $aggregate->productId,
                'variant_id' => $variantSlice->variantId,
                'sku' => is_string($sku) ? $sku : (is_scalar($sku) ? (string) $sku : null),
                'attribute_set_id' => $attributeSetId,
                'name' => is_string($name) ? $name : (is_scalar($name) ? (string) $name : null),
                'product_type' => 'simple',
                'visibility' => self::VISIBILITY_CATALOG_SEARCH,
                'visibility_numeric' => self::VISIBILITY_CATALOG_SEARCH_NUMERIC,
                'status' => $adobeStatus,
                'export_write_status' => $exportWriteStatus,
                'export_force_magento_create_disabled_status' => ! $exportPlatformWritesPrice,
                'mapped_product_values' => $projectedProduct['projected'],
                'mapped_variant_values' => $projectedVariant['projected'],
                'resolved_price' => $this->resolveExportResolvedPricePayload(
                    $aggregate,
                    $variantSlice,
                    $exportPlatformWritesPrice,
                    $storeCommerceConfig,
                ),
            ], $this->shippingWeightContext($resolvedShippingWeight)),
        );

        return ['findings' => $findings, 'operations' => $operations];
    }

    /**
     * @param  array<string, array<string, mixed>>  $mappedBindings
     * @return array{findings: list<AdobeProductExportSemanticFinding>, operations: list<AdobeProductExportSemanticOperation>}
     */
    private function evaluateConfigurablePath(
        ProductExecutionAggregate $aggregate,
        array $mappedBindings,
        ?string $skuBindingId,
        ?int $attributeSetId,
        ?int $adobeStatus,
        ?AdobeProductExportExecutionMetadata $metadata,
        ?float $resolvedShippingWeight,
        bool $exportWriteStatus,
        bool $exportPlatformWritesPrice,
        ?AdobeStoreCommerceConfig $storeCommerceConfig,
    ): array {
        $findings = [];
        $operations = [];
        $dimensions = $this->qualifyingConfigurableDimensions($aggregate, $mappedBindings);
        $dimensionBindingIds = array_map(
            static fn (array $dimension): string => $dimension['field_binding_id'],
            $dimensions,
        );

        if ($dimensions === []) {
            $findings[] = $this->finding('no_configurable_dimension', subject: $aggregate->productId);

            return ['findings' => $findings, 'operations' => $operations];
        }

        foreach ($dimensions as $dimension) {
            $externalKey = $dimension['external_field_key'];
            $bindingId = $dimension['field_binding_id'];

            if ($metadata !== null && $metadata->attributeByCode($externalKey) === null) {
                $findings[] = $this->finding(
                    'mapped_field_absent_from_selected_set',
                    subject: $externalKey,
                    context: ['field_binding_id' => $bindingId],
                );
            }

            if ($metadata !== null
                && $metadata->attributeByCode($externalKey) !== null
                && ! $metadata->isConfigurableCompatible($externalKey)
            ) {
                $findings[] = $this->finding(
                    'invalid_configurable_attribute',
                    subject: $externalKey,
                    context: ['field_binding_id' => $bindingId],
                );
            }
        }

        $completeVariantCount = 0;
        /** @var array<string, int> $combinationCounts */
        $combinationCounts = [];
        /** @var array<string, array<string, true>> $usedInternalOptionKeysByBinding */
        $usedInternalOptionKeysByBinding = [];
        /** @var array<string, list<array<string, mixed>>> $resolvedConfigurableByVariant */
        $resolvedConfigurableByVariant = [];

        foreach ($aggregate->variants as $variantSlice) {
            $externalCombination = [];
            $variantComplete = true;
            $resolvedConfigurableValues = [];

            foreach ($dimensions as $dimension) {
                $bindingId = $dimension['field_binding_id'];
                $externalKey = $dimension['external_field_key'];
                $optionMappings = $dimension['option_mappings'];
                $dimensionValue = $this->mappedScalarValue($variantSlice->values[$bindingId] ?? null);

                if ($this->isEmptyMappedValue($dimensionValue)) {
                    $findings[] = $this->finding(
                        'missing_mapped_variant_value',
                        subject: $variantSlice->variantId,
                        context: ['field_binding_id' => $bindingId],
                    );
                    $variantComplete = false;

                    continue;
                }

                $internalKey = is_string($dimensionValue) ? $dimensionValue : (string) $dimensionValue;
                $externalOptionValue = $this->resolveExternalOptionValue($optionMappings, $internalKey);

                if ($externalOptionValue === null) {
                    $findings[] = $this->finding(
                        'missing_option_mapping',
                        subject: $bindingId,
                        context: ['internal_option_key' => $internalKey],
                    );
                    $variantComplete = false;

                    continue;
                }

                if ($metadata !== null && ! $metadata->optionExists($externalKey, $externalOptionValue)) {
                    $findings[] = $this->finding(
                        'external_option_missing_or_stale',
                        subject: $bindingId,
                        context: [
                            'external_field_key' => $externalKey,
                            'external_option_value' => $externalOptionValue,
                        ],
                    );
                }

                $usedInternalOptionKeysByBinding[$bindingId][$internalKey] = true;
                $externalCombination[$externalKey] = $externalOptionValue;

                $attributeMetadata = $metadata?->attributeByCode($externalKey);
                $resolvedConfigurableValues[] = [
                    'field_binding_id' => $bindingId,
                    'external_field_key' => $externalKey,
                    'attribute_id' => $attributeMetadata?->attributeId,
                    'internal_option_key' => $internalKey,
                    'value_index' => $externalOptionValue,
                ];
            }

            $resolvedConfigurableByVariant[$variantSlice->variantId] = $resolvedConfigurableValues;

            $findings = array_merge(
                $findings,
                $this->evaluateVariantCommon($aggregate, $variantSlice, $skuBindingId),
                $this->evaluateRequiredVariantMappedValues($variantSlice, $dimensionBindingIds),
            );

            $projectedVariant = $this->projectMappedValues(
                $variantSlice->values,
                $mappedBindings,
                $metadata,
                $dimensionBindingIds,
            );
            $findings = array_merge($findings, $projectedVariant['findings']);

            if ($variantComplete && $externalCombination !== []) {
                $completeVariantCount++;
                $parts = [];

                foreach ($externalCombination as $key => $value) {
                    $parts[] = $key.'='.$value;
                }

                $combinationKey = implode('|', $parts);
                $combinationCounts[$combinationKey] = ($combinationCounts[$combinationKey] ?? 0) + 1;
            }
        }

        $findings = array_merge(
            $findings,
            $this->evaluateSourceOwnedPriceAdvisories($aggregate, $exportPlatformWritesPrice),
        );

        if ($this->hasFindingCode($findings, 'missing_mapped_variant_value')) {
            $findings[] = $this->finding('configurable_variants_incomplete', subject: $aggregate->productId);
        }

        if ($completeVariantCount < count($aggregate->variants)) {
            return ['findings' => $findings, 'operations' => $operations];
        }

        foreach ($combinationCounts as $combinationKey => $count) {
            if ($count > 1) {
                $findings[] = $this->finding(
                    'duplicate_configurable_combination',
                    subject: $aggregate->productId,
                    context: ['combination' => $combinationKey],
                );
            }
        }

        $projectedProduct = $this->projectMappedValues(
            $aggregate->productValues,
            $mappedBindings,
            $metadata,
        );
        $findings = array_merge($findings, $projectedProduct['findings']);

        if ($this->hasBlockingFindings($findings)) {
            return ['findings' => $findings, 'operations' => $operations];
        }

        $nameBindingId = $this->findBindingIdByExternalKeyFromIndexed($mappedBindings, 'name');
        $name = $nameBindingId !== null
            ? $this->mappedScalarValue($aggregate->productValues[$nameBindingId] ?? null)
            : null;

        $operations[] = new AdobeProductExportSemanticOperation(
            operation: 'configurable_parent',
            context: [
                'product_id' => $aggregate->productId,
                'attribute_set_id' => $attributeSetId,
                'name' => is_string($name) ? $name : (is_scalar($name) ? (string) $name : null),
                'product_type' => 'configurable',
                'visibility' => self::VISIBILITY_CATALOG_SEARCH,
                'visibility_numeric' => self::VISIBILITY_CATALOG_SEARCH_NUMERIC,
                'status' => $adobeStatus,
                'export_write_status' => $exportWriteStatus,
                'export_force_magento_create_disabled_status' => ! $exportPlatformWritesPrice,
                'mapped_product_values' => $projectedProduct['projected'],
            ],
        );

        foreach ($dimensions as $dimension) {
            $externalKey = $dimension['external_field_key'];
            $bindingId = $dimension['field_binding_id'];
            $attributeMetadata = $metadata?->attributeByCode($externalKey);

            $operations[] = new AdobeProductExportSemanticOperation(
                operation: 'configurable_attribute',
                context: [
                    'external_field_key' => $externalKey,
                    'field_binding_id' => $bindingId,
                    'attribute_id' => $attributeMetadata?->attributeId,
                ],
            );

            $usedInternalKeys = $usedInternalOptionKeysByBinding[$bindingId] ?? [];

            foreach ($dimension['option_mappings'] as $optionMapping) {
                $internalKey = $optionMapping['internal_option_key'] ?? null;
                $externalValue = $optionMapping['external_option_value'] ?? null;

                if (! is_string($internalKey) || ! is_string($externalValue)) {
                    continue;
                }

                if (! isset($usedInternalKeys[$internalKey])) {
                    continue;
                }

                $operations[] = new AdobeProductExportSemanticOperation(
                    operation: 'option_assignment',
                    context: [
                        'field_binding_id' => $bindingId,
                        'external_field_key' => $externalKey,
                        'attribute_id' => $attributeMetadata?->attributeId,
                        'internal_option_key' => $internalKey,
                        'external_option_value' => $externalValue,
                        'value_index' => $externalValue,
                    ],
                );
            }
        }

        foreach ($aggregate->variants as $variantSlice) {
            $sku = $skuBindingId !== null
                ? $this->mappedScalarValue($variantSlice->values[$skuBindingId] ?? null)
                : null;

            $projectedVariant = $this->projectMappedValues(
                $variantSlice->values,
                $mappedBindings,
                $metadata,
                $dimensionBindingIds,
            );

            $operations[] = new AdobeProductExportSemanticOperation(
                operation: 'simple_child',
                context: array_merge([
                    'product_id' => $aggregate->productId,
                    'variant_id' => $variantSlice->variantId,
                    'sku' => is_string($sku) ? $sku : (is_scalar($sku) ? (string) $sku : null),
                    'attribute_set_id' => $attributeSetId,
                    'product_type' => 'simple',
                    'visibility' => self::VISIBILITY_NOT_VISIBLE,
                    'visibility_numeric' => self::VISIBILITY_NOT_VISIBLE_NUMERIC,
                    'status' => $adobeStatus,
                    'export_write_status' => $exportWriteStatus,
                    'export_force_magento_create_disabled_status' => ! $exportPlatformWritesPrice,
                    'name' => is_string($name) ? $name : (is_scalar($name) ? (string) $name : null),
                    'mapped_product_values' => AdobeProductRoutingFieldPolicy::withoutRoutingValues($projectedProduct['projected']),
                    'mapped_variant_values' => $projectedVariant['projected'],
                    'resolved_configurable_values' => $resolvedConfigurableByVariant[$variantSlice->variantId] ?? [],
                    'resolved_price' => $this->resolveExportResolvedPricePayload(
                        $aggregate,
                        $variantSlice,
                        $exportPlatformWritesPrice,
                        $storeCommerceConfig,
                    ),
                ], $this->shippingWeightContext($resolvedShippingWeight)),
            );

            $operations[] = new AdobeProductExportSemanticOperation(
                operation: 'child_link',
                context: [
                    'product_id' => $aggregate->productId,
                    'variant_id' => $variantSlice->variantId,
                ],
            );
        }

        return ['findings' => $findings, 'operations' => $operations];
    }

    /**
     * @param  array<string, array<string, mixed>>  $mappedBindings
     * @return list<array{
     *     field_binding_id: string,
     *     external_field_key: string,
     *     option_mappings: list<array<string, mixed>>
     * }>
     */
    private function qualifyingConfigurableDimensions(
        ProductExecutionAggregate $aggregate,
        array $mappedBindings,
    ): array {
        $dimensions = [];

        foreach ($mappedBindings as $bindingId => $mapping) {
            $externalFieldKey = $mapping['external_field_key'] ?? null;

            if (! is_string($externalFieldKey) || $externalFieldKey === '') {
                continue;
            }

            /** @var array<string, true> $distinctValues */
            $distinctValues = [];

            foreach ($aggregate->variants as $variantSlice) {
                $mapped = $variantSlice->values[$bindingId] ?? null;

                if ($mapped === null) {
                    continue;
                }

                if ($mapped->objectType !== FieldObjectType::ProductVariant) {
                    continue;
                }

                if ($mapped->dataType !== AttributeDataType::Select) {
                    continue;
                }

                if ($mapped->isMultiValue) {
                    continue;
                }

                $value = $mapped->value;

                if ($this->isEmptyMappedValue($value)) {
                    continue;
                }

                $distinctValues[is_string($value) ? $value : (string) $value] = true;
            }

            if (count($distinctValues) < 2) {
                continue;
            }

            $optionMappings = $mapping['option_mappings'] ?? [];

            $dimensions[] = [
                'field_binding_id' => $bindingId,
                'external_field_key' => $externalFieldKey,
                'option_mappings' => is_array($optionMappings) ? $optionMappings : [],
            ];
        }

        usort(
            $dimensions,
            static fn (array $left, array $right): int => strcmp($left['field_binding_id'], $right['field_binding_id']),
        );

        return $dimensions;
    }

    /**
     * @param  array<string, MappedFieldValue>  $values
     * @param  array<string, array<string, mixed>>  $mappedBindings
     * @param  list<string>  $dimensionBindingIds
     * @return array{projected: array<string, mixed>, findings: list<AdobeProductExportSemanticFinding>}
     */
    private function projectMappedValues(
        array $values,
        array $mappedBindings,
        ?AdobeProductExportExecutionMetadata $metadata,
        array $dimensionBindingIds = [],
    ): array {
        $findings = [];
        $projected = [];

        foreach ($values as $bindingId => $mapped) {
            $mapping = $mappedBindings[$bindingId] ?? null;
            $externalFieldKey = is_array($mapping) ? ($mapping['external_field_key'] ?? null) : null;
            $optionMappings = is_array($mapping) ? ($mapping['option_mappings'] ?? []) : [];

            $attributeMetadata = is_string($externalFieldKey) && $externalFieldKey !== ''
                ? $metadata?->attributeByCode($externalFieldKey)
                : null;

            $entry = [
                'internal_code' => $mapped->internalCode,
                'internal_value' => $mapped->value,
                'external_value' => $mapped->value,
                'external_frontend_input' => $attributeMetadata?->frontendInput,
                'external_scope' => $attributeMetadata?->scope,
                'external_is_required' => $attributeMetadata?->isRequired,
            ];

            // A Brand is text for a text attribute, but a Magento select needs an explicitly mapped option.
            $usesOptionMapping = ($mapped->dataType === AttributeDataType::Select && ! $mapped->isMultiValue)
                || ($mapped->optionKey !== null && $attributeMetadata?->frontendInput === 'select');

            if ($usesOptionMapping) {
                if ($this->isEmptyMappedValue($mapped->value)) {
                    $entry['external_value'] = null;
                } else {
                    $internalKey = $mapped->optionKey ?? (string) $mapped->value;
                    $externalOptionValue = $this->resolveExternalOptionValue(
                        is_array($optionMappings) ? $optionMappings : [],
                        $internalKey,
                    );

                    if ($externalOptionValue === null) {
                        $findings[] = $this->finding(
                            'missing_option_mapping',
                            subject: $bindingId,
                            context: ['internal_option_key' => $internalKey],
                        );
                        $entry['external_value'] = null;
                    } else {
                        if ($metadata !== null
                            && is_string($externalFieldKey)
                            && ! $metadata->optionExists($externalFieldKey, $externalOptionValue)
                        ) {
                            $findings[] = $this->finding(
                                'external_option_missing_or_stale',
                                subject: $bindingId,
                                context: [
                                    'external_field_key' => $externalFieldKey,
                                    'external_option_value' => $externalOptionValue,
                                ],
                            );
                        }

                        $entry['external_value'] = $externalOptionValue;
                    }
                }
            } elseif (($externalFieldKey ?? '') === 'status') {
                $entry['external_value'] = $this->mapPlatformActiveToAdobeStatus($mapped->value);
            }

            if (in_array($bindingId, $dimensionBindingIds, true)) {
                $entry['is_configurable_dimension'] = true;
            }

            $entry['external_field_key'] = is_string($externalFieldKey) && $externalFieldKey !== ''
                ? $externalFieldKey
                : null;

            $projected[$bindingId] = $entry;
        }

        return ['projected' => $projected, 'findings' => $findings];
    }

    /**
     * @return list<AdobeProductExportSemanticFinding>
     */
    private function evaluateRequiredProductMappedValues(ProductExecutionAggregate $aggregate): array
    {
        $findings = [];

        foreach ($aggregate->productValues as $bindingId => $mapped) {
            if ($mapped->isRequired && $this->isEmptyMappedValue($mapped->value)) {
                $findings[] = $this->finding('missing_mapped_product_value', subject: $bindingId);
            }
        }

        return $findings;
    }

    /**
     * @param  list<string>  $dimensionBindingIds
     * @return list<AdobeProductExportSemanticFinding>
     */
    private function evaluateRequiredVariantMappedValues(
        ProductVariantExecutionSlice $variantSlice,
        array $dimensionBindingIds = [],
    ): array {
        $findings = [];

        foreach ($variantSlice->values as $bindingId => $mapped) {
            if (in_array($bindingId, $dimensionBindingIds, true)) {
                continue;
            }

            if ($mapped->isRequired && $this->isEmptyMappedValue($mapped->value)) {
                $findings[] = $this->finding(
                    'missing_mapped_variant_value',
                    subject: $variantSlice->variantId,
                    context: ['field_binding_id' => $bindingId],
                );
            }
        }

        return $findings;
    }

    /**
     * @param  list<array<string, mixed>>  $optionMappings
     */
    private function resolveExternalOptionValue(array $optionMappings, string $internalKey): ?string
    {
        foreach ($optionMappings as $optionMapping) {
            if (($optionMapping['internal_option_key'] ?? null) === $internalKey) {
                $externalOptionValue = $optionMapping['external_option_value'] ?? null;

                return is_string($externalOptionValue) ? $externalOptionValue : null;
            }
        }

        return null;
    }

    /**
     * @return list<AdobeProductExportSemanticFinding>
     */
    private function evaluateVariantCommon(
        ProductExecutionAggregate $aggregate,
        ProductVariantExecutionSlice $variantSlice,
        ?string $skuBindingId,
    ): array {
        $findings = [];

        if ($skuBindingId !== null) {
            $sku = $this->mappedScalarValue($variantSlice->values[$skuBindingId] ?? null);

            if ($this->isEmptyMappedValue($sku)) {
                $findings[] = $this->finding('missing_sku', subject: $variantSlice->variantId);
            }
        }

        $platformWritesPrice = $this->fieldOwnershipResolver->platformWritesForAggregate($aggregate, 'price');

        if ($variantSlice->priceResolutionStatus === 'unavailable' && $platformWritesPrice) {
            $findings[] = $this->finding('price_unavailable', subject: $variantSlice->variantId);
        } elseif ($variantSlice->priceResolutionStatus === 'configuration_error') {
            $findings[] = $this->finding('price_configuration_error', subject: $variantSlice->variantId);
        }

        return $findings;
    }

    /**
     * @return list<AdobeProductExportSemanticFinding>
     */
    private function evaluateSourceOwnedPriceAdvisories(
        ProductExecutionAggregate $aggregate,
        bool $exportPlatformWritesPrice,
    ): array {
        if ($exportPlatformWritesPrice) {
            return [];
        }

        return [
            $this->finding(
                'price_owned_by_source',
                subject: $aggregate->productId,
                isBlocking: false,
            ),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function resolveExportResolvedPricePayload(
        ProductExecutionAggregate $aggregate,
        ProductVariantExecutionSlice $variantSlice,
        bool $exportPlatformWritesPrice,
        ?AdobeStoreCommerceConfig $storeCommerceConfig,
    ): ?array {
        if (! $exportPlatformWritesPrice) {
            $currency = $storeCommerceConfig?->baseCurrency ?? 'UAH';
            $technical = (float) config('adobe.magento_create_technical_price', 0.0);

            return [
                'effective_net_price' => $technical,
                'gross_price' => $technical,
                'currency' => $currency,
                'vat_rate' => 0.0,
                'source' => 'source_owned_magento_create_technical_price',
            ];
        }

        return $this->serializeResolvedPrice($variantSlice->resolvedPrice);
    }

    private function resolveAdobeStatus(ProductExecutionAggregate $aggregate, ?string $statusBindingId): ?int
    {
        if ($statusBindingId === null) {
            return null;
        }

        $mapped = $aggregate->productValues[$statusBindingId] ?? null;

        if ($mapped === null) {
            return null;
        }

        return $this->mapPlatformActiveToAdobeStatus($mapped->value);
    }

    private function mapPlatformActiveToAdobeStatus(mixed $value): int
    {
        if ($value === true || $value === 1 || $value === '1') {
            return 1;
        }

        return 2;
    }

    private function isEmptyMappedValue(mixed $value): bool
    {
        return $value === null || $value === '';
    }

    private function serializeResolvedPrice(?ResolvedPrice $resolvedPrice): ?array
    {
        if ($resolvedPrice === null) {
            return null;
        }

        return [
            'effective_net_price' => $resolvedPrice->effectiveNetPrice,
            'gross_price' => $resolvedPrice->grossPrice,
            'currency' => $resolvedPrice->currency,
            'vat_rate' => $resolvedPrice->vatRate,
            'source' => $resolvedPrice->source,
        ];
    }

    /**
     * @param  array<string, mixed>  $configurationSnapshot
     * @return array<string, mixed>|null
     */
    private function classificationForProduct(
        ProductExecutionAggregate $aggregate,
        array $configurationSnapshot,
    ): ?array {
        $classifications = $configurationSnapshot['adobe_product_classifications'] ?? null;

        if (! is_array($classifications) || ! array_is_list($classifications)) {
            return null;
        }

        foreach ($classifications as $classification) {
            if (! is_array($classification)) {
                continue;
            }

            if ((string) ($classification['product_id'] ?? '') === (string) $aggregate->productId) {
                return $classification;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $configurationSnapshot
     * @param  array<string, mixed>|null  $classification
     * @return list<AdobeProductExportSemanticFinding>
     */
    private function evaluateCategories(
        ProductExecutionAggregate $aggregate,
        array $configurationSnapshot,
        ?array $classification,
    ): array {
        if (array_key_exists('adobe_product_classifications', $configurationSnapshot)) {
            if ($classification === null) {
                return [$this->finding('missing_category_mapping', subject: $aggregate->productId)];
            }

            $categoryIds = $classification['external_category_ids'] ?? null;

            if (! is_array($categoryIds) || ! array_is_list($categoryIds) || $categoryIds === []) {
                return [$this->finding('missing_category_mapping', subject: $aggregate->productId)];
            }

            $findings = [];

            foreach ($categoryIds as $categoryId) {
                $value = is_int($categoryId) ? (string) $categoryId : trim((string) $categoryId);

                if (preg_match('/^[1-9][0-9]*$/', $value) !== 1) {
                    $findings[] = $this->finding(
                        'invalid_category_mapping',
                        subject: $aggregate->productId,
                        context: ['external_category_id' => $value],
                    );
                }
            }

            return $findings;
        }

        if ($aggregate->categoryId === null) {
            return [];
        }

        $externalCategoryId = $this->categoryMappingValue($configurationSnapshot, $aggregate->categoryId);

        if ($externalCategoryId === null) {
            return [$this->finding(
                'missing_category_mapping',
                subject: (string) $aggregate->categoryId,
                context: ['category_id' => $aggregate->categoryId],
            )];
        }

        if (preg_match('/^[1-9][0-9]*$/', $externalCategoryId) !== 1) {
            return [$this->finding(
                'invalid_category_mapping',
                subject: (string) $aggregate->categoryId,
                context: [
                    'category_id' => $aggregate->categoryId,
                    'external_category_id' => $externalCategoryId,
                ],
            )];
        }

        return [];
    }

    /**
     * @param  array<string, mixed>  $configurationSnapshot
     */
    private function categoryMappingValue(array $configurationSnapshot, int $categoryId): ?string
    {
        $mappings = $configurationSnapshot['category_mappings'] ?? [];

        if (! is_array($mappings) || ! array_is_list($mappings)) {
            return null;
        }

        foreach ($mappings as $mapping) {
            if (! is_array($mapping)) {
                continue;
            }

            $mappedCategoryId = $mapping['category_id'] ?? null;
            $externalCategoryId = $mapping['external_category_id'] ?? null;

            if ((int) $mappedCategoryId === $categoryId
                && is_string($externalCategoryId)
                && trim($externalCategoryId) !== ''
            ) {
                return trim($externalCategoryId);
            }
        }

        return null;
    }

    private function mappedScalarValue(?MappedFieldValue $mapped): mixed
    {
        return $mapped?->value;
    }

    /**
     * @param  list<array<string, mixed>>  $fieldMappings
     * @return array<string, array<string, mixed>>
     */
    private function indexedFieldMappings(array $fieldMappings): array
    {
        $indexed = [];

        foreach ($fieldMappings as $mapping) {
            $bindingId = $mapping['field_binding_id'] ?? null;

            if (! is_string($bindingId)) {
                continue;
            }

            $indexed[$bindingId] = $mapping;
        }

        return $indexed;
    }

    /**
     * @param  list<array<string, mixed>>  $fieldMappings
     */
    private function findBindingIdByExternalKey(array $fieldMappings, string $externalFieldKey): ?string
    {
        foreach ($fieldMappings as $mapping) {
            if (($mapping['external_field_key'] ?? null) === $externalFieldKey) {
                $bindingId = $mapping['field_binding_id'] ?? null;

                return is_string($bindingId) ? $bindingId : null;
            }
        }

        return null;
    }

    /**
     * @param  array<string, array<string, mixed>>  $mappedBindings
     */
    private function findBindingIdByExternalKeyFromIndexed(array $mappedBindings, string $externalFieldKey): ?string
    {
        foreach ($mappedBindings as $bindingId => $mapping) {
            if (($mapping['external_field_key'] ?? null) === $externalFieldKey) {
                return $bindingId;
            }
        }

        return null;
    }

    /**
     * @param  list<AdobeProductExportSemanticFinding>  $findings
     */
    private function hasBlockingFindings(array $findings): bool
    {
        foreach ($findings as $finding) {
            if ($finding->isBlocking) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<AdobeProductExportSemanticFinding>  $findings
     */
    private function hasFindingCode(array $findings, string $code): bool
    {
        foreach ($findings as $finding) {
            if ($finding->code === $code) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<array<string, mixed>>  $fieldMappings
     * @return list<AdobeProductExportSemanticFinding>
     */
    private function findEffectiveExternalKeyConflicts(array $fieldMappings): array
    {
        $owners = [];
        $findings = [];

        foreach ($fieldMappings as $mapping) {
            $externalKey = $mapping['external_field_key'] ?? null;
            $bindingId = $mapping['field_binding_id'] ?? null;

            if (! is_string($externalKey) || $externalKey === '' || ! is_string($bindingId) || $bindingId === '') {
                continue;
            }

            if (isset($owners[$externalKey]) && $owners[$externalKey] !== $bindingId) {
                $findings[] = $this->finding(
                    'effective_mapping_external_key_conflict',
                    subject: $externalKey,
                    context: [
                        'field_binding_id' => $bindingId,
                        'conflicting_field_binding_id' => $owners[$externalKey],
                    ],
                );
            }

            $owners[$externalKey] = $bindingId;
        }

        return $findings;
    }

    /**
     * @return list<AdobeProductExportSemanticFinding>
     */
    private function evaluateShippingWeightUnitFindings(
        ProductExecutionAggregate $aggregate,
        ?AdobeStoreCommerceConfig $storeCommerceConfig,
    ): array {
        $weight = AdobeProductShippingWeightResolver::resolveFromAggregate($aggregate);

        if ($weight === null || $storeCommerceConfig === null) {
            return [];
        }

        if (AdobeMagentoWeightUnitNormalizer::platformUnitMatchesStoreUnit(
            AdobeProductPlatformMassUnit::KILOGRAM,
            $storeCommerceConfig->weightUnit,
        )) {
            return [];
        }

        return [
            $this->finding(
                'adobe_weight_unit_mismatch',
                subject: $aggregate->productId,
                context: [
                    'platform_unit' => AdobeProductPlatformMassUnit::KILOGRAM,
                    'adobe_weight_unit' => $storeCommerceConfig->weightUnit,
                ],
            ),
        ];
    }

    /**
     * @return array<string, float>
     */
    private function shippingWeightContext(?float $resolvedShippingWeight): array
    {
        if ($resolvedShippingWeight === null) {
            return [];
        }

        return ['resolved_shipping_weight' => $resolvedShippingWeight];
    }

    /**
     * @param  array<string, scalar|null>  $context
     */
    /**
     * @param  array<string, array<string, mixed>>  $mappedBindings
     * @return list<AdobeProductExportSemanticFinding>
     */
    private function evaluateDefaultSetStrollerColorRequirement(
        ProductExecutionAggregate $aggregate,
        array $mappedBindings,
        AdobeProductExportExecutionMetadata $metadata,
        int $attributeSetId,
    ): array {
        $scopedMetadata = $metadata->forAttributeSetId($attributeSetId);
        $attribute = $scopedMetadata->attributeByCode('c_strollers_color');

        if ($attribute === null || $attribute->isRequired !== true) {
            return [];
        }

        if ($this->hasMappedStrollerColorValue($aggregate, $mappedBindings)) {
            return [];
        }

        $attributeSetName = '';

        foreach ($scopedMetadata->attributeSets as $attributeSet) {
            if (($attributeSet['attribute_set_id'] ?? null) === $attributeSetId) {
                $attributeSetName = (string) ($attributeSet['attribute_set_name'] ?? '');

                break;
            }
        }

        return [$this->finding('default_set_requires_stroller_color', subject: $aggregate->productId, context: [
            'attribute_set_name' => $attributeSetName,
            'attribute_set_id' => $attributeSetId,
        ])];
    }

    /**
     * @param  array<string, array<string, mixed>>  $mappedBindings
     */
    private function hasMappedStrollerColorValue(
        ProductExecutionAggregate $aggregate,
        array $mappedBindings,
    ): bool {
        foreach ($mappedBindings as $bindingId => $mapping) {
            if (($mapping['external_field_key'] ?? null) !== 'c_strollers_color') {
                continue;
            }

            $bindingId = (string) $bindingId;
            $productMapped = $aggregate->productValues[$bindingId] ?? null;

            if ($productMapped !== null && ! $this->isEmptyMappedValue($productMapped->value)) {
                return true;
            }

            foreach ($aggregate->variants as $variantSlice) {
                $variantMapped = $variantSlice->values[$bindingId] ?? null;

                if ($variantMapped !== null && ! $this->isEmptyMappedValue($variantMapped->value)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function finding(string $code, string $subject = '', array $context = [], bool $isBlocking = true): AdobeProductExportSemanticFinding
    {
        return new AdobeProductExportSemanticFinding($code, $subject, $context, $isBlocking);
    }
}
