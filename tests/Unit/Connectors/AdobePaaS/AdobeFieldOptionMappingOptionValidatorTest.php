<?php

namespace Tests\Unit\Connectors\AdobePaaS;

use App\Enums\SyncConfigurationOperationalState;
use App\Enums\SyncDataDomain;
use App\Enums\SyncSemanticOperation;
use App\Models\AdobeProductAttributeSet;
use App\Models\ConnectorAccount;
use App\Models\FieldMapping;
use App\Models\SyncConfiguration;
use App\Services\Connectors\ConnectorDiscoverySourceResolver;
use App\Services\Sync\CreateSyncConfigurationInput;
use App\Services\Sync\SyncConfigurationService;
use App\Support\Connectors\AdobePaaS\AdobeAttributeMetadata;
use App\Support\Connectors\AdobePaaS\AdobeFieldOptionMappingOptionContext;
use App\Support\Connectors\AdobePaaS\AdobeFieldOptionMappingOptionValidator;
use App\Support\Connectors\AdobePaaS\AdobePaaSRequestContextFactory;
use App\Support\Connectors\AdobePaaS\AdobeProductExportExecutionMetadata;
use App\Support\Connectors\AdobePaaS\AdobeProductExportMetadataReader;
use App\Support\Connectors\AdobePaaS\AdobeProductExportMetadataRequestFactory;
use App\Support\Connectors\Transport\ConnectorHttpResult;
use App\Support\Connectors\Transport\ConnectorOutboundRequest;
use App\Support\Sync\ConnectorExecutionConfiguration;
use App\Support\Sync\Exceptions\FieldMappingValidationException;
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

final class AdobeFieldOptionMappingOptionValidatorTest extends TestCase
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
        $this->seedFieldDefinitions();
        $this->configureAdobePaaSSyncSupportProfile([[SyncDataDomain::Products, SyncSemanticOperation::Export]]);
    }

    #[Test]
    public function set_scoped_validator_uses_mapping_attribute_set_instead_of_sync_configuration_set(): void
    {
        [$account, $configuration, $mapping] = $this->setScopedColorMappingFixture(
            configurationAttributeSetId: 10,
            mappingProviderAttributeSetId: 20,
            mappingSetName: 'Carseats',
        );

        $this->bindMetadataBySet([
            10 => $this->metadataForSet(10, 'Furniture', []),
            20 => $this->metadataForSet(20, 'Carseats', [
                'c_carseats_color' => new AdobeAttributeMetadata(
                    attributeId: 100,
                    code: 'c_carseats_color',
                    frontendInput: 'select',
                    scope: 'global',
                    options: ['197' => 'Pink', '198' => 'Blue'],
                ),
            ]),
        ]);

        $validator = app(AdobeFieldOptionMappingOptionValidator::class);

        $validator->validate($account, $mapping, 'pink', '197');

        try {
            $validator->validate($account, $mapping, 'pink', '299');
            $this->fail('Expected invalid external option value.');
        } catch (FieldMappingValidationException $exception) {
            $this->assertTrue($exception->hasInvalidExternalOptionContext());
        }
    }

    /**
     * @return array{0: ConnectorAccount, 1: SyncConfiguration, 2: FieldMapping}
     */
    private function setScopedColorMappingFixture(
        int $configurationAttributeSetId,
        int $mappingProviderAttributeSetId,
        string $mappingSetName,
    ): array {
        $account = $this->createConnectorAccount();
        $configuration = app(SyncConfigurationService::class)->create($account, new CreateSyncConfigurationInput(
            dataDomain: SyncDataDomain::Products,
            externalContext: SyncExternalContext::default(),
            enabledOperations: [SyncSemanticOperation::Export],
            operationalState: SyncConfigurationOperationalState::Enabled,
        ));
        app(SyncConfigurationService::class)->updateConnectorExecutionConfiguration(
            $account,
            $configuration->id,
            ConnectorExecutionConfiguration::fromPayload(['attribute_set_id' => $configurationAttributeSetId]),
        );
        $source = app(ConnectorDiscoverySourceResolver::class)->resolve($account);
        $set = AdobeProductAttributeSet::withoutWorkspaceScope()->create([
            'workspace_id' => $account->workspace_id,
            'connector_account_id' => $account->id,
            'connector_schema_source_id' => $source->id,
            'provider_attribute_set_id' => $mappingProviderAttributeSetId,
            'name' => $mappingSetName,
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

        return [$account, $configuration, $mapping];
    }

    /**
     * @param  array<int, AdobeProductExportExecutionMetadata>  $metadataBySetId
     */
    private function bindMetadataBySet(array $metadataBySetId): void
    {
        $reader = new AdobeProductExportMetadataReader(
            app(AdobePaaSRequestContextFactory::class),
            app(AdobeProductExportMetadataRequestFactory::class),
            new RecordingConnectorHttpTransport(function (ConnectorOutboundRequest $request) use ($metadataBySetId): ConnectorHttpResult {
                $uri = (string) $request->request->getUri();

                if (str_contains($uri, '/attribute-sets/sets/list')) {
                    $items = [];

                    foreach ($metadataBySetId as $metadata) {
                        foreach ($metadata->attributeSets as $attributeSet) {
                            $items[] = $attributeSet;
                        }
                    }

                    return new ConnectorHttpResult(200, [], json_encode(['items' => $items], JSON_THROW_ON_ERROR));
                }

                foreach ($metadataBySetId as $setId => $metadata) {
                    if (! str_contains($uri, "/attribute-sets/{$setId}/attributes")) {
                        continue;
                    }

                    $payload = [];

                    foreach ($metadata->attributes as $code => $attribute) {
                        $options = [];

                        foreach ($attribute->options as $value => $label) {
                            $options[] = ['value' => $value, 'label' => $label];
                        }

                        $payload[] = [
                            'attribute_id' => $attribute->attributeId,
                            'attribute_code' => $code,
                            'frontend_input' => $attribute->frontendInput,
                            'scope' => $attribute->scope,
                            'options' => $options,
                        ];
                    }

                    return new ConnectorHttpResult(200, [], json_encode($payload, JSON_THROW_ON_ERROR));
                }

                return new ConnectorHttpResult(404, [], '{}');
            }),
        );

        $this->app->instance(AdobeProductExportMetadataReader::class, $reader);
        $this->app->forgetInstance(AdobeFieldOptionMappingOptionContext::class);
        $this->app->forgetInstance(AdobeFieldOptionMappingOptionValidator::class);
    }

    /**
     * @param  array<string, AdobeAttributeMetadata>  $attributes
     */
    private function metadataForSet(int $setId, string $name, array $attributes): AdobeProductExportExecutionMetadata
    {
        return new AdobeProductExportExecutionMetadata(
            selectedAttributeSetId: $setId,
            attributeSets: [['attribute_set_id' => $setId, 'attribute_set_name' => $name]],
            attributes: $attributes,
        );
    }
}
