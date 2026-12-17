<?php

namespace Tests\Feature\Sync;

use App\Enums\SyncConfigurationOperationalState;
use App\Enums\SyncDataDomain;
use App\Enums\SyncSemanticOperation;
use App\Enums\UserRole;
use App\Filament\Pages\Sync\ManageSyncFieldOptionMappings;
use App\Models\AdobeProductAttributeSet;
use App\Models\ConnectorAccount;
use App\Models\FieldDefinition;
use App\Models\FieldMapping;
use App\Models\FieldOptionMapping;
use App\Models\SyncConfiguration;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Connectors\ConnectorDiscoverySourceResolver;
use App\Services\Sync\CreateSyncConfigurationInput;
use App\Services\Sync\FieldOptionMappingAuthorizationService;
use App\Services\Sync\SyncConfigurationService;
use App\Support\Connectors\AdobePaaS\AdobeAttributeMetadata;
use App\Support\Connectors\AdobePaaS\AdobeFieldOptionMappingOptionContext;
use App\Support\Connectors\AdobePaaS\AdobePaaSRequestContextFactory;
use App\Support\Connectors\AdobePaaS\AdobeProductExportExecutionMetadata;
use App\Support\Connectors\AdobePaaS\AdobeProductExportMetadataReader;
use App\Support\Connectors\AdobePaaS\AdobeProductExportMetadataRequestFactory;
use App\Support\Connectors\Transport\ConnectorHttpResult;
use App\Support\Connectors\Transport\ConnectorOutboundRequest;
use App\Support\Sync\ConnectorExecutionConfiguration;
use App\Support\Sync\Exceptions\FieldMappingValidationException;
use App\Support\Sync\FieldOptionMappingPresentation\FieldOptionMappingSafeMessagePresenter;
use App\Support\Sync\FieldOptionMappingReadModel\FieldOptionMappingRowState;
use App\Support\Sync\SyncExternalContext;
use App\Support\Workspace\WorkspacePermissions;
use Database\Seeders\ConnectorFoundationSeeder;
use Database\Seeders\WorkspaceRbacPermissionSeeder;
use Database\Seeders\WorkspaceSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use ReflectionMethod;
use Tests\Concerns\ConfiguresSyncSupportProfiles;
use Tests\Concerns\CreatesConnectorAccountFixtures;
use Tests\Concerns\InteractsWithFieldMappingFixtures;
use Tests\Concerns\InteractsWithWorkspaceRbac;
use Tests\Support\Connectors\RecordingConnectorHttpTransport;
use Tests\TestCase;

final class SetScopedFieldOptionMappingA2Amend1Test extends TestCase
{
    use ConfiguresSyncSupportProfiles;
    use CreatesConnectorAccountFixtures;
    use InteractsWithFieldMappingFixtures;
    use InteractsWithWorkspaceRbac;
    use RefreshDatabase;

    private Workspace $workspace;

    private User $actor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(WorkspaceSeeder::class);
        $this->seed(ConnectorFoundationSeeder::class);
        $this->seed(WorkspaceRbacPermissionSeeder::class);
        $this->seedFieldDefinitions();
        $this->configureAdobePaaSSyncSupportProfile([[SyncDataDomain::Products, SyncSemanticOperation::Export]]);

        $this->workspace = $this->defaultWorkspace();
        $this->actor = $this->createStaffUser(UserRole::Admin);
        $this->grantExactWorkspacePermissions($this->workspace, $this->actor, [
            WorkspacePermissions::VIEW_SYNC_MAPPINGS,
            WorkspacePermissions::MANAGE_SYNC_MAPPINGS,
        ]);

        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    #[Test]
    public function read_model_shows_mapped_status_when_persisted_option_exists_only_in_attribute_set_metadata(): void
    {
        [$account, $configuration, $mapping] = $this->dualSetScopedFixture();

        FieldOptionMapping::withoutWorkspaceScope()->create([
            'workspace_id' => $account->workspace_id,
            'field_mapping_id' => $mapping->id,
            'internal_option_key' => 'pink',
            'external_option_value' => '198',
        ]);

        $readModel = app(FieldOptionMappingAuthorizationService::class)->projectReadModel(
            $this->actor,
            $account->workspace_id,
            $account->id,
            $configuration->id,
            $mapping->id,
        );

        $row = collect($readModel->normalRows)->firstWhere('internalOptionKey', 'pink');
        $this->assertNotNull($row);
        $this->assertSame(FieldOptionMappingRowState::MAPPED, $row->semanticState);
        $this->assertSame('Blue', $row->externalLabel);
        $this->assertSame(__('sync_option_mappings.status.mapped'), __("sync_option_mappings.status.{$row->semanticState}"));
    }

