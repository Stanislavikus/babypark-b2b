<?php

namespace Tests\Unit\Connectors\AdobePaaS\Command;

use App\Support\Connectors\AdobePaaS\AdobeMagentoAttributeSetMaterializationPolicy;
use App\Support\Connectors\AdobePaaS\AdobeMagentoWeightUnitNormalizer;
use App\Support\Connectors\AdobePaaS\AdobePaaSRequestContext;
use App\Support\Connectors\AdobePaaS\AdobeProductPlatformMassUnit;
use App\Support\Connectors\AdobePaaS\AdobeProductShippingWeightResolver;
use App\Support\Connectors\AdobePaaS\Command\AdobeConfigurableDesiredStateCompiler;
use App\Support\Connectors\AdobePaaS\Command\AdobeConfigurableParentSkuGenerator;
use App\Support\Connectors\AdobePaaS\Command\AdobeProductCommandCompilationException;
use App\Support\Connectors\AdobePaaS\Command\AdobeProductCommandRequestFactory;
use App\Support\Connectors\AdobePaaS\Command\AdobeProductDesiredState;
use App\Support\Connectors\AdobePaaS\Command\AdobeProductDesiredStateCompiler;
use App\Support\Connectors\AdobePaaS\Command\AdobeProductObservedState;
use App\Support\Connectors\AdobePaaS\Command\AdobeProductRemoteGetClassification;
use App\Support\Connectors\AdobePaaS\Command\AdobeProductRemoteGetClassifier;
use App\Support\Connectors\AdobePaaS\Command\AdobeProductRemoteStateComparator;
use App\Support\Connectors\AdobePaaS\Command\AdobeProductRemoteStateNormalizer;
use App\Support\Connectors\AdobePaaS\Command\AdobeProductSimpleCommandInput;
use App\Support\Connectors\AdobePaaS\Semantic\AdobeProductExportSemanticOperation;
use App\Support\Connectors\AdobePaaS\Semantic\AdobeProductExportSemanticResult;
use App\Support\Connectors\OAuth1\OAuth1Credentials;
use App\Support\Connectors\OAuth1\OAuth1RequestSigner;
use App\Support\Connectors\OAuth1\OAuth1SigningContext;
use App\Support\Connectors\Transport\ConnectorHttpResult;
use App\Support\Connectors\Transport\ConnectorTransportException;
use App\Support\Connectors\Transport\TransportFailureReason;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\Connectors\AdobePaaS\Command\AdobeConfigurableCommandTestFixtures;
use Tests\Support\Connectors\AdobePaaS\Command\AdobeProductCommandTestFixtures;
use Tests\TestCase;

class AdobeProductCommandFoundationUnitTest extends TestCase
{
    private AdobeProductDesiredStateCompiler $compiler;

    private AdobeProductRemoteGetClassifier $classifier;

    private AdobeProductRemoteStateComparator $comparator;

    protected function setUp(): void
    {
        parent::setUp();

        $normalizer = new AdobeProductRemoteStateNormalizer;
        $this->compiler = new AdobeProductDesiredStateCompiler;
        $this->classifier = new AdobeProductRemoteGetClassifier($normalizer);
        $this->comparator = new AdobeProductRemoteStateComparator;
    }

    #[Test]
    public function blocking_semantic_result_cannot_compile_desired_state(): void
    {
        $this->expectException(AdobeProductCommandCompilationException::class);

        $this->compiler->compileFromSemanticResult(AdobeProductCommandTestFixtures::blockingSemanticResult());
    }

    #[Test]
    public function post_body_uses_technical_price_and_disabled_status_when_source_owns_price(): void
    {
        config(['adobe.magento_create_technical_price' => 0.0]);

        $result = AdobeProductCommandTestFixtures::semanticResult([
            'resolved_price' => [
                'effective_net_price' => 0.0,
                'gross_price' => 0.0,
                'currency' => 'UAH',
                'vat_rate' => 0.0,
                'source' => 'source_owned_magento_create_technical_price',
            ],
            'export_write_status' => false,
            'export_force_magento_create_disabled_status' => true,
            'status' => 1,
        ]);

        $desired = $this->compiler->compileFromSemanticResult($result);
        $factory = new AdobeProductCommandRequestFactory(new OAuth1RequestSigner);
        $httpContext = new AdobePaaSRequestContext(
            baseUrl: 'https://shop.example.com',
            storeCode: 'default',
            credentials: new OAuth1Credentials('ck', 'cs', 'at', 'ts'),
        );
        $signingContext = new OAuth1SigningContext('nonce', 1_700_000_000);

        $createPayload = json_decode(
            (string) $factory->buildPost($httpContext, $desired, $signingContext)->getBody(),
            true,
            flags: JSON_THROW_ON_ERROR,
        );

        $this->assertEquals(0.0, (float) $createPayload['product']['price']);
        $this->assertSame(2, $createPayload['product']['status']);

        $updatePayload = json_decode(
            (string) $factory->buildPut($httpContext, $desired, $signingContext)->getBody(),
            true,
            flags: JSON_THROW_ON_ERROR,
        );

        $this->assertArrayNotHasKey('price', $updatePayload['product']);
        $this->assertArrayNotHasKey('status', $updatePayload['product']);
    }

