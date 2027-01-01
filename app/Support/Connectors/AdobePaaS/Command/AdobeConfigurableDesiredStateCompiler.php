<?php

namespace App\Support\Connectors\AdobePaaS\Command;

use App\Models\Product;
use App\Services\Connectors\ProductExportFieldOwnershipResolver;
use App\Support\Connectors\AdobePaaS\AdobeAttributeMetadata;
use App\Support\Connectors\AdobePaaS\AdobeProductExportExecutionMetadata;
use App\Support\Connectors\AdobePaaS\AdobeProductProviderManagedAttributes;
use App\Support\Connectors\AdobePaaS\AdobeProductRoutingFieldPolicy;
use App\Support\Connectors\AdobePaaS\Semantic\AdobeProductExportSemanticOperation;
use App\Support\Connectors\AdobePaaS\Semantic\AdobeProductExportSemanticResult;
use Illuminate\Support\Facades\Schema;

final class AdobeConfigurableDesiredStateCompiler
{
    private const int MAGENTO_CREATE_DISABLED_STATUS = 2;

    /** @var list<string> */
    private const CONNECTOR_OWNED_EXTERNAL_KEYS = [
        'sku',
        'name',
        'status',
        'visibility',
        'price',
        'type_id',
        'attribute_set_id',
    ];

    public function __construct(
        private readonly AdobeConfigurableParentSkuGenerator $parentSkuGenerator,
        private readonly ProductExportFieldOwnershipResolver $fieldOwnershipResolver = new ProductExportFieldOwnershipResolver,
    ) {}

    /**
     * @throws AdobeProductCommandCompilationException
     */
    public function compile(
        AdobeProductExportSemanticResult $semanticResult,
        string $workspaceId,
        ?AdobeProductExportExecutionMetadata $metadata,
        ?string $trustedExistingParentSku = null,
    ): AdobeConfigurableDesiredState {
        if ($semanticResult->hasBlockingFindings()) {
            throw AdobeProductCommandCompilationException::blockingSemanticFindings();
        }

        $parentOperation = $this->extractSingleOperation($semanticResult, 'configurable_parent');
        $parentContext = $parentOperation->context;

        $productId = $this->requireInt($parentContext, 'product_id', 'product_id');
        $trustedExistingParentSku = is_string($trustedExistingParentSku) ? trim($trustedExistingParentSku) : null;
        $parentSku = $trustedExistingParentSku !== '' && $trustedExistingParentSku !== null
            ? $trustedExistingParentSku
            : $this->parentSkuGenerator->generate($workspaceId, $productId);

        $name = $this->requireString($parentContext, 'name');
        $attributeSetId = $this->requireInt($parentContext, 'attribute_set_id', 'attribute_set_id');
        $visibilityNumeric = $this->requireInt($parentContext, 'visibility_numeric', 'visibility_numeric');
        $writeStatus = $this->resolveParentWriteStatus($parentContext, $productId);
        if ($writeStatus) {
            $status = $this->requireInt($parentContext, 'status', 'status');
        } else {
            $status = self::MAGENTO_CREATE_DISABLED_STATUS;
        }

        $ordinaryCustomAttributes = $this->compileMappedCustomAttributes($parentContext['mapped_product_values'] ?? []);
        $attributeOperations = $this->operationsOfType($semanticResult, 'configurable_attribute');
        $optionAssignments = $this->operationsOfType($semanticResult, 'option_assignment');
        $options = $this->compileOptions($attributeOperations, $optionAssignments, $metadata);
        [$createCustomAttributes, $bootstrapAttributeCodes] = $this->withRequiredDimensionBootstrap(
            $ordinaryCustomAttributes,
            $options,
            $metadata,
        );

        $parent = new AdobeProductParentDesiredState(
            productId: $productId,
            sku: $parentSku,
            name: $name,
            attributeSetId: $attributeSetId,
            typeId: 'configurable',
            status: $status,
            visibility: $visibilityNumeric,
            customAttributes: $ordinaryCustomAttributes,
            writeStatus: $writeStatus,
        );
        $createParent = new AdobeProductParentDesiredState(
            productId: $productId,
            sku: $parentSku,
            name: $name,
            attributeSetId: $attributeSetId,
            typeId: 'configurable',
            status: self::MAGENTO_CREATE_DISABLED_STATUS,
            visibility: $visibilityNumeric,
            customAttributes: $createCustomAttributes,
            writeStatus: $writeStatus,
        );

        $childOperations = $this->operationsOfType($semanticResult, 'simple_child');
        $linkOperations = $this->operationsOfType($semanticResult, 'child_link');

        $activeChildVariantIds = [];
        $childLinks = [];
        $activeChildSkus = [];
        $seenVariantIds = [];

        foreach ($childOperations as $childOperation) {
            $variantId = $this->requireString($childOperation->context, 'variant_id');
            $childSku = $this->requireString($childOperation->context, 'sku');

            if ($childSku === $parentSku || isset($activeChildSkus[$childSku]) || isset($seenVariantIds[$variantId])) {
                throw AdobeProductCommandCompilationException::unsupportedOperation('configurable_family_sku_collision');
            }

            $activeChildSkus[$childSku] = true;
            $seenVariantIds[$variantId] = true;
            $activeChildVariantIds[] = $variantId;
        }

        sort($activeChildVariantIds, SORT_STRING);

        foreach ($linkOperations as $linkOperation) {
            $variantId = $this->requireString($linkOperation->context, 'variant_id');
            $childOperation = $this->findChildOperation($childOperations, $variantId);
            $childSku = $this->requireString($childOperation->context, 'sku');

            $childLinks[] = new AdobeConfigurableChildLinkDesiredState(
                variantId: $variantId,
                childSku: $childSku,
            );
        }

        usort(
            $childLinks,
            static fn (AdobeConfigurableChildLinkDesiredState $left, AdobeConfigurableChildLinkDesiredState $right): int => strcmp($left->variantId, $right->variantId),
        );

        return new AdobeConfigurableDesiredState(
            productId: $productId,
            parentSku: $parentSku,
            parent: $parent,
            options: $options,
            activeChildVariantIds: $activeChildVariantIds,
            childLinks: $childLinks,
            createParent: $createParent,
            bootstrapAttributeCodes: $bootstrapAttributeCodes,
        );
    }

