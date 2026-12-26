<?php

namespace Tests\Unit\Connectors\AdobePaaS\Command;

use App\Support\Connectors\AdobePaaS\AdobePaaSRequestContext;
use App\Support\Connectors\AdobePaaS\Command\AdobeProductCommandRequestFactory;
use App\Support\Connectors\AdobePaaS\Command\AdobeProductDesiredState;
use App\Support\Connectors\AdobePaaS\Command\AdobeProductParentDesiredState;
use App\Support\Connectors\AdobePaaS\Media\AdobeProductMediaDesiredEntry;
use App\Support\Connectors\AdobePaaS\Media\AdobeProductMediaRole;
use App\Support\Connectors\AdobePaaS\Media\AdobeProductRemoteMediaMetadataEntry;
use App\Support\Connectors\Exceptions\ConnectorAccountSettingsValidationException;
use App\Support\Connectors\OAuth1\OAuth1Credentials;
use App\Support\Connectors\OAuth1\OAuth1RequestSigner;
use App\Support\Connectors\OAuth1\OAuth1SigningContext;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Tests\Unit\Connectors\OAuth1\AssertsOAuth1SecretsSafely;

class AdobeProductCommandRequestFactoryTest extends TestCase
{
    use AssertsOAuth1SecretsSafely;

    private AdobeProductCommandRequestFactory $factory;

    private AdobePaaSRequestContext $context;

    private OAuth1SigningContext $signingContext;

    protected function setUp(): void
    {
        parent::setUp();

        $this->factory = new AdobeProductCommandRequestFactory(new OAuth1RequestSigner);
        $this->context = new AdobePaaSRequestContext(
            baseUrl: 'https://shop.example.com',
            storeCode: 'default',
            credentials: new OAuth1Credentials('ck_test', 'cs_test', 'at_test', 'ts_test'),
        );
        $this->signingContext = new OAuth1SigningContext('abc123nonce', 1_700_000_000);
    }

    #[Test]
    public function get_request_uses_store_scoped_product_path_and_oauth_signature(): void
    {
        $request = $this->factory->buildGet($this->context, 'SKU/1', $this->signingContext);
        $expectedUrl = 'https://shop.example.com/rest/default/V1/products/SKU%2F1';
        $expectedAuthorization = (new OAuth1RequestSigner)->sign(
            'GET',
            $expectedUrl,
            null,
            null,
            $this->context->credentials,
            $this->signingContext,
        );

        $this->assertSame('GET', $request->getMethod());
        $this->assertSame($expectedUrl, (string) $request->getUri());
        self::assertSameOAuth1AuthorizationHeader($expectedAuthorization, $request->getHeaderLine('Authorization'));
    }

    #[Test]
    public function post_request_uses_product_envelope_and_json_body(): void
    {
        $desired = $this->desiredState();
        $request = $this->factory->buildPost($this->context, $desired, $this->signingContext);

        $this->assertSame('POST', $request->getMethod());
        $this->assertSame(
            'https://shop.example.com/rest/default/V1/products',
            (string) $request->getUri(),
        );
        $this->assertSame('application/json', $request->getHeaderLine('Content-Type'));

        $payload = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('SKU-TEST-1', $payload['product']['sku']);
        $this->assertSame('simple', $payload['product']['type_id']);
        $this->assertSame(100, $payload['product']['price']);
    }

    #[Test]
    public function put_request_omits_status_when_write_status_is_false(): void
    {
        $desired = new AdobeProductDesiredState(
            productVariantId: 'variant-1',
            sku: 'SKU-TEST-1',
            name: 'Test Product',
            attributeSetId: 4,
            typeId: 'simple',
            status: 1,
            visibility: 4,
            price: 100.0,
            priceCurrency: 'UAH',
            customAttributes: [],
            writeStatus: false,
        );
        $request = $this->factory->buildPut($this->context, $desired, $this->signingContext);

        $payload = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertArrayNotHasKey('status', $payload['product']);
    }