    #[Test]
    public function compiler_uses_effective_net_price_not_gross_price(): void
    {
        $result = AdobeProductCommandTestFixtures::semanticResult([
            'resolved_price' => [
                'effective_net_price' => 80.0,
                'gross_price' => 96.0,
                'currency' => 'UAH',
                'vat_rate' => 20.0,
                'source' => 'base_price_cache',
            ],
        ]);

        $desired = $this->compiler->compileFromSemanticResult($result);

        $this->assertSame(80.0, $desired->price);
        $this->assertSame('UAH', $desired->priceCurrency);
    }

    #[Test]
    public function mapped_custom_values_do_not_override_connector_owned_top_level_fields(): void
    {
        $result = AdobeProductCommandTestFixtures::semanticResult([
            'mapped_variant_values' => [
                'binding-sku' => [
                    'internal_code' => 'sku',
                    'internal_value' => 'OVERRIDE-SKU',
                    'external_value' => 'OVERRIDE-SKU',
                    'external_field_key' => 'sku',
                ],
                'binding-custom' => [
                    'internal_code' => 'description',
                    'internal_value' => 'Custom text',
                    'external_value' => 'Custom text',
                    'external_field_key' => 'description',
                ],
            ],
        ]);

        $desired = $this->compiler->compileFromSemanticResult($result);

        $this->assertSame('SKU-TEST-1', $desired->sku);
        $this->assertSame(['description' => 'Custom text'], $desired->customAttributes);
    }

    #[Test]
    public function compiler_skips_provider_managed_timestamp_mappings_in_custom_attributes(): void
    {
        $result = AdobeProductCommandTestFixtures::semanticResult([
            'mapped_product_values' => [
                'binding-created' => [
                    'external_field_key' => 'created_at',
                    'external_value' => '2026-12-17',
                ],
                'binding-updated' => [
                    'external_field_key' => 'updated_at',
                    'external_value' => '2026-12-17',
                ],
                'binding-desc' => [
                    'external_field_key' => 'description',
                    'external_value' => 'Visible text',
                ],
            ],
        ]);

        $desired = $this->compiler->compileFromSemanticResult($result);

        $this->assertSame(['description' => 'Visible text'], $desired->customAttributes);
        $this->assertSame([], $desired->clearedCustomAttributeKeys);
        $this->assertSame([], $desired->customAttributeClearIntents);
    }

    #[Test]
    public function compiler_skips_magento_provider_managed_system_attributes_without_clear_intent(): void
    {
        $providerManagedMappings = [];

        foreach (['has_options', 'required_options', 'minimal_price', 'old_id'] as $key) {
            $providerManagedMappings['binding-'.$key] = [
                'external_field_key' => $key,
                'external_value' => '',
                'clear_external_value' => true,
                'external_frontend_input' => 'text',
                'external_scope' => 'global',
                'external_is_required' => false,
            ];
            $providerManagedMappings['binding-'.$key.'-filled'] = [
                'external_field_key' => $key,
                'external_value' => '1',
                'external_frontend_input' => 'text',
                'external_scope' => 'global',
                'external_is_required' => false,
            ];
        }

        $desired = $this->compiler->compileFromSemanticResult(
            AdobeProductCommandTestFixtures::semanticResult([
                'mapped_product_values' => $providerManagedMappings,
                'mapped_variant_values' => [
                    'binding-desc' => [
                        'external_field_key' => 'description',
                        'external_value' => 'Visible text',
                    ],
                ],
            ]),
        );

        $this->assertSame(['description' => 'Visible text'], $desired->customAttributes);
        $this->assertSame([], $desired->clearedCustomAttributeKeys);
        $this->assertSame([], $desired->customAttributeClearIntents);
    }