    /**
     * @param  array<string, mixed>  $ordinary
     * @param  list<AdobeConfigurableOptionDesiredState>  $options
     * @return array{0:array<string, mixed>,1:list<string>}
     */
    private function withRequiredDimensionBootstrap(
        array $ordinary,
        array $options,
        ?AdobeProductExportExecutionMetadata $metadata,
    ): array {
        $create = $ordinary;
        $bootstrapCodes = [];

        foreach ($options as $option) {
            $attribute = $metadata?->attributeByCode($option->externalFieldKey);

            if (! $attribute instanceof AdobeAttributeMetadata
                || $attribute->isRequired !== true
                || array_key_exists($option->externalFieldKey, $ordinary)
                || $option->values === []
            ) {
                continue;
            }

            $create[$option->externalFieldKey] = $option->values[0]->valueIndex;
            $bootstrapCodes[] = $option->externalFieldKey;
        }

        ksort($create);
        sort($bootstrapCodes, SORT_STRING);

        return [$create, $bootstrapCodes];
    }

    /**
     * @param  list<AdobeProductExportSemanticOperation>  $attributeOperations
     * @param  list<AdobeProductExportSemanticOperation>  $optionAssignments
     * @return list<AdobeConfigurableOptionDesiredState>
     *
     * @throws AdobeProductCommandCompilationException
     */
    private function compileOptions(
        array $attributeOperations,
        array $optionAssignments,
        ?AdobeProductExportExecutionMetadata $metadata,
    ): array {
        $options = [];
        $position = 0;

        foreach ($attributeOperations as $attributeOperation) {
            $externalFieldKey = $this->requireString($attributeOperation->context, 'external_field_key');
            $attributeId = $this->requireInt($attributeOperation->context, 'attribute_id', 'attribute_id');
            $bindingId = $attributeOperation->context['field_binding_id'] ?? null;

            $values = [];

            foreach ($optionAssignments as $optionAssignment) {
                if (($optionAssignment->context['field_binding_id'] ?? null) !== $bindingId) {
                    continue;
                }

                $valueIndexRaw = $optionAssignment->context['value_index'] ?? null;
                $valueIndex = AdobeConfigurableValueIndexNormalizer::normalize($valueIndexRaw);

                if ($valueIndex === null) {
                    throw AdobeProductCommandCompilationException::missingField('value_index');
                }

                $values[] = new AdobeConfigurableOptionValueDesiredState(
                    valueIndex: $valueIndex,
                );
            }

            usort(
                $values,
                static fn (AdobeConfigurableOptionValueDesiredState $left, AdobeConfigurableOptionValueDesiredState $right): int => $left->valueIndex <=> $right->valueIndex,
            );

            $attribute = $metadata?->attributeByCode($externalFieldKey);
            if ($metadata !== null) {
                if (! $attribute instanceof AdobeAttributeMetadata
                    || $attribute->attributeId !== $attributeId
                    || ($attribute->applyTo !== [] && ! in_array('configurable', $attribute->applyTo, true))
                ) {
                    throw AdobeProductCommandCompilationException::unsupportedOperation('configurable_attribute_metadata_invalid');
                }

                foreach ($values as $value) {
                    if (! array_key_exists((string) $value->valueIndex, $attribute->options)) {
                        throw AdobeProductCommandCompilationException::unsupportedOperation('configurable_option_value_invalid');
                    }
                }
            }

            $options[] = new AdobeConfigurableOptionDesiredState(
                externalFieldKey: $externalFieldKey,
                attributeId: $attributeId,
                label: $this->resolveDimensionLabel($metadata, $externalFieldKey),
                position: $position,
                values: $values,
            );

            $position++;
        }

        return $options;
    }