    #[Test]
    public function put_request_includes_status_when_write_status_is_true(): void
    {
        $desired = $this->desiredState();
        $request = $this->factory->buildPut($this->context, $desired, $this->signingContext);

        $payload = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(1, $payload['product']['status']);
    }

    #[Test]
    public function post_request_includes_disabled_status_when_write_status_false_even_if_desired_enabled(): void
    {
        $desired = new AdobeProductDesiredState(
            productVariantId: 'variant-1',
            sku: 'SKU-TEST-1',
            name: 'Test Product',
            attributeSetId: 4,
            typeId: 'simple',
            status: 2,
            visibility: 4,
            price: 100.0,
            priceCurrency: 'UAH',
            customAttributes: [],
            writeStatus: false,
        );
        $request = $this->factory->buildPost($this->context, $desired, $this->signingContext);

        $payload = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(2, $payload['product']['status']);
    }

    #[Test]
    public function parent_post_includes_disabled_status_even_when_update_parent_would_be_enabled(): void
    {
        $parent = new AdobeProductParentDesiredState(
            productId: 1,
            sku: 'CFG-PARENT',
            name: 'Parent',
            attributeSetId: 4,
            typeId: 'configurable',
            status: 2,
            visibility: 4,
            customAttributes: [],
            writeStatus: true,
        );
        $request = $this->factory->buildPostParent($this->context, $parent, $this->signingContext);

        $payload = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(2, $payload['product']['status']);
    }

    #[Test]
    public function parent_put_includes_mapped_status_when_write_status_is_true(): void
    {
        $parent = new AdobeProductParentDesiredState(
            productId: 1,
            sku: 'CFG-PARENT',
            name: 'Parent',
            attributeSetId: 4,
            typeId: 'configurable',
            status: 1,
            visibility: 4,
            customAttributes: [],
            writeStatus: true,
        );
        $request = $this->factory->buildPutParent($this->context, $parent, $this->signingContext);

        $payload = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(1, $payload['product']['status']);
    }

    #[Test]
    public function parent_put_omits_status_when_write_status_is_false(): void
    {
        $parent = new AdobeProductParentDesiredState(
            productId: 1,
            sku: 'CFG-PARENT',
            name: 'Parent',
            attributeSetId: 4,
            typeId: 'configurable',
            status: 1,
            visibility: 4,
            customAttributes: [],
            writeStatus: false,
        );
        $request = $this->factory->buildPutParent($this->context, $parent, $this->signingContext);

        $payload = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertArrayNotHasKey('status', $payload['product']);
    }

    #[Test]
    public function put_request_omits_price_but_keeps_weight_when_present(): void
    {
        $desired = new AdobeProductDesiredState(
            productVariantId: 'variant-1',
            sku: 'SKU-TEST-1',
            name: 'Test Product',
            attributeSetId: 4,
            typeId: 'simple',
            status: 1,
            visibility: 4,
            price: 100.0,
            priceCurrency: 'UAH',
            weight: 1.25,
            customAttributes: [],
        );
        $request = $this->factory->buildPut($this->context, $desired, $this->signingContext);

        $payload = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertArrayNotHasKey('price', $payload['product']);
        $this->assertSame(1.25, $payload['product']['weight']);
    }

    #[Test]
    public function post_request_includes_weight_when_present(): void
    {
        $desired = new AdobeProductDesiredState(
            productVariantId: 'variant-1',
            sku: 'SKU-TEST-1',
            name: 'Test Product',
            attributeSetId: 4,
            typeId: 'simple',
            status: 1,
            visibility: 4,
            price: 100.0,
            priceCurrency: 'UAH',
            weight: 2.0,
            customAttributes: [],
        );
        $request = $this->factory->buildPost($this->context, $desired, $this->signingContext);

        $payload = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(100, $payload['product']['price']);
        $this->assertEqualsWithDelta(2.0, (float) $payload['product']['weight'], 0.00001);
    }