    #[Test]
    public function simple_child_compiler_skips_magento_provider_managed_system_attributes_without_clear_intent(): void
    {
        $semantic = AdobeConfigurableCommandTestFixtures::configurableSemanticResult(
            children: [[
                'variant_id' => '10',
                'sku' => 'CHILD-BLUE',
                'color' => 'blue',
                'color_index' => '93',
            ]],
        );

        $operations = $semantic->operations;
        foreach ($operations as $index => $operation) {
            if ($operation->operation !== 'simple_child') {
                continue;
            }

            $context = $operation->context;
            $context['mapped_product_values'] = [
                'binding-has-options' => [
                    'external_field_key' => 'has_options',
                    'external_value' => '',
                    'clear_external_value' => true,
                    'external_frontend_input' => 'text',
                    'external_scope' => 'global',
                    'external_is_required' => false,
                ],
            ];

            $operations[$index] = new AdobeProductExportSemanticOperation('simple_child', $context);
        }

        $semantic = new AdobeProductExportSemanticResult($semantic->findings, $operations);

        $desired = $this->compiler->compileSimpleChildFromSemanticResult($semantic, '10');

        $this->assertArrayHasKey('color', $desired->customAttributes);
        $this->assertSame([], $desired->clearedCustomAttributeKeys);
        $this->assertSame([], $desired->customAttributeClearIntents);
    }

    #[Test]
    public function configurable_parent_compiler_never_writes_provider_managed_system_attributes(): void
    {
        $semantic = AdobeConfigurableCommandTestFixtures::configurableSemanticResult();
        $operations = $semantic->operations;

        foreach ($operations as $index => $operation) {
            if ($operation->operation !== 'configurable_parent') {
                continue;
            }

            $context = $operation->context;
            $context['mapped_product_values'] = [
                'binding-has-options' => [
                    'external_field_key' => 'has_options',
                    'external_value' => '1',
                ],
                'binding-minimal-price' => [
                    'external_field_key' => 'minimal_price',
                    'external_value' => '',
                    'clear_external_value' => true,
                ],
                'binding-description' => [
                    'external_field_key' => 'description',
                    'external_value' => 'Parent text',
                ],
            ];

            $operations[$index] = new AdobeProductExportSemanticOperation('configurable_parent', $context);
        }

        $semantic = new AdobeProductExportSemanticResult($semantic->findings, $operations);

        $desired = (new AdobeConfigurableDesiredStateCompiler(new AdobeConfigurableParentSkuGenerator))->compile(
            $semantic,
            'workspace-1',
            null,
        );

        $this->assertSame(['description' => 'Parent text'], $desired->parent->customAttributes);
    }