    private function resolveDimensionLabel(
        ?AdobeProductExportExecutionMetadata $metadata,
        string $externalFieldKey,
    ): string {
        $attribute = $metadata?->attributeByCode($externalFieldKey);

        if ($attribute instanceof AdobeAttributeMetadata) {
            $defaultLabel = $attribute->defaultFrontendLabel;

            if (is_string($defaultLabel) && $defaultLabel !== '') {
                return $defaultLabel;
            }
        }

        return $externalFieldKey;
    }

    /**
     * @param  list<AdobeProductExportSemanticOperation>  $childOperations
     *
     * @throws AdobeProductCommandCompilationException
     */
    private function findChildOperation(array $childOperations, string $variantId): AdobeProductExportSemanticOperation
    {
        foreach ($childOperations as $childOperation) {
            if ((string) ($childOperation->context['variant_id'] ?? '') === $variantId) {
                return $childOperation;
            }
        }

        throw AdobeProductCommandCompilationException::missingField('simple_child');
    }

    /**
     * @throws AdobeProductCommandCompilationException
     */
    private function extractSingleOperation(
        AdobeProductExportSemanticResult $semanticResult,
        string $operationType,
    ): AdobeProductExportSemanticOperation {
        $operations = $this->operationsOfType($semanticResult, $operationType);

        if ($operations === []) {
            throw AdobeProductCommandCompilationException::unsupportedOperation($operationType);
        }

        if (count($operations) !== 1) {
            throw AdobeProductCommandCompilationException::unsupportedOperation($operationType.'_duplicate');
        }

        return $operations[0];
    }

    /**
     * @return list<AdobeProductExportSemanticOperation>
     */
    private function operationsOfType(
        AdobeProductExportSemanticResult $semanticResult,
        string $operationType,
    ): array {
        return array_values(array_filter(
            $semanticResult->operations,
            static fn (AdobeProductExportSemanticOperation $operation): bool => $operation->operation === $operationType,
        ));
    }

    /**
     * @param  array<string, mixed>  $mappedValues
     * @return array<string, mixed>
     */
    private function compileMappedCustomAttributes(array $mappedValues): array
    {
        $customAttributes = [];

        foreach ($mappedValues as $bindingId => $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $externalFieldKey = $entry['external_field_key'] ?? null;
            $externalValue = $entry['external_value'] ?? null;

            if (! is_string($externalFieldKey) || $externalFieldKey === '') {
                if ($externalValue !== null && $externalValue !== '') {
                    throw AdobeProductCommandCompilationException::unresolvedMappingBinding((string) $bindingId);
                }

                continue;
            }

            if (AdobeProductRoutingFieldPolicy::isRoutingExternalKey($externalFieldKey)) {
                throw AdobeProductCommandCompilationException::routingFieldMappingNotSupported($externalFieldKey);
            }

            if (in_array($externalFieldKey, self::CONNECTOR_OWNED_EXTERNAL_KEYS, true)) {
                continue;
            }

            if (AdobeProductProviderManagedAttributes::isProviderManaged($externalFieldKey)) {
                continue;
            }

            if ($externalValue === null || $externalValue === '') {
                continue;
            }

            $customAttributes[$externalFieldKey] = $externalValue;
        }

        ksort($customAttributes);

        return $customAttributes;
    }

    /**
     * @param  array<string, mixed>  $context
     *
     * @throws AdobeProductCommandCompilationException
     */
    private function requireString(array $context, string $field): string
    {
        $value = $context[$field] ?? null;

        if (! is_string($value) || $value === '') {
            if (is_int($value) || is_float($value)) {
                return (string) $value;
            }

            throw AdobeProductCommandCompilationException::missingField($field);
        }

        return $value;
    }

    /**
     * @param  array<string, mixed>  $context
     *
     * @throws AdobeProductCommandCompilationException
     */
    private function requireInt(array $context, string $field, string $errorField): int
    {
        $value = $context[$field] ?? null;

        if (! is_int($value)) {
            if (is_string($value) && ctype_digit($value)) {
                return (int) $value;
            }

            throw AdobeProductCommandCompilationException::missingField($errorField);
        }

        return $value;
    }

    /**
     * Unit tests compile without a database; when export_write_status is absent we probe products only if the table exists.
     * The production export path always supplies export_write_status from the semantic planner.
     *
     * @param  array<string, mixed>  $parentContext
     */
    private function resolveParentWriteStatus(array $parentContext, int $productId): bool
    {
        if (array_key_exists('export_write_status', $parentContext)) {
            return (bool) $parentContext['export_write_status'];
        }

        if (! Schema::hasTable('products')) {
            return true;
        }

        $product = Product::withoutWorkspaceScope()
            ->with('dataSource')
            ->find($productId);

        if ($product === null) {
            return true;
        }

        return $this->fieldOwnershipResolver->platformWrites($product, 'status');
    }
}
