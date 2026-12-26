<?php

namespace Tests\Feature\Sync;

use App\Models\ConnectorAccount;
use App\Models\DataSource;
use App\Models\ExternalRecordLink;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Workspace;
use App\Support\Connectors\AdobePaaS\Command\AdobeProductAppliedStateKnowledge;
use App\Support\Connectors\AdobePaaS\Command\AdobeProductSimpleCommandExecutor;
use App\Support\Connectors\AdobePaaS\Command\AdobeProductSimpleCommandInput;
use App\Support\Connectors\AdobePaaS\Command\AdobeProductWriteAccessClassification;
use App\Support\Connectors\Transport\ConnectorHttpResult;
use App\Support\Connectors\Transport\ConnectorHttpTransport;
use App\Support\Connectors\Transport\ConnectorOutboundRequest;
use App\Support\Connectors\Transport\ConnectorTransportException;
use App\Support\Connectors\Transport\TransportFailureReason;
use App\Support\Sync\Live\SyncLiveConsequentialWriteGate;
use Database\Seeders\ConnectorFoundationSeeder;
use Database\Seeders\WorkspaceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\CreatesConnectorAccountFixtures;
use Tests\Concerns\CreatesMerchantConfirmedExternalRecordLinks;
use Tests\Support\Connectors\AdobePaaS\Command\AdobeProductCommandTestFixtures;
use Tests\Support\Connectors\RecordingConnectorHttpTransport;
use Tests\TestCase;