    #[Test]
    public function configurable_parent_create_parent_always_disabled_status_while_update_parent_uses_mapped_status_when_platform_owns(): void
    {
        $compiler = new AdobeConfigurableDesiredStateCompiler(new AdobeConfigurableParentSkuGenerator);
        $desired = $compiler->compile(
            AdobeConfigurableCommandTestFixtures::configurableSemanticResult(),
            'workspace-1',
            null,
        );

        $this->assertTrue($desired->parent->writeStatus);
        $this->assertSame(1, $desired->parent->status);
        $this->assertNotNull($desired->createParent);
        $this->assertSame(2, $desired->createParent->status);

        $factory = new AdobeProductCommandRequestFactory(new OAuth1RequestSigner);
        $httpContext = new AdobePaaSRequestContext(
            baseUrl: 'https://shop.example.com',
            storeCode: 'default',
            credentials: new OAuth1Credentials('ck', 'cs', 'at', 'ts'),
        );
        $signingContext = new OAuth1SigningContext('nonce', 1_700_000_000);

        $createPayload = json_decode(
            (string) $factory->buildPostParent($httpContext, $desired->createParent, $signingContext)->getBody(),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
        $this->assertSame(2, $createPayload['product']['status']);

        $updatePayload = json_decode(
            (string) $factory->buildPutParent($httpContext, $desired->parent, $signingContext)->getBody(),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
        $this->assertSame(1, $updatePayload['product']['status']);
    }

    #[Test]
    public function configurable_parent_update_omits_status_from_write_body_when_source_owns_status(): void
    {
        $semantic = AdobeConfigurableCommandTestFixtures::configurableSemanticResult();
        $operations = $semantic->operations;

        foreach ($operations as $index => $operation) {
            if ($operation->operation !== 'configurable_parent') {
                continue;
            }

            $context = $operation->context;
            $context['export_write_status'] = false;
            $operations[$index] = new AdobeProductExportSemanticOperation('configurable_parent', $context);
        }

        $semantic = new AdobeProductExportSemanticResult($semantic->findings, $operations);

        $desired = (new AdobeConfigurableDesiredStateCompiler(new AdobeConfigurableParentSkuGenerator))->compile(
            $semantic,
            'workspace-1',
            null,
        );

        $this->assertFalse($desired->parent->writeStatus);
        $this->assertNotNull($desired->createParent);
        $this->assertSame(2, $desired->createParent->status);

        $factory = new AdobeProductCommandRequestFactory(new OAuth1RequestSigner);
        $httpContext = new AdobePaaSRequestContext(
            baseUrl: 'https://shop.example.com',
            storeCode: 'default',
            credentials: new OAuth1Credentials('ck', 'cs', 'at', 'ts'),
        );
        $signingContext = new OAuth1SigningContext('nonce', 1_700_000_000);

        $createPayload = json_decode(
            (string) $factory->buildPostParent($httpContext, $desired->createParent, $signingContext)->getBody(),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
        $this->assertSame(2, $createPayload['product']['status']);

        $updatePayload = json_decode(
            (string) $factory->buildPutParent($httpContext, $desired->parent, $signingContext)->getBody(),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
        $this->assertArrayNotHasKey('status', $updatePayload['product']);
    }

    #[Test]
    public function comparator_ignores_provider_managed_custom_attribute_keys(): void
    {
        $desired = new AdobeProductDesiredState(
            productVariantId: 'variant-1',
            sku: 'SKU-1',
            name: 'Name',
            attributeSetId: 4,
            typeId: 'simple',
            status: 1,
            visibility: 4,
            price: 10.0,
            priceCurrency: 'UAH',
            customAttributes: [
                'description' => 'x',
                'created_at' => '2026-12-17',
                'updated_at' => '2026-12-17',
            ],
        );

        $observed = new AdobeProductObservedState(
            entityId: 1,
            sku: 'SKU-1',
            name: 'Name',
            attributeSetId: 4,
            typeId: 'simple',
            status: 1,
            visibility: 4,
            price: 10.0,
            weight: null,
            customAttributes: ['description' => 'x'],
        );

        $this->assertTrue($this->comparator->controlledStateMatches($desired, $observed));

        $priceMismatch = new AdobeProductObservedState(
            entityId: 1,
            sku: 'SKU-1',
            name: 'Name',
            attributeSetId: 4,
            typeId: 'simple',
            status: 1,
            visibility: 4,
            price: 99.0,
            weight: null,
            customAttributes: ['description' => 'x'],
        );

        $this->assertFalse($this->comparator->controlledStateMatches(
            new AdobeProductDesiredState(
                productVariantId: 'variant-1',
                sku: 'SKU-1',
                name: 'Name',
                attributeSetId: 4,
                typeId: 'simple',
                status: 1,
                visibility: 4,
                price: 10.0,
                priceCurrency: 'UAH',
                customAttributes: ['description' => 'x'],
            ),
            $priceMismatch,
        ));
    }

    #[Test]
    public function materialization_policy_excludes_provider_system_product_columns(): void
    {
        $policy = new AdobeMagentoAttributeSetMaterializationPolicy;

        foreach (['created_at', 'updated_at', 'has_options', 'required_options', 'minimal_price', 'old_id'] as $key) {
            $this->assertTrue($policy->isSystemOrExcludedAttribute($key), $key);
        }
    }

    #[Test]
    public function comparator_ignores_magento_option_flags_when_only_difference(): void
    {
        $desired = new AdobeProductDesiredState(
            productVariantId: 'variant-1',
            sku: 'SKU-1',
            name: 'Name',
            attributeSetId: 4,
            typeId: 'simple',
            status: 1,
            visibility: 4,
            price: 10.0,
            priceCurrency: 'UAH',
            customAttributes: ['description' => 'x'],
        );

        $observed = new AdobeProductObservedState(
            entityId: 1,
            sku: 'SKU-1',
            name: 'Name',
            attributeSetId: 4,
            typeId: 'simple',
            status: 1,
            visibility: 4,
            price: 10.0,
            weight: null,
            customAttributes: [
                'description' => 'x',
                'has_options' => '0',
                'required_options' => '0',
            ],
        );

        $this->assertTrue($this->comparator->controlledStateMatches($desired, $observed));
    }

    #[Test]
    public function valid_product_get_is_classified_as_found(): void
    {
        $payload = AdobeProductCommandTestFixtures::remoteProductPayload();
        $result = $this->classifier->classify(
            'SKU-TEST-1',
            new ConnectorHttpResult(200, [], json_encode($payload, JSON_THROW_ON_ERROR)),
        );

        $this->assertSame(AdobeProductRemoteGetClassification::Found, $result->classification);
        $this->assertNotNull($result->observedState);
        $this->assertTrue($result->mediaRoleLabelMaterializationSafe);
    }

    #[Test]
    public function product_get_detects_media_role_label_materialization_risk(): void
    {
        $payload = AdobeProductCommandTestFixtures::remoteProductPayload([
            'media_gallery_entries' => [[
                'id' => 1,
                'label' => 'Merchant media label',
                'types' => ['image', 'small_image', 'thumbnail'],
            ]],
            'custom_attributes' => [],
        ]);

        $result = $this->classifier->classify(
            'SKU-TEST-1',
            new ConnectorHttpResult(200, [], json_encode($payload, JSON_THROW_ON_ERROR)),
        );

        $this->assertSame(AdobeProductRemoteGetClassification::Found, $result->classification);
        $this->assertFalse($result->mediaRoleLabelMaterializationSafe);
    }

    #[Test]
    public function product_get_accepts_existing_media_role_label_projections_as_safe(): void
    {
        $payload = AdobeProductCommandTestFixtures::remoteProductPayload([
            'media_gallery_entries' => [[
                'id' => 1,
                'label' => 'Merchant media label',
                'types' => ['image', 'small_image', 'thumbnail'],
            ]],
            'custom_attributes' => [
                ['attribute_code' => 'image_label', 'value' => 'Merchant media label'],
                ['attribute_code' => 'small_image_label', 'value' => 'Merchant media label'],
                ['attribute_code' => 'thumbnail_label', 'value' => 'Merchant media label'],
            ],
        ]);

        $result = $this->classifier->classify(
            'SKU-TEST-1',
            new ConnectorHttpResult(200, [], json_encode($payload, JSON_THROW_ON_ERROR)),
        );

        $this->assertSame(AdobeProductRemoteGetClassification::Found, $result->classification);
        $this->assertTrue($result->mediaRoleLabelMaterializationSafe);
    }

    #[Test]
    public function product_get_rejects_orphaned_media_role_label_projection(): void
    {
        $payload = AdobeProductCommandTestFixtures::remoteProductPayload([
            'media_gallery_entries' => [],
            'custom_attributes' => [
                ['attribute_code' => 'image_label', 'value' => 'Orphaned role label'],
            ],
        ]);

        $result = $this->classifier->classify(
            'SKU-TEST-1',
            new ConnectorHttpResult(200, [], json_encode($payload, JSON_THROW_ON_ERROR)),
        );

        $this->assertSame(AdobeProductRemoteGetClassification::Found, $result->classification);
        $this->assertFalse($result->mediaRoleLabelMaterializationSafe);
    }

    #[Test]
    public function product_get_rejects_mismatched_existing_media_role_label_projection(): void
    {
        $payload = AdobeProductCommandTestFixtures::remoteProductPayload([
            'media_gallery_entries' => [[
                'id' => 1,
                'label' => 'Gallery label',
                'types' => ['image'],
            ]],
            'custom_attributes' => [
                ['attribute_code' => 'image_label', 'value' => 'Different projection'],
            ],
        ]);

        $result = $this->classifier->classify(
            'SKU-TEST-1',
            new ConnectorHttpResult(200, [], json_encode($payload, JSON_THROW_ON_ERROR)),
        );

        $this->assertSame(AdobeProductRemoteGetClassification::Found, $result->classification);
        $this->assertFalse($result->mediaRoleLabelMaterializationSafe);
    }

    #[Test]
    public function verified_product_not_found_response_is_trusted_known_missing(): void
    {
        $result = $this->classifier->classify(
            'SKU-MISSING',
            new ConnectorHttpResult(
                404,
                [],
                AdobeProductCommandTestFixtures::trustedMissing404Body('SKU-MISSING'),
            ),
        );

        $this->assertSame(AdobeProductRemoteGetClassification::TrustedKnownMissing, $result->classification);
    }

    #[Test]
    public function real_magento_product_missing_message_is_trusted_known_missing(): void
    {
        $result = $this->classifier->classify(
            'SKU-MISSING',
            new ConnectorHttpResult(
                404,
                [],
                json_encode([
                    'message' => "The product that was requested doesn't exist. Verify the product and try again.",
                ], JSON_THROW_ON_ERROR),
            ),
        );

        $this->assertSame(AdobeProductRemoteGetClassification::TrustedKnownMissing, $result->classification);
    }

    #[Test]
    public function generic_404_is_not_trusted_missing(): void
    {
        $result = $this->classifier->classify(
            'SKU-MISSING',
            new ConnectorHttpResult(404, [], '{"message":"Request does not match any route."}'),
        );

        $this->assertSame(AdobeProductRemoteGetClassification::UntrustedOrFailed, $result->classification);
    }

    #[Test]
    public function transport_and_server_failures_are_never_trusted_missing(): void
    {
        $transport = $this->classifier->classify(
            'SKU-1',
            null,
            new ConnectorTransportException(TransportFailureReason::Timeout),
        );
        $server = $this->classifier->classify(
            'SKU-1',
            new ConnectorHttpResult(500, [], '{"message":"Server error"}'),
        );
        $rateLimited = $this->classifier->classify(
            'SKU-1',
            new ConnectorHttpResult(429, [], '{"message":"Too many requests"}'),
        );

        $this->assertSame(AdobeProductRemoteGetClassification::UntrustedOrFailed, $transport->classification);
        $this->assertSame(AdobeProductRemoteGetClassification::UntrustedOrFailed, $server->classification);
        $this->assertSame(AdobeProductRemoteGetClassification::UntrustedOrFailed, $rateLimited->classification);
    }

    #[Test]
    public function comparator_detects_controlled_state_differences_deterministically(): void
    {
        $desired = new AdobeProductDesiredState(
            productVariantId: 'variant-1',
            sku: 'SKU-1',
            name: 'Name',
            attributeSetId: 4,
            typeId: 'simple',
            status: 1,
            visibility: 4,
            price: 100.0,
            priceCurrency: 'UAH',
            customAttributes: ['description' => 'A'],
        );

        $matching = new AdobeProductObservedState(
            entityId: 77,
            sku: 'SKU-1',
            name: 'Name',
            attributeSetId: 4,
            typeId: 'simple',
            status: 1,
            visibility: 4,
            price: 100.0,
            weight: null,
            customAttributes: ['description' => 'A'],
        );

        $different = new AdobeProductObservedState(
            entityId: 77,
            sku: 'SKU-1',
            name: 'Different',
            attributeSetId: 4,
            typeId: 'simple',
            status: 1,
            visibility: 4,
            price: 100.0,
            weight: null,
            customAttributes: ['description' => 'A'],
        );

        $this->assertTrue($this->comparator->controlledStateMatches($desired, $matching));
        $this->assertFalse($this->comparator->controlledStateMatches($desired, $different));
    }

    #[Test]
    public function comparator_ignores_unrelated_remote_custom_attributes(): void
    {
        $desired = new AdobeProductDesiredState(
            productVariantId: 'variant-1',
            sku: 'SKU-1',
            name: 'Name',
            attributeSetId: 4,
            typeId: 'simple',
            status: 1,
            visibility: 4,
            price: 100.0,
            priceCurrency: 'UAH',
            customAttributes: ['description' => 'A'],
        );

        $observedWithExtra = new AdobeProductObservedState(
            entityId: 77,
            sku: 'SKU-1',
            name: 'Name',
            attributeSetId: 4,
            typeId: 'simple',
            status: 1,
            visibility: 4,
            price: 100.0,
            weight: null,
            customAttributes: [
                'description' => 'A',
                'magento_default_color' => 'Blue',
            ],
        );

        $this->assertTrue($this->comparator->controlledStateMatches($desired, $observedWithExtra));
    }

    #[Test]
    public function comparator_detects_controlled_custom_attribute_mismatch(): void
    {
        $desired = new AdobeProductDesiredState(
            productVariantId: 'variant-1',
            sku: 'SKU-1',
            name: 'Name',
            attributeSetId: 4,
            typeId: 'simple',
            status: 1,
            visibility: 4,
            price: 100.0,
            priceCurrency: 'UAH',
            customAttributes: ['description' => 'A'],
        );

        $observedMismatch = new AdobeProductObservedState(
            entityId: 77,
            sku: 'SKU-1',
            name: 'Name',
            attributeSetId: 4,
            typeId: 'simple',
            status: 1,
            visibility: 4,
            price: 100.0,
            weight: null,
            customAttributes: ['description' => 'B'],
        );

        $this->assertFalse($this->comparator->controlledStateMatches($desired, $observedMismatch));
    }

    #[Test]
    public function comparator_accepts_safe_scalar_round_trips_without_collapsing_noncanonical_strings(): void
    {
        $desired = new AdobeProductDesiredState(
            productVariantId: 'variant-1',
            sku: 'SKU-1',
            name: 'Name',
            attributeSetId: 4,
            typeId: 'simple',
            status: 1,
            visibility: 4,
            price: 100.0,
            priceCurrency: 'UAH',
            customAttributes: [
                'int_value' => 93,
                'bool_value' => true,
            ],
        );

        $canonicalRoundTrip = new AdobeProductObservedState(
            entityId: 77,
            sku: 'SKU-1',
            name: 'Name',
            attributeSetId: 4,
            typeId: 'simple',
            status: 1,
            visibility: 4,
            price: 100.0,
            weight: null,
            customAttributes: [
                'int_value' => '93',
                'bool_value' => '1',
            ],
        );

        $nonCanonicalDesired = new AdobeProductDesiredState(
            productVariantId: 'variant-1',
            sku: 'SKU-1',
            name: 'Name',
            attributeSetId: 4,
            typeId: 'simple',
            status: 1,
            visibility: 4,
            price: 100.0,
            priceCurrency: 'UAH',
            customAttributes: ['textual_code' => '093'],
        );
        $numericObserved = new AdobeProductObservedState(
            entityId: 77,
            sku: 'SKU-1',
            name: 'Name',
            attributeSetId: 4,
            typeId: 'simple',
            status: 1,
            visibility: 4,
            price: 100.0,
            weight: null,
            customAttributes: ['textual_code' => 93],
        );

        $this->assertTrue($this->comparator->controlledStateMatches($desired, $canonicalRoundTrip));
        $this->assertFalse($this->comparator->controlledStateMatches($nonCanonicalDesired, $numericObserved));
    }

    #[Test]
    public function an_empty_value_is_not_sent_and_erases_nothing(): void
    {
        $desired = (new AdobeProductDesiredStateCompiler)->compileFromSemanticResult(
            AdobeProductCommandTestFixtures::semanticResult([
                'mapped_product_values' => [
                    'binding-empty' => ['external_field_key' => 'meta_description', 'external_value' => null],
                    'binding-filled' => ['external_field_key' => 'meta_title', 'external_value' => 'Title'],
                ],
                'mapped_variant_values' => [
                    'binding-variant' => ['external_field_key' => 'meta_title', 'external_value' => ''],
                ],
            ]),
        );

        $this->assertSame(['meta_title' => 'Title'], $desired->customAttributes);
        $this->assertSame([], $desired->clearedCustomAttributeKeys);
        $this->assertSame([], $desired->customAttributeClearIntents);
    }

    #[Test]
    public function compiler_preserves_controlled_custom_attribute_clear_intent(): void
    {
        $desired = (new AdobeProductDesiredStateCompiler)->compileFromSemanticResult(
            AdobeProductCommandTestFixtures::semanticResult([
                'mapped_product_values' => [
                    'binding-custom-text' => [
                        'external_field_key' => 'custom_text',
                        'external_value' => '',
                        'clear_external_value' => true,
                    ],
                ],
            ]),
        );

        $this->assertSame([], $desired->customAttributes);
        $this->assertSame(['custom_text'], $desired->clearedCustomAttributeKeys);
    }

    #[Test]
    public function generic_compiler_rejects_routing_field_writes_and_clears(): void
    {
        foreach (['url_key', 'url_path'] as $externalFieldKey) {
            foreach (['temporary-route', ''] as $externalValue) {
                try {
                    $this->compiler->compileFromSemanticResult(
                        AdobeProductCommandTestFixtures::semanticResult([
                            'mapped_product_values' => [
                                'binding-route' => [
                                    'external_field_key' => $externalFieldKey,
                                    'external_value' => $externalValue,
                                    'external_frontend_input' => 'text',
                                    'external_scope' => 'store',
                                    'external_is_required' => false,
                                ],
                            ],
                        ]),
                    );

                    $this->fail('Routing field generic compilation must fail closed: '.$externalFieldKey);
                } catch (AdobeProductCommandCompilationException $exception) {
                    $this->assertStringContainsString($externalFieldKey, $exception->getMessage());
                }
            }
        }
    }

    #[Test]
    public function compiler_has_no_public_operation_compilation_boundary(): void
    {
        $reflection = new \ReflectionClass(AdobeProductDesiredStateCompiler::class);

        foreach ($reflection->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
            if ($method->getDeclaringClass()->getName() !== AdobeProductDesiredStateCompiler::class) {
                continue;
            }

            foreach ($method->getParameters() as $parameter) {
                $type = $parameter->getType();

                if ($type instanceof \ReflectionNamedType
                    && $type->getName() === AdobeProductExportSemanticOperation::class
                ) {
                    $this->fail('Public API must not compile desired state directly from AdobeProductExportSemanticOperation.');
                }
            }
        }

        $this->assertTrue($reflection->hasMethod('compileFromSemanticResult'));
        $this->assertTrue($reflection->getMethod('compileFromSemanticResult')->isPublic());
    }

    #[Test]
    public function unresolved_mapping_binding_with_projected_value_fails_compilation(): void
    {
        $this->expectException(AdobeProductCommandCompilationException::class);

        $this->compiler->compileFromSemanticResult(
            AdobeProductCommandTestFixtures::semanticResult([
                'mapped_variant_values' => [
                    'binding-missing' => [
                        'internal_code' => 'description',
                        'internal_value' => 'Custom text',
                        'external_value' => 'Custom text',
                    ],
                ],
            ]),
        );
    }

    #[Test]
    public function desired_state_compilation_uses_semantic_external_field_key_provenance(): void
    {
        $desired = $this->compiler->compileFromSemanticResult(
            AdobeProductCommandTestFixtures::semanticResult([
                'mapped_variant_values' => [
                    'binding-custom' => [
                        'internal_code' => 'description',
                        'internal_value' => 'Custom text',
                        'external_value' => 'Custom text',
                        'external_field_key' => 'description',
                    ],
                ],
            ]),
        );

        $this->assertSame(['description' => 'Custom text'], $desired->customAttributes);
    }

    #[Test]
    public function command_input_has_no_separate_field_mappings_authority(): void
    {
        $reflection = new \ReflectionClass(AdobeProductSimpleCommandInput::class);

        $this->assertFalse($reflection->hasProperty('fieldMappings'));
    }

    #[Test]
    public function product_update_comparison_ignores_status_drift_when_write_status_false(): void
    {
        $desired = new AdobeProductDesiredState(
            productVariantId: 'variant-1',
            sku: 'SKU-1',
            name: 'Name',
            attributeSetId: 4,
            typeId: 'simple',
            status: 1,
            visibility: 4,
            price: 80.0,
            priceCurrency: 'UAH',
            customAttributes: [],
            writeStatus: false,
        );

        $observed = new AdobeProductObservedState(
            entityId: 77,
            sku: 'SKU-1',
            name: 'Name',
            attributeSetId: 4,
            typeId: 'simple',
            status: 2,
            visibility: 4,
            price: 80.0,
            weight: null,
            customAttributes: [],
        );

        $this->assertTrue($this->comparator->controlledStateMatchesForProductUpdate($desired, $observed));
    }

    #[Test]
    public function product_update_comparison_still_detects_status_drift_when_write_status_true(): void
    {
        $desired = new AdobeProductDesiredState(
            productVariantId: 'variant-1',
            sku: 'SKU-1',
            name: 'Name',
            attributeSetId: 4,
            typeId: 'simple',
            status: 1,
            visibility: 4,
            price: 80.0,
            priceCurrency: 'UAH',
            customAttributes: [],
            writeStatus: true,
        );

        $observed = new AdobeProductObservedState(
            entityId: 77,
            sku: 'SKU-1',
            name: 'Name',
            attributeSetId: 4,
            typeId: 'simple',
            status: 2,
            visibility: 4,
            price: 80.0,
            weight: null,
            customAttributes: [],
        );

        $this->assertFalse($this->comparator->controlledStateMatchesForProductUpdate($desired, $observed));
    }

    #[Test]
    public function product_update_comparison_ignores_remote_price_drift(): void
    {
        $desired = new AdobeProductDesiredState(
            productVariantId: 'variant-1',
            sku: 'SKU-1',
            name: 'Name',
            attributeSetId: 4,
            typeId: 'simple',
            status: 1,
            visibility: 4,
            price: 80.0,
            priceCurrency: 'UAH',
            customAttributes: [],
        );

        $observed = new AdobeProductObservedState(
            entityId: 77,
            sku: 'SKU-1',
            name: 'Name',
            attributeSetId: 4,
            typeId: 'simple',
            status: 1,
            visibility: 4,
            price: 5890.0,
            weight: null,
            customAttributes: [],
        );

        $this->assertFalse($this->comparator->controlledStateMatches($desired, $observed));
        $this->assertTrue($this->comparator->controlledStateMatchesForProductUpdate($desired, $observed));
    }

    #[Test]
    public function compiler_maps_resolved_shipping_weight_from_semantic_context(): void
    {
        $desired = $this->compiler->compileFromSemanticResult(
            AdobeProductCommandTestFixtures::semanticResult([
                'resolved_shipping_weight' => 2.5,
            ]),
        );

        $this->assertSame(2.5, $desired->weight);
    }

    #[Test]
    public function compiler_prefers_gross_weight_semantics_via_planner_payload(): void
    {
        $desired = $this->compiler->compileFromSemanticResult(
            AdobeProductCommandTestFixtures::semanticResult([
                'resolved_shipping_weight' => 3.0,
            ]),
        );

        $this->assertSame(3.0, $desired->weight);
    }

    #[Test]
    public function shipping_weight_resolver_prefers_gross_over_net(): void
    {
        $this->assertSame(2.0, AdobeProductShippingWeightResolver::resolve(2.0, 1.0));
    }

    #[Test]
    public function magento_kgs_store_unit_matches_platform_kg(): void
    {
        $this->assertTrue(AdobeMagentoWeightUnitNormalizer::platformUnitMatchesStoreUnit(
            AdobeProductPlatformMassUnit::KILOGRAM,
            'kgs',
        ));
    }
}
