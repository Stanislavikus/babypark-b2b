<?php

namespace App\Support\Connectors\AdobePaaS\Command;

use App\Models\Product;
use App\Services\Connectors\ProductExportFieldOwnershipResolver;
use App\Support\Connectors\AdobePaaS\AdobeProductProviderManagedAttributes;
use App\Support\Connectors\AdobePaaS\AdobeProductRoutingFieldPolicy;
use App\Support\Connectors\AdobePaaS\Semantic\AdobeProductExportSemanticOperation;
use App\Support\Connectors\AdobePaaS\Semantic\AdobeProductExportSemanticResult;
use Illuminate\Support\Facades\Schema;

final class AdobeProductDesiredStateCompiler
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
        private readonly ProductExportFieldOwnershipResolver $fieldOwnershipResolver = new ProductExportFieldOwnershipResolver,
    ) {}

    /**
     * @throws AdobeProductCommandCompilationException
     */
    public function compileFromSemanticResult(
        AdobeProductExportSemanticResult $semanticResult,
    ): AdobeProductDesiredState {
        if ($semanticResult->hasBlockingFindings()) {
            throw AdobeProductCommandCompilationException::blockingSemanticFindings();
        }

        $operation = $this->extractSimpleProductOperation($semanticResult);

        return $this->compileFromOperation($operation);
    }

    /**
     * @throws AdobeProductCommandCompilationException
     */
    public function compileSimpleChildFromSemanticResult(
        AdobeProductExportSemanticResult $semanticResult,
        string $variantId,
    ): AdobeProductDesiredState {
        if ($semanticResult->hasBlockingFindings()) {
            throw AdobeProductCommandCompilationException::blockingSemanticFindings();
        }

        $operation = $this->extractSimpleChildOperation($semanticResult, $variantId);

        return $this->compileFromSimpleChildOperation($operation);
    }

    /**
     * @throws AdobeProductCommandCompilationException
     */
    private function compileFromOperation(
        AdobeProductExportSemanticOperation $operation,
    ): AdobeProductDesiredState {
        if ($operation->operation !== 'simple_product') {
            throw AdobeProductCommandCompilationException::unsupportedOperation($operation->operation);
        }

        $context = $operation->context;

        $variantId = $context['variant_id'] ?? null;
        $sku = $context['sku'] ?? null;
        $name = $context['name'] ?? null;
        $attributeSetId = $context['attribute_set_id'] ?? null;
        $status = $context['status'] ?? null;
        $visibilityNumeric = $context['visibility_numeric'] ?? null;
        $resolvedPrice = $context['resolved_price'] ?? null;

        if ((! is_string($variantId) && ! is_int($variantId)) || (string) $variantId === '') {
            throw AdobeProductCommandCompilationException::missingField('variant_id');
        }

        $variantId = (string) $variantId;

        if (! is_string($sku) || $sku === '') {
            throw AdobeProductCommandCompilationException::missingField('sku');
        }

        if (! is_string($name) || $name === '') {
            throw AdobeProductCommandCompilationException::missingField('name');
        }

        if (! is_int($attributeSetId)) {
            throw AdobeProductCommandCompilationException::missingField('attribute_set_id');
        }

        [$writeStatus, $status] = $this->resolveStatusForContext($context, $status);

        if (! is_int($visibilityNumeric)) {
            throw AdobeProductCommandCompilationException::missingField('visibility_numeric');
        }

        if (! is_array($resolvedPrice)) {
            throw AdobeProductCommandCompilationException::missingField('resolved_price');
        }

        $effectiveNetPrice = $resolvedPrice['effective_net_price'] ?? null;
        $currency = $resolvedPrice['currency'] ?? null;

        if (! is_numeric($effectiveNetPrice)) {
            throw AdobeProductCommandCompilationException::invalidResolvedPrice('effective_net_price');
        }

        if (! is_string($currency) || $currency === '') {
            throw AdobeProductCommandCompilationException::invalidResolvedPrice('currency');
        }

        [$customAttributes, $clearedCustomAttributeKeys, $customAttributeClearIntents] = $this->compileCustomAttributeIntent($context);
        $forceCreateDisabledStatus = (bool) ($context['export_force_magento_create_disabled_status'] ?? false);

        return new AdobeProductDesiredState(
            productVariantId: $variantId,
            sku: $sku,
            name: $name,
            attributeSetId: $attributeSetId,
            typeId: 'simple',
            status: $status,
            visibility: $visibilityNumeric,
            price: (float) $effectiveNetPrice,
            priceCurrency: $currency,
            weight: $this->resolveShippingWeightFromContext($context),
            customAttributes: $customAttributes,
            clearedCustomAttributeKeys: $clearedCustomAttributeKeys,
            customAttributeClearIntents: $customAttributeClearIntents,
            writeStatus: $writeStatus,
            forceMagentoCreateDisabledStatus: $forceCreateDisabledStatus,
        );
    }

    /**
     * @throws AdobeProductCommandCompilationException
     */
    private function compileFromSimpleChildOperation(
        AdobeProductExportSemanticOperation $operation,
    ): AdobeProductDesiredState {
        if ($operation->operation !== 'simple_child') {
            throw AdobeProductCommandCompilationException::unsupportedOperation($operation->operation);
        }

        $context = $operation->context;

        $variantId = $context['variant_id'] ?? null;
        $sku = $context['sku'] ?? null;
        $name = $context['name'] ?? null;
        $attributeSetId = $context['attribute_set_id'] ?? null;
        $status = $context['status'] ?? null;
        $visibilityNumeric = $context['visibility_numeric'] ?? null;
        $resolvedPrice = $context['resolved_price'] ?? null;

        if ((! is_string($variantId) && ! is_int($variantId)) || (string) $variantId === '') {
            throw AdobeProductCommandCompilationException::missingField('variant_id');
        }

        $variantId = (string) $variantId;

        if (! is_string($sku) || $sku === '') {
            throw AdobeProductCommandCompilationException::missingField('sku');
        }

        if (! is_string($name) || $name === '') {
            throw AdobeProductCommandCompilationException::missingField('name');
        }

        if (! is_int($attributeSetId)) {
            throw AdobeProductCommandCompilationException::missingField('attribute_set_id');
        }

        [$writeStatus, $status] = $this->resolveStatusForContext($context, $status);

        if (! is_int($visibilityNumeric)) {
            throw AdobeProductCommandCompilationException::missingField('visibility_numeric');
        }

        if (! is_array($resolvedPrice)) {
            throw AdobeProductCommandCompilationException::missingField('resolved_price');
        }

        $effectiveNetPrice = $resolvedPrice['effective_net_price'] ?? null;
        $currency = $resolvedPrice['currency'] ?? null;

        if (! is_numeric($effectiveNetPrice)) {
            throw AdobeProductCommandCompilationException::invalidResolvedPrice('effective_net_price');
        }

        if (! is_string($currency) || $currency === '') {
            throw AdobeProductCommandCompilationException::invalidResolvedPrice('currency');
        }

        [$customAttributes, $clearedCustomAttributeKeys, $customAttributeClearIntents] = $this->compileCustomAttributeIntent($context);
        $customAttributes = $this->mergeResolvedConfigurableValues(
            $customAttributes,
            $context['resolved_configurable_values'] ?? [],
        );
        $clearedCustomAttributeKeys = array_values(array_diff(
            $clearedCustomAttributeKeys,
            array_keys($customAttributes),
        ));
        sort($clearedCustomAttributeKeys);
        $forceCreateDisabledStatus = (bool) ($context['export_force_magento_create_disabled_status'] ?? false);

        return new AdobeProductDesiredState(
            productVariantId: $variantId,
            sku: $sku,
            name: $name,
            attributeSetId: $attributeSetId,
            typeId: 'simple',
            status: $status,
            visibility: $visibilityNumeric,
            price: (float) $effectiveNetPrice,
            priceCurrency: $currency,
            weight: $this->resolveShippingWeightFromContext($context),
            customAttributes: $customAttributes,
            clearedCustomAttributeKeys: $clearedCustomAttributeKeys,
            customAttributeClearIntents: $customAttributeClearIntents,
            writeStatus: $writeStatus,
            forceMagentoCreateDisabledStatus: $forceCreateDisabledStatus,
        );
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array{0: bool, 1: int}
     *
     * @throws AdobeProductCommandCompilationException
     */
    private function resolveStatusForContext(array $context, mixed $statusFromContext): array
    {
        $writeStatus = $this->resolveWriteStatusForContext($context);

        if ($writeStatus) {
            if (! is_int($statusFromContext)) {
                throw AdobeProductCommandCompilationException::missingField('status');
            }

            return [$writeStatus, $statusFromContext];
        }

        return [$writeStatus, self::MAGENTO_CREATE_DISABLED_STATUS];
    }

    /**
     * Unit tests compile without a database; when export_write_status is absent we probe products only if the table exists.
     * The production export path always supplies export_write_status from the semantic planner.
     *
     * @param  array<string, mixed>  $context
     */
    private function resolveWriteStatusForContext(array $context): bool
    {
        if (array_key_exists('export_write_status', $context)) {
            return (bool) $context['export_write_status'];
        }

        $productId = $context['product_id'] ?? null;

        if ((! is_string($productId) && ! is_int($productId)) || (string) $productId === '') {
            return true;
        }

        if (! Schema::hasTable('products')) {
            return true;
        }

        $product = Product::withoutWorkspaceScope()
            ->with('dataSource')
            ->find((string) $productId);

        if ($product === null) {
            return true;
        }

        return $this->fieldOwnershipResolver->platformWrites($product, 'status');
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function resolveShippingWeightFromContext(array $context): ?float
    {
        $resolvedShippingWeight = $context['resolved_shipping_weight'] ?? null;

        if (! is_numeric($resolvedShippingWeight)) {
            return null;
        }

        $weight = (float) $resolvedShippingWeight;

        return $weight > 0 ? $weight : null;
    }

    /**
     * @param  array<string, mixed>  $customAttributes
     * @param  list<array<string, mixed>>  $resolvedConfigurableValues
     * @return array<string, mixed>
     *
     * @throws AdobeProductCommandCompilationException
     */
    private function mergeResolvedConfigurableValues(array $customAttributes, array $resolvedConfigurableValues): array
    {
        foreach ($resolvedConfigurableValues as $resolvedValue) {
            if (! is_array($resolvedValue)) {
                continue;
            }

            $externalFieldKey = $resolvedValue['external_field_key'] ?? null;
            $valueIndex = $resolvedValue['value_index'] ?? null;

            if (! is_string($externalFieldKey) || $externalFieldKey === '') {
                continue;
            }

            if ($valueIndex === null || $valueIndex === '') {
                throw AdobeProductCommandCompilationException::missingField('value_index');
            }

            $normalizedValueIndex = AdobeConfigurableValueIndexNormalizer::normalize($valueIndex);

            if ($normalizedValueIndex === null) {
                throw AdobeProductCommandCompilationException::missingField('value_index');
            }

            $customAttributes[$externalFieldKey] = $normalizedValueIndex;
        }

        ksort($customAttributes);

        return $customAttributes;
    }

    /**
     * @throws AdobeProductCommandCompilationException
     */
    private function extractSimpleProductOperation(AdobeProductExportSemanticResult $semanticResult): AdobeProductExportSemanticOperation
    {
        $simpleOperations = array_values(array_filter(
            $semanticResult->operations,
            static fn (AdobeProductExportSemanticOperation $operation): bool => $operation->operation === 'simple_product',
        ));

        if ($simpleOperations === []) {
            throw AdobeProductCommandCompilationException::missingSimpleProductOperation();
        }

        if (count($simpleOperations) !== 1) {
            throw AdobeProductCommandCompilationException::multipleSimpleProductOperations();
        }

        return $simpleOperations[0];
    }

    /**
     * @throws AdobeProductCommandCompilationException
     */
    private function extractSimpleChildOperation(
        AdobeProductExportSemanticResult $semanticResult,
        string $variantId,
    ): AdobeProductExportSemanticOperation {
        $childOperations = array_values(array_filter(
            $semanticResult->operations,
            static fn (AdobeProductExportSemanticOperation $operation): bool => $operation->operation === 'simple_child',
        ));

        foreach ($childOperations as $operation) {
            if ((string) ($operation->context['variant_id'] ?? '') === $variantId) {
                return $operation;
            }
        }

        throw AdobeProductCommandCompilationException::missingField('simple_child');
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array{0: array<string, mixed>, 1: list<string>, 2: list<AdobeProductCustomAttributeClearIntent>}
     */
    private function compileCustomAttributeIntent(array $context): array
    {
        $customAttributes = [];
        $clearedCustomAttributeKeys = [];
        $customAttributeClearIntents = [];

        foreach (['mapped_product_values', 'mapped_variant_values'] as $mappedKey) {
            $mappedValues = $context[$mappedKey] ?? [];

            if (! is_array($mappedValues)) {
                continue;
            }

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
                    // Empty here means "not known", so the value of the store stays. It is erased only on an explicit order.
                    if (($entry['clear_external_value'] ?? false) !== true) {
                        continue;
                    }

                    unset($customAttributes[$externalFieldKey]);
                    $clearedCustomAttributeKeys[$externalFieldKey] = true;
                    $customAttributeClearIntents[$externalFieldKey] = new AdobeProductCustomAttributeClearIntent(
                        attributeCode: $externalFieldKey,
                        frontendInput: is_string($entry['external_frontend_input'] ?? null)
                            ? $entry['external_frontend_input']
                            : null,
                        scope: is_string($entry['external_scope'] ?? null)
                            ? $entry['external_scope']
                            : null,
                        isRequired: is_bool($entry['external_is_required'] ?? null)
                            ? $entry['external_is_required']
                            : null,
                    );

                    continue;
                }

                $customAttributes[$externalFieldKey] = $externalValue;
                unset($clearedCustomAttributeKeys[$externalFieldKey], $customAttributeClearIntents[$externalFieldKey]);
            }
        }

        ksort($customAttributes);
        $clearedKeys = array_keys($clearedCustomAttributeKeys);
        sort($clearedKeys);

        $clearIntents = array_values($customAttributeClearIntents);

        return [$customAttributes, $clearedKeys, $clearIntents];
    }
}