    #[Test]
    public function read_model_degrades_to_verification_failed_when_set_metadata_cannot_be_loaded(): void
    {
        [$account, $configuration, $mapping] = $this->dualSetScopedFixture();

        FieldOptionMapping::withoutWorkspaceScope()->create([
            'workspace_id' => $account->workspace_id,
            'field_mapping_id' => $mapping->id,
            'internal_option_key' => 'pink',
            'external_option_value' => '198',
        ]);

        $this->bindFailingMetadataReader();

        $component = Livewire::actingAs($this->actor)
            ->test(ManageSyncFieldOptionMappings::class, $this->optionPageParameters($account, $configuration, $mapping));

        $displayRows = $component->get('displayRows');
        $row = collect($displayRows)->firstWhere('internal_option_key', 'pink');

        $this->assertNotNull($row);
        $this->assertSame(FieldOptionMappingRowState::EXTERNAL_VALUE_VERIFICATION_FAILED, $row['semantic_state']);
        $this->assertSame(__('sync_option_mappings.status.external_value_verification_failed'), $row['status_label']);
    }

    #[Test]
    public function change_mapping_fill_form_keeps_current_external_option_when_label_matches_another_choice(): void
    {
        [$account, $configuration, $mapping] = $this->dualSetScopedFixture();
        $this->setColorPinkCatalogLabel('Blue');

        FieldOptionMapping::withoutWorkspaceScope()->create([
            'workspace_id' => $account->workspace_id,
            'field_mapping_id' => $mapping->id,
            'internal_option_key' => 'pink',
            'external_option_value' => '197',
        ]);

        Livewire::actingAs($this->actor)
            ->test(ManageSyncFieldOptionMappings::class, $this->optionPageParameters($account, $configuration, $mapping))
            ->mountAction('changeMapping', [
                'internalOptionKey' => 'pink',
                'externalOptionValue' => '197',
            ])
            ->assertActionDataSet(['external_option_value' => '197']);
    }

    #[Test]
    public function dialog_interactions_reuse_cached_adobe_metadata_until_refresh_invalidates_it(): void
    {
        [$account, $configuration, $mapping] = $this->dualSetScopedFixture();
        $transportCalls = 0;
        $this->bindCountingMetadataBySet([
            20 => $this->metadataForSet(20, 'Carseats', [
                'c_carseats_color' => new AdobeAttributeMetadata(
                    attributeId: 100,
                    code: 'c_carseats_color',
                    frontendInput: 'select',
                    scope: 'global',
                    options: ['197' => 'Pink', '198' => 'Blue'],
                ),
            ]),
        ], $transportCalls);

        $component = Livewire::actingAs($this->actor)
            ->test(ManageSyncFieldOptionMappings::class, $this->optionPageParameters($account, $configuration, $mapping))
            ->mountAction('changeMapping', [
                'internalOptionKey' => 'pink',
                'externalOptionValue' => '',
            ]);

        $instance = $component->instance();
        $searchMethod = new ReflectionMethod(ManageSyncFieldOptionMappings::class, 'searchExternalOptionChoices');
        $searchMethod->setAccessible(true);
        $searchMethod->invoke($instance, 'P');
        $searchMethod->invoke($instance, 'Pi');
        $searchMethod->invoke($instance, 'Pin');

        $firstOpenCalls = $transportCalls;
        $this->assertLessThanOrEqual(3, $firstOpenCalls);
        $this->assertGreaterThan(0, $firstOpenCalls);

        app(AdobeFieldOptionMappingOptionContext::class)->invalidateCachedCatalogsForAccount(
            $account->workspace_id,
            $account->id,
        );

        Livewire::actingAs($this->actor)
            ->test(ManageSyncFieldOptionMappings::class, $this->optionPageParameters($account, $configuration, $mapping))
            ->mountAction('changeMapping', [
                'internalOptionKey' => 'pink',
                'externalOptionValue' => '',
            ]);

        $this->assertGreaterThan($firstOpenCalls, $transportCalls);
    }

    #[Test]
    public function invalid_external_option_notification_hides_numeric_internal_id_on_uk_and_ru(): void
    {
        $exception = FieldMappingValidationException::invalidExternalOptionValue(
            '9173',
            'c_carseats_color',
            presentationValue: 'Rose',
            attributeSetName: 'Carseats',
        );

        $presenter = app(FieldOptionMappingSafeMessagePresenter::class);

        app()->setLocale('uk');
        $ukMessage = $presenter->present($exception);
        $this->assertSafeInvalidExternalOptionMessage($ukMessage, 'Rose');

        app()->setLocale('ru');
        $ruMessage = $presenter->present($exception);
        $this->assertSafeInvalidExternalOptionMessage($ruMessage, 'Rose');
    }

