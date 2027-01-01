<?php

namespace Tests\Unit\Connectors\AdobePaaS;

use App\Enums\SyncConfigurationOperationalState;
use App\Enums\SyncDataDomain;
use App\Enums\SyncSemanticOperation;
use App\Models\AdobeProductAttributeSet;
use App\Models\ConnectorAccount;
use App\Models\FieldMapping;
use App\Models\Workspace;
use App\Services\Connectors\ConnectorDiscoverySourceResolver;
use App\Services\Sync\CreateSyncConfigurationInput;
use App\Services\Sync\SyncConfigurationService;
use App\Support\Connectors\AdobePaaS\AdobeFieldOptionMappingOptionContext;
use App\Support\Connectors\AdobePaaS\AdobePaaSRequestContextFactory;
use App\Support\Connectors\AdobePaaS\AdobeProductExportMetadataReader;
use App\Support\Connectors\AdobePaaS\AdobeProductExportMetadataRequestFactory;
use App\Support\Connectors\Transport\ConnectorHttpResult;
use App\Support\Connectors\Transport\ConnectorOutboundRequest;
use App\Support\Sync\ConnectorExecutionConfiguration;
use App\Support\Sync\SyncExternalContext;
use Database\Seeders\ConnectorFoundationSeeder;
use Database\Seeders\WorkspaceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\ConfiguresSyncSupportProfiles;
use Tests\Concerns\CreatesConnectorAccountFixtures;
use Tests\Concerns\InteractsWithFieldMappingFixtures;
use Tests\Support\Connectors\RecordingConnectorHttpTransport;
use Tests\TestCase;

final class AdobeFieldOptionMappingOptionContextTest extends TestCase
{
    use ConfiguresSyncSupportProfiles;
    use CreatesConnectorAccountFixtures;
    use InteractsWithFieldMappingFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(WorkspaceSeeder::class);
        $this->seed(ConnectorFoundationSeeder::class);
        $this->configureAdobePaaSSyncSupportProfile([[SyncDataDomain::Products, SyncSemanticOperation::Export]]);
        $this->seedFieldDefinitions();
    }

    #[Test]
    public function enriched_attribute_options_from_dedicated_endpoint_are_visible_to_search_and_validation(): void
    {
        [$account, $mapping] = $this->setScopedColorMapping();
        $requestCount = 0;

        $reader = new AdobeProductExportMetadataReader(
            app(AdobePaaSRequestContextFactory::class),
            app(AdobeProductExportMetadataRequestFactory::class),
            new RecordingConnectorHttpTransport(function (ConnectorOutboundRequest $request) use (&$requestCount): ConnectorHttpResult {
                $requestCount++;
                $uri = (string) $request->request->getUri();

                if (str_contains($uri, '/attribute-sets/sets/list')) {
                    return new ConnectorHttpResult(200, [], json_encode([
                        'items' => [['attribute_set_id' => 20, 'attribute_set_name' => 'Carseats']],
                    ], JSON_THROW_ON_ERROR));
                }

                if (str_contains($uri, '/attribute-sets/20/attributes')) {
                    return new ConnectorHttpResult(200, [], json_encode([
                        [
                            'attribute_id' => 100,
                            'attribute_code' => 'c_carseats_color',
                            'frontend_input' => 'select',
                            'scope' => 'global',
                            'options' => [],
                        ],
                    ], JSON_THROW_ON_ERROR));
                }

                if (str_contains($uri, '/attributes/c_carseats_color/options')) {
                    return new ConnectorHttpResult(200, [], json_encode([
                        ['value' => '198', 'label' => 'Blue'],
                    ], JSON_THROW_ON_ERROR));
                }

                return new ConnectorHttpResult(404, [], '{}');
            }),
        );

        $context = new AdobeFieldOptionMappingOptionContext($reader);
        $metadata = $context->metadataForMapping($account, $mapping);
        $choices = $context->searchChoices($metadata, 'c_carseats_color');

        $this->assertArrayHasKey('198', $choices);
        $this->assertSame('Blue', $choices['198']);

        $context->assertExternalOptionAllowed($metadata, 'c_carseats_color', '198');

        $afterFirstRead = $requestCount;
        $context->metadataForMapping($account, $mapping);
        $this->assertSame(
            $afterFirstRead,
            $requestCount,
            'Metadata read should be cached within the same request lifecycle.',
        );
    }

    /**
     * @return array{0: ConnectorAccount, 1: FieldMapping}
     */
    private function setScopedColorMapping(): array
    {
        $workspace = Workspace::query()->firstOrFail();
        $account = $this->createConnectorAccount($workspace);
        $configuration = app(SyncConfigurationService::class)->create($account, new CreateSyncConfigurationInput(
            dataDomain: SyncDataDomain::Products,
            externalContext: SyncExternalContext::default(),
            enabledOperations: [SyncSemanticOperation::Export],
            operationalState: SyncConfigurationOperationalState::Enabled,
        ));
        app(SyncConfigurationService::class)->updateConnectorExecutionConfiguration(
            $account,
            $configuration->id,
            ConnectorExecutionConfiguration::fromPayload(['attribute_set_id' => 10]),
        );

        $source = app(ConnectorDiscoverySourceResolver::class)->resolve($account);
        $set = AdobeProductAttributeSet::withoutWorkspaceScope()->create([
            'workspace_id' => $account->workspace_id,
            'connector_account_id' => $account->id,
            'connector_schema_source_id' => $source->id,
            'provider_attribute_set_id' => 20,
            'name' => 'Carseats',
            'first_seen_at' => now(),
            'last_seen_at' => now(),
        ]);

        $binding = $this->productVariantBinding('color');
        $mapping = FieldMapping::withoutWorkspaceScope()->create([
            'workspace_id' => $account->workspace_id,
            'sync_configuration_id' => $configuration->id,
            'field_binding_id' => $binding->id,
            'external_field_key' => 'c_carseats_color',
            'adobe_product_attribute_set_id' => $set->id,
        ]);

        return [$account, $mapping];
    }
}