class MagentoV1ModulelessSimpleWriteTest extends TestCase
{
    use CreatesConnectorAccountFixtures;
    use CreatesMerchantConfirmedExternalRecordLinks;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(WorkspaceSeeder::class);
        $this->seed(ConnectorFoundationSeeder::class);
    }

    #[Test]
    public function odoo_sourced_trusted_update_omits_status_and_keeps_remote_disabled(): void
    {
        $remoteName = 'Remote Name';
        $remoteStatus = 2;
        $transport = $this->bindTransport(function (ConnectorOutboundRequest $request) use (&$remoteName, &$remoteStatus): ConnectorHttpResult {
            if ($request->request->getMethod() === 'GET') {
                return $this->productResult(77, name: $remoteName, status: $remoteStatus);
            }

            $payload = json_decode((string) $request->request->getBody(), true, flags: JSON_THROW_ON_ERROR);
            $this->assertArrayNotHasKey('price', $payload['product']);
            $this->assertArrayNotHasKey('status', $payload['product']);
            $this->assertSame('Updated Name', $payload['product']['name']);
            $remoteName = (string) ($payload['product']['name'] ?? $remoteName);

            return new ConnectorHttpResult(200, [], '{}');
        });

        [$workspace, $account, $variant] = $this->trustedVariant('77', odooSourced: true);
        $result = $this->execute($workspace, $account->id, $variant->id, contextOverrides: [
            'product_id' => (string) $variant->product_id,
            'name' => 'Updated Name',
            'status' => 1,
            'export_write_status' => false,
        ]);

        $this->assertSame(AdobeProductAppliedStateKnowledge::KnownApplied, $result->appliedStateKnowledge);
        $this->assertSame('stock_write_verified', $result->evidence->reasonCode);
        $this->assertSame(2, $remoteStatus);
        $this->assertSame(['GET', 'PUT', 'GET'], $this->methods($transport));
    }

    #[Test]
    public function platform_sourced_trusted_update_still_includes_status(): void
    {
        $remoteName = 'Remote Name';
        $transport = $this->bindTransport(function (ConnectorOutboundRequest $request) use (&$remoteName): ConnectorHttpResult {
            if ($request->request->getMethod() === 'GET') {
                return $this->productResult(77, name: $remoteName, status: 1);
            }

            $payload = json_decode((string) $request->request->getBody(), true, flags: JSON_THROW_ON_ERROR);
            $this->assertArrayHasKey('status', $payload['product']);
            $this->assertSame(1, $payload['product']['status']);
            $remoteName = (string) ($payload['product']['name'] ?? $remoteName);

            return new ConnectorHttpResult(200, [], '{}');
        });

        [$workspace, $account, $variant] = $this->trustedVariant('77');
        $result = $this->execute($workspace, $account->id, $variant->id, contextOverrides: [
            'product_id' => (string) $variant->product_id,
            'name' => 'Updated Name',
            'status' => 1,
            'export_write_status' => true,
        ]);

        $this->assertSame(AdobeProductAppliedStateKnowledge::KnownApplied, $result->appliedStateKnowledge);
        $this->assertSame(['GET', 'PUT', 'GET'], $this->methods($transport));
    }

    #[Test]
    public function trusted_simple_product_uses_stock_get_put_get_and_verifies_identity(): void
    {
        $remoteName = 'Stale Remote Name';
        $transport = $this->bindTransport(function (ConnectorOutboundRequest $request) use (&$remoteName): ConnectorHttpResult {
            $method = $request->request->getMethod();

            if ($method === 'GET') {
                return $this->productResult(77, name: $remoteName);
            }

            $payload = json_decode((string) $request->request->getBody(), true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame('Test Product', $payload['product']['name']);
            $this->assertArrayNotHasKey('price', $payload['product']);
            $remoteName = (string) ($payload['product']['name'] ?? '');

            return new ConnectorHttpResult(200, [], '{}');
        });

        [$workspace, $account, $variant] = $this->trustedVariant('77');
        $result = $this->execute($workspace, $account->id, $variant->id);

        $this->assertSame(AdobeProductAppliedStateKnowledge::KnownApplied, $result->appliedStateKnowledge);
        $this->assertSame('stock_write_verified', $result->evidence->reasonCode);
        $this->assertSame(1, $result->evidence->consequentialWriteAttempts);
        $this->assertSame(1, $result->evidence->reconciliationGetAttempts);
        $this->assertSame(3, $transport->sendCount);

        $methods = array_map(
            static fn (ConnectorOutboundRequest $request): string => $request->request->getMethod(),
            $transport->recordedRequests,
        );
        $this->assertSame(['GET', 'PUT', 'GET'], $methods);

        foreach ($transport->recordedRequests as $recorded) {
            $this->assertStringNotContainsString('/safe-sync/', (string) $recorded->request->getUri());
        }

        $this->assertSame(
            'https://shop.example.com/rest/default/V1/products/SKU-TEST-1',
            (string) $transport->recordedRequests[1]->request->getUri(),
        );
    }

    #[Test]
    public function identity_mismatch_fails_closed_before_put(): void
    {
        $transport = $this->bindTransport(fn () => $this->productResult(999, 50.0));
        [$workspace, $account, $variant] = $this->trustedVariant('77');

        $result = $this->execute($workspace, $account->id, $variant->id);

        $this->assertSame(AdobeProductAppliedStateKnowledge::KnownNotApplied, $result->appliedStateKnowledge);
        $this->assertSame('identity_mismatch', $result->evidence->reasonCode);
        $this->assertSame(1, $transport->sendCount);
        $this->assertSame('GET', $transport->recordedRequests[0]->request->getMethod());
    }

    #[Test]
    public function post_write_identity_mismatch_is_ambiguous_and_never_known_applied(): void
    {
        $getCount = 0;
        $transport = $this->bindTransport(function (ConnectorOutboundRequest $request) use (&$getCount): ConnectorHttpResult {
            if ($request->request->getMethod() === 'GET') {
                $getCount++;

                return $this->productResult(
                    $getCount === 1 ? 77 : 999,
                    name: $getCount === 1 ? 'Stale Remote Name' : 'Test Product',
                );
            }

            return new ConnectorHttpResult(200, [], '{}');
        });
        [$workspace, $account, $variant] = $this->trustedVariant('77');

        $result = $this->execute($workspace, $account->id, $variant->id);

        $this->assertSame(AdobeProductAppliedStateKnowledge::UnknownOrAmbiguous, $result->appliedStateKnowledge);
        $this->assertSame('stock_post_write_identity_mismatch', $result->evidence->reasonCode);
        $this->assertSame(1, $result->evidence->consequentialWriteAttempts);
        $this->assertSame(1, $result->evidence->reconciliationGetAttempts);
        $this->assertSame(['GET', 'PUT', 'GET'], $this->methods($transport));
    }

    #[Test]
    public function linked_remote_missing_never_falls_back_to_post_create(): void
    {
        $transport = $this->bindTransport(fn () => new ConnectorHttpResult(
            404,
            [],
            AdobeProductCommandTestFixtures::trustedMissing404Body('SKU-TEST-1'),
        ));
        [$workspace, $account, $variant] = $this->trustedVariant('77');

        $result = $this->execute($workspace, $account->id, $variant->id);

        $this->assertSame(AdobeProductAppliedStateKnowledge::KnownNotApplied, $result->appliedStateKnowledge);
        $this->assertSame('linked_remote_product_missing', $result->evidence->reasonCode);
        $this->assertSame(1, $transport->sendCount);
        $this->assertSame('GET', $transport->recordedRequests[0]->request->getMethod());
    }

    #[Test]
    public function structured_write_permission_denial_is_known_not_applied_and_machine_classified(): void
    {
        $transport = $this->bindTransport(function (ConnectorOutboundRequest $request): ConnectorHttpResult {
            if ($request->request->getMethod() === 'GET') {
                return $this->productResult(77, name: 'Stale Remote Name');
            }

            return new ConnectorHttpResult(403, [], json_encode([
                'message' => 'Consumer is not authorized.',
                'parameters' => ['resources' => 'Magento_Catalog::products'],
            ], JSON_THROW_ON_ERROR));
        });
        [$workspace, $account, $variant] = $this->trustedVariant('77');

        $result = $this->execute($workspace, $account->id, $variant->id);

        $this->assertSame(AdobeProductAppliedStateKnowledge::KnownNotApplied, $result->appliedStateKnowledge);
        $this->assertSame('stock_write_permission_denied', $result->evidence->reasonCode);
        $this->assertSame(AdobeProductWriteAccessClassification::PermissionDenied, $result->evidence->writeAccessClassification);
        $this->assertSame(1, $result->evidence->consequentialWriteAttempts);
        $this->assertSame(0, $result->evidence->reconciliationGetAttempts);
        $this->assertSame(2, $transport->sendCount);
    }

    #[Test]
    public function ambiguous_access_rejection_reconciles_without_second_put(): void
    {
        $transport = $this->bindTransport(function (ConnectorOutboundRequest $request): ConnectorHttpResult {
            if ($request->request->getMethod() === 'GET') {
                return $this->productResult(77, name: 'Stale Remote Name');
            }

            return new ConnectorHttpResult(401, [], '{"message":"Access rejected"}');
        });
        [$workspace, $account, $variant] = $this->trustedVariant('77');

        $result = $this->execute($workspace, $account->id, $variant->id);

        $this->assertSame(AdobeProductAppliedStateKnowledge::UnknownOrAmbiguous, $result->appliedStateKnowledge);
        $this->assertSame('stock_write_http_rejected_or_failed', $result->evidence->reasonCode);
        $this->assertSame(AdobeProductWriteAccessClassification::AccessRejectedUndetermined, $result->evidence->writeAccessClassification);
        $this->assertSame(1, $result->evidence->consequentialWriteAttempts);
        $this->assertSame(1, $result->evidence->reconciliationGetAttempts);
        $this->assertSame(['GET', 'PUT', 'GET'], $this->methods($transport));
    }

    #[Test]
    public function transport_loss_after_put_reconciles_to_known_applied_without_retry(): void
    {
        $remoteName = 'Stale Remote Name';
        $transport = $this->bindTransport(function (ConnectorOutboundRequest $request) use (&$remoteName): ConnectorHttpResult {
            if ($request->request->getMethod() === 'GET') {
                return $this->productResult(77, name: $remoteName);
            }

            $payload = json_decode((string) $request->request->getBody(), true, flags: JSON_THROW_ON_ERROR);
            $remoteName = (string) ($payload['product']['name'] ?? '');
            throw new ConnectorTransportException(TransportFailureReason::Timeout);
        });
        [$workspace, $account, $variant] = $this->trustedVariant('77');

        $result = $this->execute($workspace, $account->id, $variant->id);

        $this->assertSame(AdobeProductAppliedStateKnowledge::KnownApplied, $result->appliedStateKnowledge);
        $this->assertSame('stock_write_verified', $result->evidence->reasonCode);
        $this->assertSame(['GET', 'PUT', 'GET'], $this->methods($transport));
        $this->assertSame(1, $result->evidence->consequentialWriteAttempts);
    }

    #[Test]
    public function successful_put_with_unverified_postcondition_remains_unknown(): void
    {
        $getCount = 0;
        $transport = $this->bindTransport(function (ConnectorOutboundRequest $request) use (&$getCount): ConnectorHttpResult {
            if ($request->request->getMethod() === 'GET') {
                $getCount++;

                return $this->productResult(
                    77,
                    name: $getCount === 1 ? 'Stale Remote Name' : 'Still Stale Remote Name',
                );
            }

            return new ConnectorHttpResult(200, [], '{}');
        });
        [$workspace, $account, $variant] = $this->trustedVariant('77');

        $result = $this->execute($workspace, $account->id, $variant->id);

        $this->assertSame(AdobeProductAppliedStateKnowledge::UnknownOrAmbiguous, $result->appliedStateKnowledge);
        $this->assertSame('stock_write_postcondition_unverified', $result->evidence->reasonCode);
        $this->assertSame(['GET', 'PUT', 'GET'], $this->methods($transport));
    }

    #[Test]
    public function already_matching_remote_state_is_known_applied_with_zero_put(): void
    {
        $transport = $this->bindTransport(fn () => $this->productResult(77, 100.0));
        [$workspace, $account, $variant] = $this->trustedVariant('77');

        $result = $this->execute($workspace, $account->id, $variant->id);

        $this->assertSame(AdobeProductAppliedStateKnowledge::KnownApplied, $result->appliedStateKnowledge);
        $this->assertSame('stock_state_already_matches', $result->evidence->reasonCode);
        $this->assertSame(0, $result->evidence->consequentialWriteAttempts);
        $this->assertSame(['GET'], $this->methods($transport));
    }

    #[Test]
    public function canonical_integer_custom_attribute_round_trip_is_verified_after_put(): void
    {
        $remoteValue = '92';
        $transport = $this->bindTransport(function (ConnectorOutboundRequest $request) use (&$remoteValue): ConnectorHttpResult {
            if ($request->request->getMethod() === 'GET') {
                return $this->productResult(77, 100.0, [[
                    'attribute_code' => 'custom_int',
                    'value' => $remoteValue,
                ]]);
            }

            $payload = json_decode((string) $request->request->getBody(), true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame(93, $payload['product']['custom_attributes'][0]['value']);
            $remoteValue = '93';

            return new ConnectorHttpResult(200, [], '{}');
        });
        [$workspace, $account, $variant] = $this->trustedVariant('77');

        $result = $this->execute($workspace, $account->id, $variant->id, contextOverrides: [
            'mapped_product_values' => [
                'binding-custom-int' => [
                    'external_field_key' => 'custom_int',
                    'external_value' => 93,
                ],
            ],
        ]);

        $this->assertSame(AdobeProductAppliedStateKnowledge::KnownApplied, $result->appliedStateKnowledge);
        $this->assertSame('stock_write_verified', $result->evidence->reasonCode);
        $this->assertSame(['GET', 'PUT', 'GET'], $this->methods($transport));
    }

    #[Test]
    public function certified_optional_store_text_clear_uses_empty_string_and_verifies_remote_absence(): void
    {
        $remoteHasAttribute = true;
        $transport = $this->bindTransport(function (ConnectorOutboundRequest $request) use (&$remoteHasAttribute): ConnectorHttpResult {
            if ($request->request->getMethod() === 'GET') {
                return $this->productResult(77, 100.0, $remoteHasAttribute ? [[
                    'attribute_code' => 'meta_title',
                    'value' => 'stale',
                ]] : []);
            }

            $payload = json_decode((string) $request->request->getBody(), true, flags: JSON_THROW_ON_ERROR);
            $clearEntry = collect($payload['product']['custom_attributes'] ?? [])->first(
                static fn (array $entry): bool => ($entry['attribute_code'] ?? null) === 'meta_title',
            );

            $this->assertIsArray($clearEntry);
            $this->assertSame('', $clearEntry['value'] ?? null);
            $remoteHasAttribute = false;

            return new ConnectorHttpResult(200, [], '{}');
        });
        [$workspace, $account, $variant] = $this->trustedVariant('77');

        $result = $this->execute($workspace, $account->id, $variant->id, contextOverrides: [
            'mapped_product_values' => [
                'binding-meta-title' => [
                    'external_field_key' => 'meta_title',
                    'external_value' => '',
                    'clear_external_value' => true,
                    'external_frontend_input' => 'text',
                    'external_scope' => 'store',
                    'external_is_required' => false,
                ],
            ],
        ]);

        $this->assertSame(AdobeProductAppliedStateKnowledge::KnownApplied, $result->appliedStateKnowledge);
        $this->assertSame('stock_write_verified', $result->evidence->reasonCode);
        $this->assertSame(1, $result->evidence->consequentialWriteAttempts);
        $this->assertSame(1, $result->evidence->reconciliationGetAttempts);
        $this->assertSame(['GET', 'PUT', 'GET'], $this->methods($transport));
    }

    #[Test]
    public function certified_optional_store_textarea_clear_uses_empty_string_and_verifies_remote_absence(): void
    {
        $remoteHasAttribute = true;
        $transport = $this->bindTransport(function (ConnectorOutboundRequest $request) use (&$remoteHasAttribute): ConnectorHttpResult {
            if ($request->request->getMethod() === 'GET') {
                return $this->productResult(77, 100.0, $remoteHasAttribute ? [[
                    'attribute_code' => 'meta_keyword',
                    'value' => 'stale',
                ]] : []);
            }

            $payload = json_decode((string) $request->request->getBody(), true, flags: JSON_THROW_ON_ERROR);
            $clearEntry = collect($payload['product']['custom_attributes'] ?? [])->first(
                static fn (array $entry): bool => ($entry['attribute_code'] ?? null) === 'meta_keyword',
            );

            $this->assertIsArray($clearEntry);
            $this->assertSame('', $clearEntry['value'] ?? null);
            $remoteHasAttribute = false;

            return new ConnectorHttpResult(200, [], '{}');
        });
        [$workspace, $account, $variant] = $this->trustedVariant('77');

        $result = $this->execute($workspace, $account->id, $variant->id, contextOverrides: [
            'mapped_product_values' => [
                'binding-meta-keyword' => [
                    'external_field_key' => 'meta_keyword',
                    'external_value' => '',
                    'clear_external_value' => true,
                    'external_frontend_input' => 'textarea',
                    'external_scope' => 'store',
                    'external_is_required' => false,
                ],
            ],
        ]);

        $this->assertSame(AdobeProductAppliedStateKnowledge::KnownApplied, $result->appliedStateKnowledge);
        $this->assertSame('stock_write_verified', $result->evidence->reasonCode);
        $this->assertSame(['GET', 'PUT', 'GET'], $this->methods($transport));
    }

    #[Test]
    public function certified_optional_global_select_clear_uses_null_and_verifies_remote_absence(): void
    {
        $remoteHasAttribute = true;
        $transport = $this->bindTransport(function (ConnectorOutboundRequest $request) use (&$remoteHasAttribute): ConnectorHttpResult {
            if ($request->request->getMethod() === 'GET') {
                return $this->productResult(77, 100.0, $remoteHasAttribute ? [[
                    'attribute_code' => 'country_of_manufacture',
                    'value' => 'CN',
                ]] : []);
            }

            $payload = json_decode((string) $request->request->getBody(), true, flags: JSON_THROW_ON_ERROR);
            $clearEntry = collect($payload['product']['custom_attributes'] ?? [])->first(
                static fn (array $entry): bool => ($entry['attribute_code'] ?? null) === 'country_of_manufacture',
            );

            $this->assertIsArray($clearEntry);
            $this->assertArrayHasKey('value', $clearEntry);
            $this->assertNull($clearEntry['value']);
            $remoteHasAttribute = false;

            return new ConnectorHttpResult(200, [], '{}');
        });
        [$workspace, $account, $variant] = $this->trustedVariant('77');

        $result = $this->execute($workspace, $account->id, $variant->id, contextOverrides: [
            'mapped_product_values' => [
                'binding-country' => [
                    'external_field_key' => 'country_of_manufacture',
                    'external_value' => '',
                    'clear_external_value' => true,
                    'external_frontend_input' => 'select',
                    'external_scope' => 'global',
                    'external_is_required' => false,
                ],
            ],
        ]);

        $this->assertSame(AdobeProductAppliedStateKnowledge::KnownApplied, $result->appliedStateKnowledge);
        $this->assertSame('stock_write_verified', $result->evidence->reasonCode);
        $this->assertSame(['GET', 'PUT', 'GET'], $this->methods($transport));
    }

    #[Test]
    public function certified_optional_store_date_clear_uses_empty_string_and_verifies_remote_absence(): void
    {
        $remoteHasAttribute = true;
        $transport = $this->bindTransport(function (ConnectorOutboundRequest $request) use (&$remoteHasAttribute): ConnectorHttpResult {
            if ($request->request->getMethod() === 'GET') {
                return $this->productResult(77, 100.0, $remoteHasAttribute ? [[
                    'attribute_code' => 'custom_design_from',
                    'value' => '2025-02-17 00:00:00',
                ]] : []);
            }

            $payload = json_decode((string) $request->request->getBody(), true, flags: JSON_THROW_ON_ERROR);
            $clearEntry = collect($payload['product']['custom_attributes'] ?? [])->first(
                static fn (array $entry): bool => ($entry['attribute_code'] ?? null) === 'custom_design_from',
            );

            $this->assertIsArray($clearEntry);
            $this->assertSame('', $clearEntry['value'] ?? null);
            $remoteHasAttribute = false;

            return new ConnectorHttpResult(200, [], '{}');
        });
        [$workspace, $account, $variant] = $this->trustedVariant('77');

        $result = $this->execute($workspace, $account->id, $variant->id, contextOverrides: [
            'mapped_product_values' => [
                'binding-custom-design-from' => [
                    'external_field_key' => 'custom_design_from',
                    'external_value' => '',
                    'clear_external_value' => true,
                    'external_frontend_input' => 'date',
                    'external_scope' => 'store',
                    'external_is_required' => false,
                ],
            ],
        ]);

        $this->assertSame(AdobeProductAppliedStateKnowledge::KnownApplied, $result->appliedStateKnowledge);
        $this->assertSame('stock_write_verified', $result->evidence->reasonCode);
        $this->assertSame(['GET', 'PUT', 'GET'], $this->methods($transport));
    }

    #[Test]
    public function optional_website_price_clear_remains_fail_closed(): void
    {
        $transport = $this->bindTransport(fn () => $this->productResult(77, 100.0, [[
            'attribute_code' => 'c_carseats_adac_rating',
            'value' => '2.000000',
        ]]));
        [$workspace, $account, $variant] = $this->trustedVariant('77');

        $result = $this->execute($workspace, $account->id, $variant->id, contextOverrides: [
            'mapped_product_values' => [
                'binding-rating' => [
                    'external_field_key' => 'c_carseats_adac_rating',
                    'external_value' => '',
                    'clear_external_value' => true,
                    'external_frontend_input' => 'price',
                    'external_scope' => 'website',
                    'external_is_required' => false,
                ],
            ],
        ]);

        $this->assertSame(AdobeProductAppliedStateKnowledge::KnownNotApplied, $result->appliedStateKnowledge);
        $this->assertSame('stock_custom_attribute_clear_not_certified', $result->evidence->reasonCode);
        $this->assertSame(['GET'], $this->methods($transport));
    }

    #[Test]
    public function required_store_text_clear_remains_fail_closed(): void
    {
        $transport = $this->bindTransport(fn () => $this->productResult(77, 100.0, [[
            'attribute_code' => 'required_text',
            'value' => 'stale',
        ]]));
        [$workspace, $account, $variant] = $this->trustedVariant('77');

        $result = $this->execute($workspace, $account->id, $variant->id, contextOverrides: [
            'mapped_product_values' => [
                'binding-required-text' => [
                    'external_field_key' => 'required_text',
                    'external_value' => '',
                    'clear_external_value' => true,
                    'external_frontend_input' => 'text',
                    'external_scope' => 'store',
                    'external_is_required' => true,
                ],
            ],
        ]);

        $this->assertSame(AdobeProductAppliedStateKnowledge::KnownNotApplied, $result->appliedStateKnowledge);
        $this->assertSame('stock_custom_attribute_clear_not_certified', $result->evidence->reasonCode);
        $this->assertSame(['GET'], $this->methods($transport));
    }

    #[Test]
    public function optional_global_text_clear_remains_fail_closed(): void
    {
        $transport = $this->bindTransport(fn () => $this->productResult(77, 100.0, [[
            'attribute_code' => 'global_text',
            'value' => 'stale',
        ]]));
        [$workspace, $account, $variant] = $this->trustedVariant('77');

        $result = $this->execute($workspace, $account->id, $variant->id, contextOverrides: [
            'mapped_product_values' => [
                'binding-global-text' => [
                    'external_field_key' => 'global_text',
                    'external_value' => '',
                    'clear_external_value' => true,
                    'external_frontend_input' => 'text',
                    'external_scope' => 'global',
                    'external_is_required' => false,
                ],
            ],
        ]);

        $this->assertSame(AdobeProductAppliedStateKnowledge::KnownNotApplied, $result->appliedStateKnowledge);
        $this->assertSame('stock_custom_attribute_clear_not_certified', $result->evidence->reasonCode);
        $this->assertSame(['GET'], $this->methods($transport));
    }

    #[Test]
    public function remote_magento_option_flags_without_clear_intent_do_not_block_stock_write(): void
    {
        $transport = $this->bindTransport(fn () => $this->productResult(77, 100.0, [
            ['attribute_code' => 'has_options', 'value' => '0'],
            ['attribute_code' => 'required_options', 'value' => '0'],
        ]));
        [$workspace, $account, $variant] = $this->trustedVariant('77');

        $result = $this->execute($workspace, $account->id, $variant->id, contextOverrides: [
            'mapped_product_values' => [
                'binding-has-options' => [
                    'external_field_key' => 'has_options',
                    'external_value' => '',
                    'clear_external_value' => true,
                    'external_frontend_input' => 'text',
                    'external_scope' => 'global',
                    'external_is_required' => false,
                ],
                'binding-required-options' => [
                    'external_field_key' => 'required_options',
                    'external_value' => '',
                    'clear_external_value' => true,
                    'external_frontend_input' => 'text',
                    'external_scope' => 'global',
                    'external_is_required' => false,
                ],
            ],
        ]);

        $this->assertNotSame('stock_custom_attribute_clear_not_certified', $result->evidence->reasonCode);
        $this->assertSame(AdobeProductAppliedStateKnowledge::KnownApplied, $result->appliedStateKnowledge);
        $this->assertSame('stock_state_already_matches', $result->evidence->reasonCode);
        $this->assertSame(['GET'], $this->methods($transport));
    }

    #[Test]
    public function uncertified_custom_attribute_clear_with_remote_stale_value_fails_before_put(): void
    {
        $transport = $this->bindTransport(fn () => $this->productResult(77, 100.0, [[
            'attribute_code' => 'custom_text',
            'value' => 'stale',
        ]]));
        [$workspace, $account, $variant] = $this->trustedVariant('77');

        $result = $this->execute($workspace, $account->id, $variant->id, contextOverrides: [
            'mapped_product_values' => [
                'binding-custom-text' => [
                    'external_field_key' => 'custom_text',
                    'external_value' => '',
                    'clear_external_value' => true,
                ],
            ],
        ]);

        $this->assertSame(AdobeProductAppliedStateKnowledge::KnownNotApplied, $result->appliedStateKnowledge);
        $this->assertSame('stock_custom_attribute_clear_not_certified', $result->evidence->reasonCode);
        $this->assertSame(0, $result->evidence->consequentialWriteAttempts);
        $this->assertSame(['GET'], $this->methods($transport));
    }

    #[Test]
    public function custom_attribute_clear_intent_is_satisfied_when_remote_attribute_is_already_empty(): void
    {
        $transport = $this->bindTransport(fn () => $this->productResult(77, 100.0));
        [$workspace, $account, $variant] = $this->trustedVariant('77');

        $result = $this->execute($workspace, $account->id, $variant->id, contextOverrides: [
            'mapped_product_values' => [
                'binding-custom-text' => [
                    'external_field_key' => 'custom_text',
                    'external_value' => '',
                    'clear_external_value' => true,
                ],
            ],
        ]);

        $this->assertSame(AdobeProductAppliedStateKnowledge::KnownApplied, $result->appliedStateKnowledge);
        $this->assertSame('stock_state_already_matches', $result->evidence->reasonCode);
        $this->assertSame(['GET'], $this->methods($transport));
    }

    #[Test]
    public function trusted_link_sku_mismatch_fails_closed_with_zero_http(): void
    {
        $transport = $this->bindTransport(fn () => throw new \RuntimeException('HTTP must not be called'));
        [$workspace, $account, $variant] = $this->trustedVariant('77', 'REMOTE-OLD-SKU');

        $result = $this->execute($workspace, $account->id, $variant->id);

        $this->assertSame(AdobeProductAppliedStateKnowledge::KnownNotApplied, $result->appliedStateKnowledge);
        $this->assertSame('trusted_link_sku_mismatch', $result->evidence->reasonCode);
        $this->assertSame(0, $transport->sendCount);
    }

    #[Test]
    public function closed_consequential_gate_performs_zero_http(): void
    {
        $transport = $this->bindTransport(fn () => throw new \RuntimeException('HTTP must not be called'));
        [$workspace, $account, $variant] = $this->trustedVariant('77');

        $result = $this->execute($workspace, $account->id, $variant->id, gateAllowed: false);

        $this->assertSame(AdobeProductAppliedStateKnowledge::KnownNotApplied, $result->appliedStateKnowledge);
        $this->assertSame('consequential_write_gate_closed', $result->evidence->reasonCode);
        $this->assertSame(0, $transport->sendCount);
    }

    #[Test]
    public function write_rejection_body_is_not_persisted_in_safe_command_evidence(): void
    {
        $transport = $this->bindTransport(function (ConnectorOutboundRequest $request): ConnectorHttpResult {
            if ($request->request->getMethod() === 'GET') {
                return $this->productResult(77, name: 'Stale Remote Name');
            }

            return new ConnectorHttpResult(403, [], json_encode([
                'message' => 'Authorization SECRET-REMOTE-BODY',
                'parameters' => ['resources' => 'Magento_Catalog::products'],
            ], JSON_THROW_ON_ERROR));
        });
        [$workspace, $account, $variant] = $this->trustedVariant('77');

        $result = $this->execute($workspace, $account->id, $variant->id);
        $encoded = json_encode($result->evidence, JSON_THROW_ON_ERROR);

        $this->assertSame(AdobeProductWriteAccessClassification::PermissionDenied, $result->evidence->writeAccessClassification);
        $this->assertStringNotContainsString('SECRET-REMOTE-BODY', $encoded);
        $this->assertStringNotContainsString('Authorization', $encoded);
        $this->assertSame(['GET', 'PUT'], $this->methods($transport));
    }

    private function bindTransport(\Closure $responder): RecordingConnectorHttpTransport
    {
        $transport = new RecordingConnectorHttpTransport($responder);
        $this->app->instance(ConnectorHttpTransport::class, $transport);

        return $transport;
    }

    private function productResult(
        int $entityId,
        float $price = 100.0,
        array $customAttributes = [],
        string $name = 'Test Product',
        int $status = 1,
    ): ConnectorHttpResult {
        return new ConnectorHttpResult(200, [], json_encode(
            AdobeProductCommandTestFixtures::remoteProductPayload([
                'id' => $entityId,
                'price' => $price,
                'name' => $name,
                'status' => $status,
                'custom_attributes' => $customAttributes,
            ]),
            JSON_THROW_ON_ERROR,
        ));
    }

    private function execute(
        Workspace $workspace,
        string $accountId,
        string $variantId,
        bool $gateAllowed = true,
        array $contextOverrides = [],
    ) {
        return app(AdobeProductSimpleCommandExecutor::class)->execute(
            new AdobeProductSimpleCommandInput(
                workspaceId: $workspace->id,
                connectorAccountId: $accountId,
                semanticResult: AdobeProductCommandTestFixtures::semanticResult(array_merge([
                    'variant_id' => $variantId,
                ], $contextOverrides)),
                adobeBaseCurrency: 'UAH',
                consequentialWriteGate: $this->gate($gateAllowed),
            ),
        );
    }

    /**
     * @return array{0: Workspace, 1: ConnectorAccount, 2: ProductVariant}
     */
    private function trustedVariant(string $discriminator, string $externalSku = 'SKU-TEST-1', bool $odooSourced = false): array
    {
        $workspace = $this->defaultWorkspace();
        $account = $this->createConnectorAccount($workspace);
        [$product, $variant] = $this->createProductVariant($workspace, odooSourced: $odooSourced);
        ExternalRecordLink::query()->create(
            $this->merchantConfirmedVariantLinkAttributes(
                $workspace,
                $account->id,
                $variant,
                $externalSku,
                $discriminator,
                $this->createWorkspaceActor($workspace),
            ),
        );

        return [$workspace, $account, $variant];
    }

    /**
     * @return array{0: Product, 1: ProductVariant}
     */
    private function createProductVariant(Workspace $workspace, bool $odooSourced = false): array
    {
        $dataSourceId = null;
        if ($odooSourced) {
            $dataSourceId = DataSource::factory()->forWorkspace($workspace)->odoo()->create()->id;
        }

        $product = Product::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'data_source_id' => $dataSourceId,
            'onec_guid' => (string) Str::uuid(),
            'sku' => 'SKU-'.Str::random(8),
            'name' => 'Product '.Str::random(4),
            'is_active' => true,
        ]);
        $variant = ProductVariant::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'product_id' => $product->id,
            'onec_guid' => (string) Str::uuid(),
            'sku' => 'SKU-TEST-1',
            'is_active' => true,
            'base_price_cache' => 100,
        ]);

        return [$product, $variant];
    }

    private function gate(bool $allowed): SyncLiveConsequentialWriteGate
    {
        return new class($allowed) implements SyncLiveConsequentialWriteGate
        {
            public function __construct(private readonly bool $allowed) {}

            public function permitsConsequentialWrite(): bool
            {
                return $this->allowed;
            }

            public function permitsProductExecution(): bool
            {
                return $this->allowed;
            }
        };
    }

    /**
     * @return list<string>
     */
    private function methods(RecordingConnectorHttpTransport $transport): array
    {
        return array_map(
            static fn (ConnectorOutboundRequest $request): string => $request->request->getMethod(),
            $transport->recordedRequests,
        );
    }
}