    private function assertSafeInvalidExternalOptionMessage(string $message, string $presentationValue): void
    {
        $this->assertStringContainsString($presentationValue, $message);
        $this->assertStringContainsString('Carseats', $message);
        $this->assertStringContainsString('c_carseats_color', $message);
        $this->assertStringNotContainsString('9173', $message);
        $this->assertStringNotContainsString('FieldMappingValidationException', $message);
        $this->assertStringNotContainsString('SQLSTATE', $message);
    }

    /**
     * @return array{0: ConnectorAccount, 1: SyncConfiguration, 2: FieldMapping}
     */
    private function dualSetScopedFixture(): array
    {
        $account = $this->createConnectorAccount($this->workspace);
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

        $this->publishAuthoritativeSnapshotWithOptions($account, [
            'c_carseats_color' => [
                ['value' => '197', 'label' => 'Pink'],
                ['value' => '299', 'label' => 'Only In Strollers'],
            ],
        ]);

        $binding = $this->productVariantBinding('color');
        $mapping = FieldMapping::withoutWorkspaceScope()->create([
            'workspace_id' => $account->workspace_id,
            'sync_configuration_id' => $configuration->id,
            'field_binding_id' => $binding->id,
            'external_field_key' => 'c_carseats_color',
            'adobe_product_attribute_set_id' => $set->id,
        ]);

        $this->bindMetadataBySet([
            10 => $this->metadataForSet(10, 'Furniture', [
                'c_furniture_color' => new AdobeAttributeMetadata(
                    attributeId: 90,
                    code: 'c_furniture_color',
                    frontendInput: 'select',
                    scope: 'global',
                    options: ['301' => 'Walnut'],
                ),
            ]),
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

        return [$account, $configuration, $mapping];
    }

    private function bindFailingMetadataReader(): void
    {
        $reader = new AdobeProductExportMetadataReader(
            app(AdobePaaSRequestContextFactory::class),
            app(AdobeProductExportMetadataRequestFactory::class),
            new RecordingConnectorHttpTransport(static function (): ConnectorHttpResult {
                return new ConnectorHttpResult(503, [], '{"message":"unavailable"}');
            }),
        );

        $this->app->instance(AdobeProductExportMetadataReader::class, $reader);
        $this->app->forgetInstance(AdobeFieldOptionMappingOptionContext::class);
        $this->app->forgetInstance(FieldOptionMappingAuthorizationService::class);
    }

    /**
     * @param  array<int, AdobeProductExportExecutionMetadata>  $metadataBySetId
     */
    private function bindCountingMetadataBySet(array $metadataBySetId, int &$transportCalls): void
    {
        $reader = new AdobeProductExportMetadataReader(
            app(AdobePaaSRequestContextFactory::class),
            app(AdobeProductExportMetadataRequestFactory::class),
            new RecordingConnectorHttpTransport(function (ConnectorOutboundRequest $request) use ($metadataBySetId, &$transportCalls): ConnectorHttpResult {
                $transportCalls++;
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
        $this->app->forgetInstance(FieldOptionMappingAuthorizationService::class);
    }

    /**
     * @param  array<int, AdobeProductExportExecutionMetadata>  $metadataBySetId
     */
    private function bindMetadataBySet(array $metadataBySetId): void
    {
        $unused = 0;
        $this->bindCountingMetadataBySet($metadataBySetId, $unused);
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

    private function setColorPinkCatalogLabel(string $label): void
    {
        $definition = FieldDefinition::withoutWorkspaceScope()->where('code', 'color')->firstOrFail();
        $rules = $definition->validation_rules ?? [];
        $options = $rules['options'] ?? [];

        foreach ($options as $index => $option) {
            if (($option['code'] ?? null) === 'pink') {
                $options[$index]['labels']['uk'] = $label;
            }
        }

        $rules['options'] = $options;
        $definition->forceFill(['validation_rules' => $rules])->save();
    }

    /**
     * @return array<string, string>
     */
    private function optionPageParameters(
        ConnectorAccount $account,
        SyncConfiguration $configuration,
        FieldMapping $mapping,
    ): array {
        return [
            'account' => $account->id,
            'configuration' => $configuration->id,
            'mapping' => $mapping->id,
        ];
    }
}
