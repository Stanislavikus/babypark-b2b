<?php

namespace Tests\Unit\Connectors\AdobePaaS;

use App\Enums\AttributeDataType;
use App\Enums\DataSourceType;
use App\Enums\FieldObjectType;
use App\Services\Pricing\Resolution\PriceResolutionStatus;
use App\Services\Pricing\ResolvedPrice;
use App\Support\Connectors\AdobePaaS\AdobeAttributeMetadata;
use App\Support\Connectors\AdobePaaS\AdobeProductExportExecutionMetadata;
use App\Support\Connectors\AdobePaaS\AdobeStoreCommerceConfig;
use App\Support\Connectors\AdobePaaS\Command\AdobeProductCommandRequestFactory;
use App\Support\Connectors\AdobePaaS\Command\AdobeProductDesiredStateCompiler;
use App\Support\Connectors\AdobePaaS\Semantic\AdobeProductExportSemanticPlanner;
use App\Support\Connectors\AdobePaaS\Semantic\AdobeProductExportSemanticResult;
use App\Support\Sync\Preview\MappedFieldValue;
use App\Support\Sync\Preview\ProductExecutionAggregate;
use App\Support\Sync\Preview\ProductExecutionImageInput;
use App\Support\Sync\Preview\ProductExecutionImageStructuralState;
use App\Support\Sync\Preview\ProductVariantExecutionSlice;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class AdobeProductExportSemanticPlannerTest extends TestCase
{
    private AdobeProductExportSemanticPlanner $planner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->planner = new AdobeProductExportSemanticPlanner;
    }

    #[Test]
    public function standalone_simple_product_produces_simple_product_operation(): void
    {
        $aggregate = $this->simpleAggregate();
        $snapshot = $this->snapshotWithCoreMappings();

        $result = $this->planner->evaluate($aggregate, $snapshot, $this->metadataFixture());

        $this->assertFalse($result->hasBlockingFindings());
        $this->assertCount(1, $result->operations);
        $this->assertSame('simple_product', $result->operations[0]->operation);
        $this->assertSame('catalog_search', $result->operations[0]->context['visibility']);
        $this->assertSame(4, $result->operations[0]->context['visibility_numeric']);
        $this->assertSame(1, $result->operations[0]->context['status']);
        $this->assertNotNull($result->operations[0]->context['resolved_price']);
        $this->assertSame(100.0, $result->operations[0]->context['resolved_price']['effective_net_price']);
    }

    #[Test]
    public function shipping_weight_is_attached_when_store_unit_matches_platform_kg(): void
    {
        $aggregate = $this->simpleAggregateWithWeights(grossWeightKg: 2.5, netWeightKg: 1.0);
        $snapshot = $this->snapshotWithCoreMappings();
        $store = new AdobeStoreCommerceConfig('UAH', 'kgs');

        $result = $this->planner->evaluate($aggregate, $snapshot, $this->metadataFixture(), $store);

        $this->assertFalse($result->hasBlockingFindings());
        $this->assertSame(2.5, $result->operations[0]->context['resolved_shipping_weight']);
    }

    #[Test]
    public function adobe_weight_unit_mismatch_blocks_when_product_has_shipping_weight(): void
    {
        $aggregate = $this->simpleAggregateWithWeights(grossWeightKg: 2.5);
        $snapshot = $this->snapshotWithCoreMappings();
        $store = new AdobeStoreCommerceConfig('UAH', 'lbs');

        $result = $this->planner->evaluate($aggregate, $snapshot, $this->metadataFixture(), $store);

        $this->assertTrue($result->hasBlockingFindings());
        $this->assertTrue($result->hasFindingCode('adobe_weight_unit_mismatch'));
    }

    #[Test]
    public function a_number_goes_out_in_the_unit_of_the_channel_and_never_in_another_measure(): void
    {
        $send = function (string $value, ?array $conversion): AdobeProductExportSemanticResult {
            $aggregate = $this->simpleAggregate();
            $aggregate = new ProductExecutionAggregate(
                productId: $aggregate->productId,
                productValues: [...$aggregate->productValues, 'binding-height' => $this->mappedValue('binding-height', 'c_height', FieldObjectType::Product, AttributeDataType::Decimal, $value)],
                variants: $aggregate->variants, sellableVariantCount: 1, imageInput: $this->emptyImageInput(),
            );
            $snapshot = $this->snapshotWithCoreMappings();
            $snapshot['field_mappings'][] = ['field_binding_id' => 'binding-height', 'external_field_key' => 'height', ...($conversion === null ? [] : ['unit_conversion' => $conversion])];

            return $this->planner->evaluate($aggregate, $snapshot);
        };
        $sent = static fn (AdobeProductExportSemanticResult $result): mixed => $result->operations[0]->context['mapped_product_values']['binding-height']['external_value'];

        $this->assertSame('32.000000', $sent($send('32.000000', null)));
        $this->assertSame('320.000000', $sent($send('32.000000', ['from' => 'cm', 'to' => 'mm'])));
        $this->assertSame('5.000000', $sent($send('5000.000000', ['from' => 'g', 'to' => 'kg'])));
        $this->assertSame('', $sent($send('', ['from' => 'cm', 'to' => 'mm'])));
        $wrong = $send('32.000000', ['from' => 'cm', 'to' => 'kg']);
        $this->assertTrue($wrong->hasBlockingFindings());
        $this->assertTrue($wrong->hasFindingCode('measure_unit_mismatch'));
        $unknown = $send('32.000000', ['from' => null, 'to' => 'mm']);
        $this->assertTrue($unknown->hasBlockingFindings());
        $this->assertTrue($unknown->hasFindingCode('measure_unit_unknown'));
    }

    #[Test]
    public function the_shipping_weight_has_one_route_and_a_second_one_stops_the_product(): void
    {
        $evaluate = function (string $code, mixed $value, ?float $gross, ?float $net = null, bool $inVariant = false, bool $isRequired = false): AdobeProductExportSemanticResult {
            $aggregate = $this->simpleAggregateWithWeights($gross, $net);
            $weight = ['binding-weight' => $this->mappedValue('binding-weight', $code, FieldObjectType::Product, AttributeDataType::Decimal, $value, $isRequired)];
            $variant = $aggregate->variants[0];
            $aggregate = new ProductExecutionAggregate(
                productId: $aggregate->productId, productValues: $inVariant ? $aggregate->productValues : [...$aggregate->productValues, ...$weight],
                variants: $inVariant ? [new ProductVariantExecutionSlice(variantId: $variant->variantId, values: [...$variant->values, ...$weight], resolvedPrice: $variant->resolvedPrice, priceResolutionStatus: $variant->priceResolutionStatus)] : $aggregate->variants,
                sellableVariantCount: 1, imageInput: $this->emptyImageInput(), grossWeightKg: $gross, netWeightKg: $net,
            );
            $snapshot = $this->snapshotWithCoreMappings();
            $snapshot['field_mappings'][] = ['field_binding_id' => 'binding-weight', 'external_field_key' => 'weight'];

            return $this->planner->evaluate($aggregate, $snapshot, $this->metadataFixture());
        };

        // Another field with a value: beside the weight of the product, alone, and in a variant.
        foreach ([$evaluate('mg_weight', '1500.000000', 1.5), $evaluate('mg_weight', '1500.000000', null), $evaluate('mg_weight', '1.5', 1.5, inVariant: true), $evaluate('net_weight', '1.2', 1.5, 1.2)] as $twice) {
            $this->assertTrue($twice->hasBlockingFindings());
            $this->assertSame(['shipping_weight_mapped_twice'], array_map(static fn ($finding): string => $finding->code, $twice->findings));
        }
        // An empty field, even a required one, and the own weight of the product stop nothing and are not sent beside it.
        foreach ([$evaluate('mg_weight', null, 1.5, isRequired: true), $evaluate('gross_weight', '1.500', 1.5), $evaluate('net_weight', '1.500', null, 1.5)] as $once) {
            $this->assertFalse($once->hasBlockingFindings());
            $this->assertSame(1.5, $once->operations[0]->context['resolved_shipping_weight']);
            $this->assertNotContains('weight', array_column($once->operations[0]->context['mapped_product_values'], 'external_field_key'));
            $desired = (new AdobeProductDesiredStateCompiler)->compileFromSemanticResult($once);
            $factory = (new \ReflectionClass(AdobeProductCommandRequestFactory::class))->newInstanceWithoutConstructor();
            foreach ([false, true] as $isUpdate) {
                $product = json_decode((new \ReflectionMethod($factory, 'encodeProductEnvelope'))->invoke($factory, $desired, true, $isUpdate), true)['product'];
                $this->assertSame(1.5, $product['weight']);
                $this->assertNotContains('weight', array_column($product['custom_attributes'], 'attribute_code'));
            }
        }
        $this->assertFalse($evaluate('mg_weight', null, null)->hasBlockingFindings());
    }

    #[Test]
    public function configurable_product_produces_parent_attributes_children_and_links(): void
    {
        $aggregate = $this->configurableAggregate();
        $snapshot = $this->configurableSnapshot();
        $metadata = $this->metadataFixture();

        $result = $this->planner->evaluate($aggregate, $snapshot, $metadata);

        $this->assertFalse($result->hasBlockingFindings());
        $operationTypes = array_map(
            static fn ($operation) => $operation->operation,
            $result->operations,
        );

        $this->assertContains('configurable_parent', $operationTypes);
        $this->assertContains('configurable_attribute', $operationTypes);
        $this->assertContains('option_assignment', $operationTypes);
        $this->assertContains('simple_child', $operationTypes);
        $this->assertContains('child_link', $operationTypes);

        $child = collect($result->operations)->first(
            fn ($operation) => $operation->operation === 'simple_child',
        );
        $this->assertNotNull($child);
        $this->assertSame('not_visible', $child->context['visibility']);
        $this->assertSame(1, $child->context['visibility_numeric']);
        $this->assertNotEmpty($child->context['resolved_configurable_values']);
    }

    #[Test]
    public function missing_required_product_mapped_value_emits_blocking_finding(): void
    {
        $aggregate = $this->simpleAggregate(requiredDescriptionMissing: true);
        $snapshot = $this->snapshotWithCoreMappings(includeDescription: true);
        $metadata = $this->metadataFixture(withDescription: true);

        $result = $this->planner->evaluate($aggregate, $snapshot, $metadata);

        $this->assertTrue($result->hasBlockingFindings());
        $this->assertTrue($result->hasFindingCode('missing_mapped_product_value'));
    }

    #[Test]
    public function select_option_mapping_projects_external_value(): void
    {
        $bindingId = 'binding-backorders';
        $aggregate = new ProductExecutionAggregate(
            productId: 'product-1',
            productValues: [
                'binding-name' => $this->mappedValue('binding-name', 'name', FieldObjectType::Product, AttributeDataType::Text, 'Product'),
                'binding-status' => $this->mappedValue('binding-status', 'status', FieldObjectType::Product, AttributeDataType::Boolean, true),
            ],
            variants: [
                new ProductVariantExecutionSlice(
                    variantId: 'variant-1',
                    values: [
                        'binding-sku' => $this->mappedValue('binding-sku', 'sku', FieldObjectType::ProductVariant, AttributeDataType::Text, 'SKU-1'),
                        $bindingId => $this->mappedValue($bindingId, 'backorder_policy', FieldObjectType::ProductVariant, AttributeDataType::Select, 'deny'),
                    ],
                    resolvedPrice: $this->makeResolvedPrice(),
                    priceResolutionStatus: PriceResolutionStatus::Resolved->value,
                ),
            ],
            sellableVariantCount: 1,
            imageInput: $this->emptyImageInput(),
        );

        $snapshot = [
            'field_mappings' => [
                ['field_binding_id' => 'binding-name', 'external_field_key' => 'name'],
                ['field_binding_id' => 'binding-sku', 'external_field_key' => 'sku'],
                ['field_binding_id' => 'binding-status', 'external_field_key' => 'status'],
                [
                    'field_binding_id' => $bindingId,
                    'external_field_key' => 'backorders',
                    'option_mappings' => [
                        ['internal_option_key' => 'deny', 'external_option_value' => '0'],
                    ],
                ],
            ],
            'connector_execution_configuration' => ['attribute_set_id' => 4],
        ];

        $metadata = new AdobeProductExportExecutionMetadata(
            selectedAttributeSetId: 4,
            attributeSets: [['attribute_set_id' => 4, 'attribute_set_name' => 'Default']],
            attributes: array_merge($this->metadataFixture()->attributes, [
                'backorders' => new AdobeAttributeMetadata(
                    attributeId: 103,
                    code: 'backorders',
                    frontendInput: 'select',
                    scope: 'global',
                    options: ['0' => 'No Backorders'],
                ),
            ]),
        );

        $result = $this->planner->evaluate($aggregate, $snapshot, $metadata);

        $this->assertFalse($result->hasBlockingFindings());
        $mappedVariant = $result->operations[0]->context['mapped_variant_values'][$bindingId] ?? null;
        $this->assertNotNull($mappedVariant);
        $this->assertSame('deny', $mappedVariant['internal_value']);
        $this->assertSame('0', $mappedVariant['external_value']);
        $this->assertSame('backorders', $mappedVariant['external_field_key']);
    }

    #[Test]
    public function brand_on_a_magento_select_uses_the_option_mapped_to_the_brand_identity(): void
    {
        $result = $this->evaluateBrand('select', [['internal_option_key' => 'brand-uuid', 'external_option_value' => '994']]);

        $this->assertFalse($result->hasBlockingFindings());
        $this->assertSame('994', $result->operations[0]->context['mapped_product_values']['binding-brand']['external_value']);
    }

    #[Test]
    public function brand_without_an_option_mapping_is_reported_and_its_name_is_never_sent(): void
    {
        $result = $this->evaluateBrand('select', []);

        $this->assertTrue($result->hasFindingCode('missing_option_mapping'));
        $this->assertSame([], $result->operations);
    }

    #[Test]
    public function brand_on_a_magento_text_attribute_is_sent_as_its_name(): void
    {
        $result = $this->evaluateBrand('text', []);

        $this->assertFalse($result->hasBlockingFindings());
        $this->assertSame('Chicco', $result->operations[0]->context['mapped_product_values']['binding-brand']['external_value']);
    }

    /** @param  list<array{internal_option_key: string, external_option_value: string}>  $optionMappings */
    private function evaluateBrand(string $frontendInput, array $optionMappings): AdobeProductExportSemanticResult
    {
        $aggregate = new ProductExecutionAggregate(
            productId: 'product-1',
            productValues: [
                'binding-name' => $this->mappedValue('binding-name', 'name', FieldObjectType::Product, AttributeDataType::Text, 'Product'),
                'binding-status' => $this->mappedValue('binding-status', 'status', FieldObjectType::Product, AttributeDataType::Boolean, true),
                'binding-brand' => new MappedFieldValue(
                    fieldBindingId: 'binding-brand',
                    internalCode: 'brand',
                    objectType: FieldObjectType::Product,
                    dataType: AttributeDataType::Text,
                    isRequired: false,
                    isMultiValue: false,
                    value: 'Chicco',
                    optionKey: 'brand-uuid',
                ),
            ],
            variants: [
                new ProductVariantExecutionSlice(
                    variantId: 'variant-1',
                    values: [
                        'binding-sku' => $this->mappedValue('binding-sku', 'sku', FieldObjectType::ProductVariant, AttributeDataType::Text, 'SKU-1'),
                    ],
                    resolvedPrice: $this->makeResolvedPrice(),
                    priceResolutionStatus: PriceResolutionStatus::Resolved->value,
                ),
            ],
            sellableVariantCount: 1,
            imageInput: $this->emptyImageInput(),
        );

        return $this->planner->evaluate($aggregate, [
            'field_mappings' => [
                ['field_binding_id' => 'binding-name', 'external_field_key' => 'name'],
                ['field_binding_id' => 'binding-sku', 'external_field_key' => 'sku'],
                ['field_binding_id' => 'binding-status', 'external_field_key' => 'status'],
                [
                    'field_binding_id' => 'binding-brand',
                    'external_field_key' => 'manufacturer',
                    'option_mappings' => $optionMappings,
                ],
            ],
            'connector_execution_configuration' => ['attribute_set_id' => 4],
        ], new AdobeProductExportExecutionMetadata(
            selectedAttributeSetId: 4,
            attributeSets: [['attribute_set_id' => 4, 'attribute_set_name' => 'Default']],
            attributes: array_merge($this->metadataFixture()->attributes, [
                'manufacturer' => new AdobeAttributeMetadata(
                    attributeId: 83,
                    code: 'manufacturer',
                    frontendInput: $frontendInput,
                    scope: 'global',
                    options: $frontendInput === 'select' ? ['994' => 'Chicco'] : [],
                ),
            ]),
        ));
    }

    #[Test]
    public function projected_mapped_values_retain_external_field_key_from_semantic_evaluation(): void
    {
        $aggregate = new ProductExecutionAggregate(
            productId: 'product-1',
            productValues: [
                'binding-name' => $this->mappedValue('binding-name', 'name', FieldObjectType::Product, AttributeDataType::Text, 'Simple Product'),
                'binding-status' => $this->mappedValue('binding-status', 'status', FieldObjectType::Product, AttributeDataType::Boolean, true),
                'binding-description' => $this->mappedValue('binding-description', 'description', FieldObjectType::Product, AttributeDataType::Text, 'Desc'),
            ],
            variants: [
                new ProductVariantExecutionSlice(
                    variantId: 'variant-1',
                    values: [
                        'binding-sku' => $this->mappedValue('binding-sku', 'sku', FieldObjectType::ProductVariant, AttributeDataType::Text, 'SKU-1'),
                    ],
                    resolvedPrice: $this->makeResolvedPrice(),
                    priceResolutionStatus: PriceResolutionStatus::Resolved->value,
                ),
            ],
            sellableVariantCount: 1,
            imageInput: $this->emptyImageInput(),
        );
        $snapshot = $this->snapshotWithCoreMappings(includeDescription: true);

        $result = $this->planner->evaluate($aggregate, $snapshot, $this->metadataFixture(withDescription: true));

        $mappedProduct = $result->operations[0]->context['mapped_product_values']['binding-description'] ?? null;

        $this->assertNotNull($mappedProduct);
        $this->assertSame('description', $mappedProduct['external_field_key']);
    }

    #[Test]
    public function projected_clear_value_carries_provider_behavior_metadata(): void
    {
        $aggregate = new ProductExecutionAggregate(
            productId: 'product-1',
            productValues: [
                'binding-name' => $this->mappedValue('binding-name', 'name', FieldObjectType::Product, AttributeDataType::Text, 'Simple Product'),
                'binding-status' => $this->mappedValue('binding-status', 'status', FieldObjectType::Product, AttributeDataType::Boolean, true),
                'binding-meta-title' => $this->mappedValue('binding-meta-title', 'meta_title', FieldObjectType::Product, AttributeDataType::Text, ''),
            ],
            variants: [
                new ProductVariantExecutionSlice(
                    variantId: 'variant-1',
                    values: [
                        'binding-sku' => $this->mappedValue('binding-sku', 'sku', FieldObjectType::ProductVariant, AttributeDataType::Text, 'SKU-1'),
                    ],
                    resolvedPrice: $this->makeResolvedPrice(),
                    priceResolutionStatus: PriceResolutionStatus::Resolved->value,
                ),
            ],
            sellableVariantCount: 1,
            imageInput: $this->emptyImageInput(),
        );
        $snapshot = $this->snapshotWithCoreMappings();
        $snapshot['field_mappings'][] = [
            'field_binding_id' => 'binding-meta-title',
            'external_field_key' => 'meta_title',
        ];
        $metadata = $this->metadataFixture();
        $metadata = new AdobeProductExportExecutionMetadata(
            selectedAttributeSetId: $metadata->selectedAttributeSetId,
            attributeSets: $metadata->attributeSets,
            attributes: array_merge($metadata->attributes, [
                'meta_title' => new AdobeAttributeMetadata(
                    attributeId: 84,
                    code: 'meta_title',
                    frontendInput: 'text',
                    scope: 'store',
                    options: [],
                    isRequired: false,
                ),
            ]),
        );

        $result = $this->planner->evaluate($aggregate, $snapshot, $metadata);
        $mapped = $result->operations[0]->context['mapped_product_values']['binding-meta-title'] ?? null;

        $this->assertNotNull($mapped);
        $this->assertSame('', $mapped['external_value']);
        $this->assertSame('text', $mapped['external_frontend_input']);
        $this->assertSame('store', $mapped['external_scope']);
        $this->assertFalse($mapped['external_is_required']);
    }

    #[Test]
    public function routing_fields_emit_blocking_mapping_findings(): void
    {
        foreach (['url_key', 'url_path'] as $externalFieldKey) {
            $aggregate = new ProductExecutionAggregate(
                productId: 'product-1',
                productValues: [
                    'binding-name' => $this->mappedValue('binding-name', 'name', FieldObjectType::Product, AttributeDataType::Text, 'Simple Product'),
                    'binding-status' => $this->mappedValue('binding-status', 'status', FieldObjectType::Product, AttributeDataType::Boolean, true),
                    'binding-route' => $this->mappedValue('binding-route', 'merchant_route_key', FieldObjectType::Product, AttributeDataType::Text, 'temporary-route'),
                ],
                variants: [
                    new ProductVariantExecutionSlice(
                        variantId: 'variant-1',
                        values: [
                            'binding-sku' => $this->mappedValue('binding-sku', 'sku', FieldObjectType::ProductVariant, AttributeDataType::Text, 'SKU-1'),
                        ],
                        resolvedPrice: $this->makeResolvedPrice(),
                        priceResolutionStatus: PriceResolutionStatus::Resolved->value,
                    ),
                ],
                sellableVariantCount: 1,
                imageInput: $this->emptyImageInput(),
            );

            $snapshot = $this->snapshotWithCoreMappings();
            $snapshot['field_mappings'][] = [
                'field_binding_id' => 'binding-route',
                'external_field_key' => $externalFieldKey,
            ];
            $baseMetadata = $this->metadataFixture();
            $metadata = new AdobeProductExportExecutionMetadata(
                selectedAttributeSetId: $baseMetadata->selectedAttributeSetId,
                attributeSets: $baseMetadata->attributeSets,
                attributes: array_merge($baseMetadata->attributes, [
                    $externalFieldKey => new AdobeAttributeMetadata(
                        attributeId: 98,
                        code: $externalFieldKey,
                        frontendInput: 'text',
                        scope: 'store',
                        options: [],
                        isRequired: false,
                    ),
                ]),
            );

            $result = $this->planner->evaluate($aggregate, $snapshot, $metadata);

            $this->assertTrue($result->hasBlockingFindings(), $externalFieldKey);
            $this->assertTrue($result->hasFindingCode('routing_field_mapping_not_supported'), $externalFieldKey);
            $finding = collect($result->findings)
                ->first(fn ($finding) => $finding->code === 'routing_field_mapping_not_supported');
            $this->assertSame($externalFieldKey, $finding?->subject);
            $this->assertSame('binding-route', $finding?->context['field_binding_id'] ?? null);
        }
    }

    #[Test]
    public function configurable_child_never_inherits_product_level_routing_values(): void
    {
        $base = $this->configurableAggregate();
        $aggregate = new ProductExecutionAggregate(
            productId: $base->productId,
            productValues: array_merge($base->productValues, [
                'binding-route' => $this->mappedValue(
                    'binding-route',
                    'merchant_route_key',
                    FieldObjectType::Product,
                    AttributeDataType::Text,
                    'temporary-route',
                ),
            ]),
            variants: $base->variants,
            sellableVariantCount: $base->sellableVariantCount,
            imageInput: $base->imageInput,
        );
        $snapshot = $this->configurableSnapshot();
        $snapshot['field_mappings'][] = [
            'field_binding_id' => 'binding-route',
            'external_field_key' => 'url_key',
        ];
        $baseMetadata = $this->metadataFixture();
        $metadata = new AdobeProductExportExecutionMetadata(
            selectedAttributeSetId: $baseMetadata->selectedAttributeSetId,
            attributeSets: $baseMetadata->attributeSets,
            attributes: array_merge($baseMetadata->attributes, [
                'url_key' => new AdobeAttributeMetadata(
                    attributeId: 98,
                    code: 'url_key',
                    frontendInput: 'text',
                    scope: 'store',
                    options: [],
                    isRequired: false,
                ),
            ]),
        );

        $result = $this->planner->evaluate($aggregate, $snapshot, $metadata);

        $this->assertTrue($result->hasFindingCode('routing_field_mapping_not_supported'));
        $children = collect($result->operations)
            ->filter(fn ($operation) => $operation->operation === 'simple_child');

        $this->assertCount(2, $children);
        foreach ($children as $child) {
            $this->assertArrayNotHasKey('binding-route', $child->context['mapped_product_values']);
        }
    }

    #[Test]
    public function inactive_product_maps_to_adobe_disabled_status(): void
    {
        $aggregate = $this->simpleAggregate(active: false);
        $snapshot = $this->snapshotWithCoreMappings();

        $result = $this->planner->evaluate($aggregate, $snapshot, $this->metadataFixture());

        $this->assertSame(2, $result->operations[0]->context['status']);
    }

    #[Test]
    public function no_configurable_dimension_emits_blocking_finding_for_multi_variant_constant_select(): void
    {
        $aggregate = $this->configurableAggregate(constantColor: true);
        $snapshot = $this->configurableSnapshot();

        $result = $this->planner->evaluate($aggregate, $snapshot, $this->metadataFixture());

        $this->assertTrue($result->hasBlockingFindings());
        $this->assertTrue($result->hasFindingCode('no_configurable_dimension'));
    }

    #[Test]
    public function set_only_mapping_for_other_attribute_set_does_not_project_or_block(): void
    {
        $aggregate = $this->simpleAggregateWithOptionalColor();
        $snapshot = $this->snapshotWithCoreMappings();
        $snapshot['adobe_product_classifications'] = [$this->classificationRow('product-1', 4)];
        $snapshot['field_mappings'][] = [
            'field_binding_id' => 'binding-color',
            'external_field_key' => 'c_strollers_color',
            'attribute_set_scope' => 10,
        ];
        $metadata = $this->metadataForSets([4, 10], [
            'c_strollers_color' => new AdobeAttributeMetadata(201, 'c_strollers_color', 'select', 'global', ['1' => 'Pink']),
        ]);

        $result = $this->planner->evaluate($aggregate, $snapshot, $metadata);

        $this->assertFalse($result->hasBlockingFindings());
        $mappedVariant = $result->operations[0]->context['mapped_variant_values'] ?? [];
        $this->assertArrayNotHasKey('binding-color', $mappedVariant);
        foreach ($mappedVariant as $mapped) {
            $this->assertNotNull($mapped['external_field_key'] ?? null);
        }
    }

    public function set_scoped_mapping_overrides_global_for_same_binding(): void
    {
        $setXAggregate = $this->simpleAggregateWithOptionalColor(color: 'blue');
        $setYAggregate = $this->simpleAggregateWithOptionalColor(color: 'red');
        $snapshot = $this->snapshotWithCoreMappings();
        $snapshot['adobe_product_classifications'] = [
            $this->classificationRow('product-1', 9),
        ];
        $snapshot['field_mappings'][] = [
            'field_binding_id' => 'binding-color',
            'external_field_key' => 'c_color',
            'attribute_set_scope' => null,
        ];
        $snapshot['field_mappings'][] = [
            'field_binding_id' => 'binding-color',
            'external_field_key' => 'c_strollers_color',
            'attribute_set_scope' => 9,
            'option_mappings' => [
                ['internal_option_key' => 'blue', 'external_option_value' => '5491'],
                ['internal_option_key' => 'red', 'external_option_value' => '5492'],
            ],
        ];
        $metadata = $this->metadataForSets([4, 9], [
            'c_color' => new AdobeAttributeMetadata(200, 'c_color', 'select', 'global', ['1' => 'Generic']),
            'c_strollers_color' => new AdobeAttributeMetadata(201, 'c_strollers_color', 'select', 'global', [
                '5491' => 'Blue',
                '5492' => 'Red',
            ]),
        ]);

        $setXResult = $this->planner->evaluate($setXAggregate, $snapshot, $metadata);
        $setYSnapshot = $snapshot;
        $setYSnapshot['adobe_product_classifications'] = [$this->classificationRow('product-1', 4)];
        $setYResult = $this->planner->evaluate($setYAggregate, $setYSnapshot, $metadata);

        $setXMapped = $setXResult->operations[0]->context['mapped_variant_values']['binding-color'];
        $setYMapped = $setYResult->operations[0]->context['mapped_variant_values']['binding-color'];

        $this->assertSame('c_strollers_color', $setXMapped['external_field_key']);
        $this->assertSame('5491', $setXMapped['external_value']);
        $this->assertSame('c_color', $setYMapped['external_field_key']);
    }

    public function unconfigured_product_attribute_set_keeps_global_mappings_and_emits_finding(): void
    {
        $aggregate = $this->simpleAggregate();
        $snapshot = $this->snapshotWithCoreMappings();
        $snapshot['adobe_product_classifications'] = [[
            'product_id' => 'product-1',
            'category_source' => 'unconfigured',
            'external_category_ids' => [],
            'attribute_set_source' => 'unconfigured',
            'provider_attribute_set_id' => null,
            'has_trusted_remote_subject' => false,
            'blockers' => [],
            'advisories' => [],
        ]];
        $snapshot['field_mappings'][] = [
            'field_binding_id' => 'binding-color',
            'external_field_key' => 'c_strollers_color',
            'attribute_set_scope' => 10,
        ];
        $baseline = $this->planner->evaluate($aggregate, $this->snapshotWithCoreMappings(), $this->metadataFixture());

        $result = $this->planner->evaluate($aggregate, $snapshot, $this->metadataFixture());

        $this->assertTrue($result->hasFindingCode('attribute_set_unconfigured'));
        $this->assertSame($baseline->operations[0]->context['mapped_variant_values'], $result->operations[0]->context['mapped_variant_values']);
    }

    public function legacy_snapshot_without_attribute_set_scope_key_matches_global_semantics(): void
    {
        $aggregate = $this->simpleAggregate();
        $explicit = $this->snapshotWithCoreMappings();
        foreach ($explicit['field_mappings'] as $index => $mapping) {
            $explicit['field_mappings'][$index]['attribute_set_scope'] = null;
        }
        $legacy = $this->snapshotWithCoreMappings();

        $explicitResult = $this->planner->evaluate($aggregate, $explicit, $this->metadataFixture());
        $legacyResult = $this->planner->evaluate($aggregate, $legacy, $this->metadataFixture());

        $this->assertSame($explicitResult->hasBlockingFindings(), $legacyResult->hasBlockingFindings());
        $this->assertSame(
            $explicitResult->operations[0]->context['mapped_variant_values'],
            $legacyResult->operations[0]->context['mapped_variant_values'],
        );
    }

    public function duplicate_external_key_in_effective_list_emits_conflict_finding(): void
    {
        $aggregate = $this->simpleAggregate();
        $snapshot = $this->snapshotWithCoreMappings();
        $snapshot['field_mappings'][] = [
            'field_binding_id' => 'binding-a',
            'external_field_key' => 'shared_custom',
            'attribute_set_scope' => null,
        ];
        $snapshot['field_mappings'][] = [
            'field_binding_id' => 'binding-b',
            'external_field_key' => 'shared_custom',
            'attribute_set_scope' => null,
        ];

        $result = $this->planner->evaluate($aggregate, $snapshot, $this->metadataFixture([
            'shared_custom' => new AdobeAttributeMetadata(301, 'shared_custom', 'text', 'global', []),
        ]));

        $this->assertTrue($result->hasBlockingFindings());
        $this->assertTrue($result->hasFindingCode('effective_mapping_external_key_conflict'));
    }

    public function configurable_dimension_requires_set_scoped_effective_mapping(): void
    {
        $aggregate = $this->configurableAggregate();
        $snapshot = $this->configurableSnapshot();
        $snapshot['adobe_product_classifications'] = [$this->classificationRow('product-cfg', 4)];
        foreach ($snapshot['field_mappings'] as $index => $mapping) {
            if (($mapping['external_field_key'] ?? null) === 'color') {
                $snapshot['field_mappings'][$index]['external_field_key'] = 'c_strollers_color';
                $snapshot['field_mappings'][$index]['attribute_set_scope'] = 10;
            }
        }
        $metadata = $this->metadataForSets([4, 10], [
            'c_strollers_color' => new AdobeAttributeMetadata(100, 'c_strollers_color', 'select', 'global', [
                '93' => 'Blue',
                '94' => 'Red',
            ]),
        ]);

        $result = $this->planner->evaluate($aggregate, $snapshot, $metadata);

        $this->assertTrue($result->hasBlockingFindings());
        $this->assertTrue($result->hasFindingCode('no_configurable_dimension'));
    }

    public function required_binding_mapped_only_for_other_set_does_not_emit_missing_mapped_product_value(): void
    {
        $aggregate = $this->simpleAggregate(requiredDescriptionMissing: true);
        $snapshot = $this->snapshotWithCoreMappings(includeDescription: false);
        $snapshot['adobe_product_classifications'] = [$this->classificationRow('product-1', 4)];
        $snapshot['field_mappings'][] = [
            'field_binding_id' => 'binding-description',
            'external_field_key' => 'description',
            'attribute_set_scope' => 9,
        ];
        $metadata = $this->metadataForSets([4, 9], [
            'description' => new AdobeAttributeMetadata(76, 'description', 'textarea', 'global', []),
        ]);

        $result = $this->planner->evaluate($aggregate, $snapshot, $metadata);

        $this->assertFalse($result->hasFindingCode('missing_mapped_product_value'));
    }

    #[Test]
    public function odoo_sourced_product_does_not_require_status_field_mapping(): void
    {
        $aggregate = new ProductExecutionAggregate(
            productId: 'product-odoo',
            productValues: [
                'binding-name' => $this->mappedValue('binding-name', 'name', FieldObjectType::Product, AttributeDataType::Text, 'Odoo Product'),
            ],
            variants: [
                new ProductVariantExecutionSlice(
                    variantId: 'variant-1',
                    values: [
                        'binding-sku' => $this->mappedValue('binding-sku', 'sku', FieldObjectType::ProductVariant, AttributeDataType::Text, 'SKU-ODOO'),
                    ],
                    resolvedPrice: $this->makeResolvedPrice(),
                    priceResolutionStatus: PriceResolutionStatus::Resolved->value,
                ),
            ],
            sellableVariantCount: 1,
            imageInput: $this->emptyImageInput(),
            dataSourceId: 'odoo-source-1',
            dataSourceType: DataSourceType::Odoo,
        );

        $snapshot = [
            'field_mappings' => [
                ['field_binding_id' => 'binding-name', 'external_field_key' => 'name'],
                ['field_binding_id' => 'binding-sku', 'external_field_key' => 'sku'],
            ],
            'connector_execution_configuration' => ['attribute_set_id' => 4],
        ];

        $result = $this->planner->evaluate($aggregate, $snapshot, $this->metadataFixture());

        $this->assertFalse($result->hasFindingCode('missing_required_field_mapping'));
        $this->assertFalse($result->hasBlockingFindings());
    }

    #[Test]
    public function manual_product_without_status_mapping_still_blocks(): void
    {
        $aggregate = new ProductExecutionAggregate(
            productId: 'product-manual',
            productValues: [
                'binding-name' => $this->mappedValue('binding-name', 'name', FieldObjectType::Product, AttributeDataType::Text, 'Manual Product'),
            ],
            variants: [
                new ProductVariantExecutionSlice(
                    variantId: 'variant-1',
                    values: [
                        'binding-sku' => $this->mappedValue('binding-sku', 'sku', FieldObjectType::ProductVariant, AttributeDataType::Text, 'SKU-MAN'),
                    ],
                    resolvedPrice: $this->makeResolvedPrice(),
                    priceResolutionStatus: PriceResolutionStatus::Resolved->value,
                ),
            ],
            sellableVariantCount: 1,
            imageInput: $this->emptyImageInput(),
        );

        $snapshot = [
            'field_mappings' => [
                ['field_binding_id' => 'binding-name', 'external_field_key' => 'name'],
                ['field_binding_id' => 'binding-sku', 'external_field_key' => 'sku'],
            ],
            'connector_execution_configuration' => ['attribute_set_id' => 4],
        ];

        $result = $this->planner->evaluate($aggregate, $snapshot, $this->metadataFixture());

        $this->assertTrue($result->hasFindingCode('missing_required_field_mapping'));
    }

    #[Test]
    public function odoo_source_owned_price_without_platform_price_is_ready_and_uses_technical_create_price(): void
    {
        config(['adobe.magento_create_technical_price' => 0.0]);

        $aggregate = $this->odooSimpleAggregateWithoutPlatformPrice(platformPrice: null);
        $snapshot = $this->snapshotWithCoreMappings();
        $store = new AdobeStoreCommerceConfig('UAH', 'kgs');

        $result = $this->planner->evaluate($aggregate, $snapshot, $this->metadataFixture(), $store);

        $this->assertFalse($result->hasBlockingFindings());
        $this->assertTrue($result->hasFindingCode('price_owned_by_source'));
        $this->assertSame(0.0, $result->operations[0]->context['resolved_price']['effective_net_price']);
        $this->assertSame('UAH', $result->operations[0]->context['resolved_price']['currency']);
        $this->assertTrue($result->operations[0]->context['export_force_magento_create_disabled_status']);
        $this->assertFalse($result->operations[0]->context['export_write_status']);
    }

    #[Test]
    public function odoo_source_owned_price_ignores_platform_resolved_price_for_export_payload(): void
    {
        config(['adobe.magento_create_technical_price' => 0.0]);

        $aggregate = $this->odooSimpleAggregateWithoutPlatformPrice(platformPrice: $this->makeResolvedPrice());
        $snapshot = $this->snapshotWithCoreMappings();
        $store = new AdobeStoreCommerceConfig('UAH', 'kgs');

        $result = $this->planner->evaluate($aggregate, $snapshot, $this->metadataFixture(), $store);

        $this->assertFalse($result->hasBlockingFindings());
        $this->assertSame(0.0, $result->operations[0]->context['resolved_price']['effective_net_price']);
    }

    #[Test]
    public function platform_manual_product_without_price_still_emits_price_unavailable(): void
    {
        $aggregate = new ProductExecutionAggregate(
            productId: 'product-1',
            productValues: [
                'binding-name' => $this->mappedValue('binding-name', 'name', FieldObjectType::Product, AttributeDataType::Text, 'Simple Product'),
                'binding-status' => $this->mappedValue('binding-status', 'status', FieldObjectType::Product, AttributeDataType::Boolean, true),
            ],
            variants: [
                new ProductVariantExecutionSlice(
                    variantId: 'variant-1',
                    values: [
                        'binding-sku' => $this->mappedValue('binding-sku', 'sku', FieldObjectType::ProductVariant, AttributeDataType::Text, 'SKU-1'),
                    ],
                    resolvedPrice: null,
                    priceResolutionStatus: PriceResolutionStatus::Unavailable->value,
                ),
            ],
            sellableVariantCount: 1,
            imageInput: $this->emptyImageInput(),
        );

        $result = $this->planner->evaluate($aggregate, $this->snapshotWithCoreMappings(), $this->metadataFixture());

        $this->assertTrue($result->hasBlockingFindings());
        $this->assertTrue($result->hasFindingCode('price_unavailable'));
    }

    public function frozen_product_classification_outranks_legacy_global_attribute_set(): void
    {
        $aggregate = $this->simpleAggregate();
        $snapshot = $this->snapshotWithCoreMappings();
        $snapshot['adobe_product_classifications'] = [[
            'product_id' => 'product-1',
            'category_source' => 'product_override',
            'external_category_ids' => ['7', '8'],
            'attribute_set_source' => 'product_override',
            'provider_attribute_set_id' => 9,
            'has_trusted_remote_subject' => false,
            'blockers' => [],
            'advisories' => [],
        ]];
        $base = $this->metadataFixture();
        $metadata = new AdobeProductExportExecutionMetadata(
            selectedAttributeSetId: 4,
            attributeSets: [
                ['attribute_set_id' => 4, 'attribute_set_name' => 'Legacy'],
                ['attribute_set_id' => 9, 'attribute_set_name' => 'Product-specific'],
            ],
            attributes: [],
            attributesByAttributeSetId: [9 => $base->attributes],
        );

        $result = $this->planner->evaluate($aggregate, $snapshot, $metadata);

        $this->assertFalse($result->hasBlockingFindings());
        $this->assertCount(1, $result->operations);
        $this->assertSame(9, $result->operations[0]->context['attribute_set_id']);
        $this->assertFalse($result->hasFindingCode('missing_category_mapping'));
        $this->assertFalse($result->hasFindingCode('attribute_set_unconfigured'));
    }

    private function makeResolvedPrice(): ResolvedPrice
    {
        return new ResolvedPrice(
            regularNetPrice: 100.0,
            salePrice: null,
            effectiveNetPrice: 100.0,
            vatRate: 20.0,
            grossPrice: 120.0,
            currency: 'UAH',
            source: 'default_price_list',
            sourcePriceListId: null,
            sourcePriceListItemId: null,
            regularGrossPrice: 120.0,
            isOnSale: false,
        );
    }

    private function mappedValue(
        string $fieldBindingId,
        string $internalCode,
        FieldObjectType $objectType,
        AttributeDataType $dataType,
        mixed $value,
        bool $isRequired = false,
    ): MappedFieldValue {
        return new MappedFieldValue(
            fieldBindingId: $fieldBindingId,
            internalCode: $internalCode,
            objectType: $objectType,
            dataType: $dataType,
            isRequired: $isRequired,
            isMultiValue: false,
            value: $value,
        );
    }

    private function simpleAggregateWithOptionalColor(string $color = 'blue'): ProductExecutionAggregate
    {
        return new ProductExecutionAggregate(
            productId: 'product-1',
            productValues: [
                'binding-name' => $this->mappedValue('binding-name', 'name', FieldObjectType::Product, AttributeDataType::Text, 'Simple Product'),
                'binding-status' => $this->mappedValue('binding-status', 'status', FieldObjectType::Product, AttributeDataType::Boolean, true),
            ],
            variants: [
                new ProductVariantExecutionSlice(
                    variantId: 'variant-1',
                    values: [
                        'binding-sku' => $this->mappedValue('binding-sku', 'sku', FieldObjectType::ProductVariant, AttributeDataType::Text, 'SKU-1'),
                        'binding-color' => $this->mappedValue('binding-color', 'color', FieldObjectType::ProductVariant, AttributeDataType::Select, $color),
                    ],
                    resolvedPrice: $this->makeResolvedPrice(),
                    priceResolutionStatus: PriceResolutionStatus::Resolved->value,
                ),
            ],
            sellableVariantCount: 1,
            imageInput: $this->emptyImageInput(),
        );
    }

    /**
     * @param  array<string, AdobeAttributeMetadata>  $extraAttributes
     */
    private function metadataForSets(array $setIds, array $extraAttributes = []): AdobeProductExportExecutionMetadata
    {
        $base = $this->metadataFixture();
        $attributes = array_merge($base->attributes, $extraAttributes);
        $attributeSets = array_map(
            static fn (int $id): array => ['attribute_set_id' => $id, 'attribute_set_name' => 'Set '.$id],
            $setIds,
        );
        $bySet = [];
        foreach ($setIds as $setId) {
            $bySet[$setId] = $attributes;
        }

        return new AdobeProductExportExecutionMetadata(
            selectedAttributeSetId: $setIds[0],
            attributeSets: $attributeSets,
            attributes: $attributes,
            attributesByAttributeSetId: $bySet,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function classificationRow(string $productId, int $providerAttributeSetId): array
    {
        return [
            'product_id' => $productId,
            'category_source' => 'product_override',
            'external_category_ids' => ['7'],
            'attribute_set_source' => 'product_override',
            'provider_attribute_set_id' => $providerAttributeSetId,
            'has_trusted_remote_subject' => false,
            'blockers' => [],
            'advisories' => [],
        ];
    }

    /**
     * @param  array<string, AdobeAttributeMetadata>  $extraAttributes
     */
    private function metadataFixture(array $extraAttributes = [], bool $withDescription = false): AdobeProductExportExecutionMetadata
    {
        $fixture = $this->baseMetadataFixture($withDescription);

        if ($extraAttributes === []) {
            return $fixture;
        }

        return new AdobeProductExportExecutionMetadata(
            selectedAttributeSetId: $fixture->selectedAttributeSetId,
            attributeSets: $fixture->attributeSets,
            attributes: array_merge($fixture->attributes, $extraAttributes),
            attributesByAttributeSetId: $fixture->attributesByAttributeSetId,
        );
    }

    private function simpleAggregateWithWeights(?float $grossWeightKg = null, ?float $netWeightKg = null): ProductExecutionAggregate
    {
        return new ProductExecutionAggregate(
            productId: 'product-1',
            productValues: [
                'binding-name' => $this->mappedValue('binding-name', 'name', FieldObjectType::Product, AttributeDataType::Text, 'Simple Product'),
                'binding-status' => $this->mappedValue('binding-status', 'status', FieldObjectType::Product, AttributeDataType::Boolean, true),
            ],
            variants: [
                new ProductVariantExecutionSlice(
                    variantId: 'variant-1',
                    values: [
                        'binding-sku' => $this->mappedValue('binding-sku', 'sku', FieldObjectType::ProductVariant, AttributeDataType::Text, 'SKU-1'),
                    ],
                    resolvedPrice: $this->makeResolvedPrice(),
                    priceResolutionStatus: PriceResolutionStatus::Resolved->value,
                ),
            ],
            sellableVariantCount: 1,
            imageInput: $this->emptyImageInput(),
            grossWeightKg: $grossWeightKg,
            netWeightKg: $netWeightKg,
        );
    }

    private function odooSimpleAggregateWithoutPlatformPrice(?ResolvedPrice $platformPrice): ProductExecutionAggregate
    {
        return new ProductExecutionAggregate(
            productId: 'product-odoo-1',
            productValues: [
                'binding-name' => $this->mappedValue('binding-name', 'name', FieldObjectType::Product, AttributeDataType::Text, 'Odoo Product'),
                'binding-status' => $this->mappedValue('binding-status', 'status', FieldObjectType::Product, AttributeDataType::Boolean, true),
            ],
            variants: [
                new ProductVariantExecutionSlice(
                    variantId: 'variant-1',
                    values: [
                        'binding-sku' => $this->mappedValue('binding-sku', 'sku', FieldObjectType::ProductVariant, AttributeDataType::Text, 'SKU-ODOO-1'),
                    ],
                    resolvedPrice: $platformPrice,
                    priceResolutionStatus: $platformPrice === null
                        ? PriceResolutionStatus::Unavailable->value
                        : PriceResolutionStatus::Resolved->value,
                ),
            ],
            sellableVariantCount: 1,
            imageInput: $this->emptyImageInput(),
            dataSourceId: 'ds-odoo',
            dataSourceType: DataSourceType::Odoo,
            dataSourceSettings: ['connector_account_id' => 'acc-1'],
        );
    }

    private function simpleAggregate(bool $active = true, bool $requiredDescriptionMissing = false): ProductExecutionAggregate
    {
        $productValues = [
            'binding-name' => $this->mappedValue('binding-name', 'name', FieldObjectType::Product, AttributeDataType::Text, 'Simple Product'),
            'binding-status' => $this->mappedValue('binding-status', 'status', FieldObjectType::Product, AttributeDataType::Boolean, $active),
        ];

        if ($requiredDescriptionMissing) {
            $productValues['binding-description'] = $this->mappedValue(
                'binding-description',
                'description',
                FieldObjectType::Product,
                AttributeDataType::Text,
                null,
                isRequired: true,
            );
        }

        return new ProductExecutionAggregate(
            productId: 'product-1',
            productValues: $productValues,
            variants: [
                new ProductVariantExecutionSlice(
                    variantId: 'variant-1',
                    values: [
                        'binding-sku' => $this->mappedValue('binding-sku', 'sku', FieldObjectType::ProductVariant, AttributeDataType::Text, 'SKU-1'),
                    ],
                    resolvedPrice: $this->makeResolvedPrice(),
                    priceResolutionStatus: PriceResolutionStatus::Resolved->value,
                ),
            ],
            sellableVariantCount: 1,
            imageInput: $this->emptyImageInput(),
        );
    }

    private function configurableAggregate(bool $constantColor = false): ProductExecutionAggregate
    {
        $colorValues = $constantColor
            ? ['red', 'red']
            : ['blue', 'red'];

        return new ProductExecutionAggregate(
            productId: 'product-cfg',
            productValues: [
                'binding-name' => $this->mappedValue('binding-name', 'name', FieldObjectType::Product, AttributeDataType::Text, 'Configurable Product'),
                'binding-status' => $this->mappedValue('binding-status', 'status', FieldObjectType::Product, AttributeDataType::Boolean, true),
            ],
            variants: [
                $this->variantSlice('variant-1', 'SKU-1', $colorValues[0]),
                $this->variantSlice('variant-2', 'SKU-2', $colorValues[1]),
            ],
            sellableVariantCount: 2,
            imageInput: $this->emptyImageInput(),
        );
    }

    private function emptyImageInput(): ProductExecutionImageInput
    {
        return new ProductExecutionImageInput(ProductExecutionImageStructuralState::Valid, []);
    }

    private function variantSlice(string $variantId, string $sku, string $color): ProductVariantExecutionSlice
    {
        return new ProductVariantExecutionSlice(
            variantId: $variantId,
            values: [
                'binding-sku' => $this->mappedValue('binding-sku', 'sku', FieldObjectType::ProductVariant, AttributeDataType::Text, $sku),
                'binding-color' => $this->mappedValue('binding-color', 'color', FieldObjectType::ProductVariant, AttributeDataType::Select, $color),
            ],
            resolvedPrice: $this->makeResolvedPrice(),
            priceResolutionStatus: PriceResolutionStatus::Resolved->value,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshotWithCoreMappings(bool $includeDescription = false): array
    {
        $fieldMappings = [
            ['field_binding_id' => 'binding-name', 'external_field_key' => 'name'],
            ['field_binding_id' => 'binding-sku', 'external_field_key' => 'sku'],
            ['field_binding_id' => 'binding-status', 'external_field_key' => 'status'],
        ];

        if ($includeDescription) {
            $fieldMappings[] = ['field_binding_id' => 'binding-description', 'external_field_key' => 'description'];
        }

        return [
            'field_mappings' => $fieldMappings,
            'connector_execution_configuration' => ['attribute_set_id' => 4],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function configurableSnapshot(): array
    {
        return [
            'field_mappings' => [
                ['field_binding_id' => 'binding-name', 'external_field_key' => 'name'],
                ['field_binding_id' => 'binding-sku', 'external_field_key' => 'sku'],
                ['field_binding_id' => 'binding-status', 'external_field_key' => 'status'],
                [
                    'field_binding_id' => 'binding-color',
                    'external_field_key' => 'color',
                    'option_mappings' => [
                        ['internal_option_key' => 'blue', 'external_option_value' => '93'],
                        ['internal_option_key' => 'red', 'external_option_value' => '94'],
                    ],
                ],
            ],
            'connector_execution_configuration' => ['attribute_set_id' => 4],
        ];
    }

    private function baseMetadataFixture(bool $withDescription = false): AdobeProductExportExecutionMetadata
    {
        $attributes = [
            'name' => new AdobeAttributeMetadata(71, 'name', 'text', 'global', []),
            'sku' => new AdobeAttributeMetadata(74, 'sku', 'text', 'global', []),
            'status' => new AdobeAttributeMetadata(97, 'status', 'select', 'global', ['1' => 'Enabled', '2' => 'Disabled']),
            'color' => new AdobeAttributeMetadata(100, 'color', 'select', 'global', ['93' => 'Blue', '94' => 'Red']),
        ];

        if ($withDescription) {
            $attributes['description'] = new AdobeAttributeMetadata(76, 'description', 'textarea', 'global', []);
        }

        return new AdobeProductExportExecutionMetadata(
            selectedAttributeSetId: 4,
            attributeSets: [['attribute_set_id' => 4, 'attribute_set_name' => 'Default']],
            attributes: $attributes,
        );
    }
}