    #[Test]
    public function delete_request_uses_store_scoped_product_path_and_oauth_signature(): void
    {
        $request = $this->factory->buildDelete($this->context, 'SKU-TEST-1', $this->signingContext);
        $expectedUrl = 'https://shop.example.com/rest/default/V1/products/SKU-TEST-1';
        $expectedAuthorization = (new OAuth1RequestSigner)->sign(
            'DELETE',
            $expectedUrl,
            null,
            null,
            $this->context->credentials,
            $this->signingContext,
        );

        $this->assertSame('DELETE', $request->getMethod());
        $this->assertSame($expectedUrl, (string) $request->getUri());
        self::assertSameOAuth1AuthorizationHeader($expectedAuthorization, $request->getHeaderLine('Authorization'));
    }

    #[Test]
    public function delete_request_rejects_reserved_all_store_scope(): void
    {
        $context = new AdobePaaSRequestContext(
            baseUrl: 'https://shop.example.com',
            storeCode: 'all',
            credentials: $this->context->credentials,
        );

        $this->expectException(ConnectorAccountSettingsValidationException::class);
        $this->factory->buildDelete($context, 'SKU-TEST-1', $this->signingContext);
    }

    #[Test]
    public function put_request_targets_sku_path_with_product_envelope(): void
    {
        $desired = $this->desiredState();
        $request = $this->factory->buildPut($this->context, $desired, $this->signingContext);

        $this->assertSame('PUT', $request->getMethod());
        $this->assertSame(
            'https://shop.example.com/rest/default/V1/products/SKU-TEST-1',
            (string) $request->getUri(),
        );

        $payload = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertArrayHasKey('product', $payload);
        $this->assertSame('SKU-TEST-1', $payload['product']['sku']);
    }

    #[Test]
    public function default_store_media_null_label_serializes_as_empty_string_for_magento_reset(): void
    {
        $request = $this->factory->buildPutMediaEntry(
            $this->context,
            'SKU-TEST-1',
            7,
            $this->mediaDesiredEntry(null),
            $this->remoteMediaMetadata(null),
            $this->signingContext,
        );

        $payload = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('', $payload['entry']['label']);
    }

    #[Test]
    public function non_default_store_media_null_label_remains_null_for_inheritance_semantics(): void
    {
        $context = new AdobePaaSRequestContext(
            baseUrl: 'https://shop.example.com',
            storeCode: 'uk_store',
            credentials: $this->context->credentials,
        );
        $request = $this->factory->buildPutMediaEntry(
            $context,
            'SKU-TEST-1',
            7,
            $this->mediaDesiredEntry(null),
            $this->remoteMediaMetadata(null),
            $this->signingContext,
        );

        $payload = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertArrayHasKey('label', $payload['entry']);
        $this->assertNull($payload['entry']['label']);
    }

    private function mediaDesiredEntry(?string $label): AdobeProductMediaDesiredEntry
    {
        return new AdobeProductMediaDesiredEntry(
            declarationIndex: 0,
            role: AdobeProductMediaRole::Primary,
            label: $label,
            position: 1,
            contentSha256: str_repeat('a', 64),
            mimeType: 'image/jpeg',
            filename: 'image.jpg',
            rawBytes: '',
        );
    }

    private function remoteMediaMetadata(?string $label): AdobeProductRemoteMediaMetadataEntry
    {
        return new AdobeProductRemoteMediaMetadataEntry(
            entryId: 7,
            mediaType: 'image',
            file: '/i/m/image.jpg',
            label: $label,
            position: 1,
            disabled: false,
            types: ['image', 'small_image', 'thumbnail', 'swatch_image'],
        );
    }

    private function desiredState(): AdobeProductDesiredState
    {
        return new AdobeProductDesiredState(
            productVariantId: 'variant-1',
            sku: 'SKU-TEST-1',
            name: 'Test Product',
            attributeSetId: 4,
            typeId: 'simple',
            status: 1,
            visibility: 4,
            price: 100.0,
            priceCurrency: 'UAH',
            customAttributes: [],
        );
    }
}
