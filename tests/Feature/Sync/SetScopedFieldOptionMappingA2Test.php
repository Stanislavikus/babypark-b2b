<?php

namespace Tests\Feature\Sync;

use App\Enums\SyncConfigurationOperationalState;
use App\Enums\SyncDataDomain;
use App\Enums\SyncSemanticOperation;
use App\Enums\UserRole;
use App\Filament\Pages\Sync\ManageSyncFieldOptionMappings;
use App\Models\AdobeProductAttributeSet;
use App\Models\ConnectorAccount;
use App\Models\ConnectorSchemaSnapshotField;
use App\Models\FieldDefinition;
use App\Models\FieldMapping;
use App\Models\SyncConfiguration;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Connectors\ConnectorDiscoverySourceResolver;
use App\Services\Sync\CreateSyncConfigurationInput;
use App\Services\Sync\FieldOptionMappingAuthorizationService;
use App\Services\Sync\FieldOptionMappingEligibilityResolver;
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
use App\Support\Sync\FieldOptionMappingPresentation\FieldOptionMappingSafeMessagePresenter;
use App\Support\Sync\SyncExternalContext;
use App\Support\Workspace\WorkspacePermissions;
use Database\Seeders\ConnectorFoundationSeeder;
use Database\Seeders\WorkspaceRbacPermissionSeeder;
use Database\Seeders\WorkspaceSeeder;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use ReflectionMethod;
use Tests\Concerns\ConfiguresSyncSupportProfiles;
use Tests\Concerns\CreatesBrandFixtures;
use Tests\Concerns\CreatesConnectorAccountFixtures;
use Tests\Concerns\InteractsWithFieldMappingFixtures;
use Tests\Concerns\InteractsWithWorkspaceRbac;
use Tests\Support\Connectors\RecordingConnectorHttpTransport;
use Tests\TestCase;

final class SetScopedFieldOptionMappingA2Test extends TestCase
{
    use ConfiguresSyncSupportProfiles;
    use CreatesBrandFixtures;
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
    public function adobe_search_choice_candidates_all_pass_set_scoped_validator(): void
    {
        [$account, $configuration, $mapping] = $this->dualSetScopedFixture();
        $validator = app(AdobeFieldOptionMappingOptionValidator::class);

        $choices = app(FieldOptionMappingAuthorizationService::class)->searchExternalOptionChoices(
            $this->actor,
            $account->workspace_id,
            $account->id,
            $configuration->id,
            $mapping->id,
        );

        $this->assertNotEmpty($choices);

        foreach (array_keys($choices) as $externalOptionValue) {
            $validator->validate($account, $mapping, 'pink', $externalOptionValue);
        }
    }

    #[Test]
    public function change_mapping_action_exposes_initial_external_options_without_search_text(): void
    {
        [$account, $configuration, $mapping] = $this->dualSetScopedFixture();

        $component = Livewire::actingAs($this->actor)
            ->test(ManageSyncFieldOptionMappings::class, $this->optionPageParameters($account, $configuration, $mapping))
            ->mountAction('changeMapping', [
                'internalOptionKey' => 'pink',
                'externalOptionValue' => '',
            ]);

        $options = $this->mountedActionSelectOptionKeys($component, 'external_option_value');

        $this->assertNotEmpty($options);
    }

    #[Test]
    public function change_mapping_action_refreshes_initial_options_after_cache_invalidation(): void
    {
        [$account, $configuration, $mapping] = $this->dualSetScopedFixture();

        $firstComponent = Livewire::actingAs($this->actor)
            ->test(ManageSyncFieldOptionMappings::class, $this->optionPageParameters($account, $configuration, $mapping))
            ->mountAction('changeMapping', [
                'internalOptionKey' => 'pink',
                'externalOptionValue' => '',
            ]);

        $firstOptions = $this->mountedActionSelectOptionKeys($firstComponent, 'external_option_value');
        $this->assertNotContains('199', $firstOptions);

        app(AdobeFieldOptionMappingOptionContext::class)->invalidateCachedCatalogsForAccount(
            $account->workspace_id,
            $account->id,
        );
        Cache::flush();

        $this->bindMetadataBySet([
            20 => $this->metadataForSet(20, 'Carseats', [
                'c_carseats_color' => new AdobeAttributeMetadata(
                    attributeId: 100,
                    code: 'c_carseats_color',
                    frontendInput: 'select',
                    scope: 'global',
                    options: ['197' => 'Pink', '198' => 'Blue', '199' => 'Teal'],
                ),
            ]),
        ]);
        $this->app->forgetInstance(FieldOptionMappingAuthorizationService::class);

        $directChoices = app(FieldOptionMappingAuthorizationService::class)->searchExternalOptionChoices(
            $this->actor,
            (string) $account->workspace_id,
            (string) $account->id,
            (string) $configuration->id,
            (string) $mapping->id,
        );
        $this->assertArrayHasKey('199', $directChoices, (string) json_encode($directChoices));

        $secondComponent = Livewire::actingAs($this->actor)
            ->test(ManageSyncFieldOptionMappings::class, $this->optionPageParameters($account, $configuration, $mapping))
            ->mountAction('changeMapping', [
                'internalOptionKey' => 'pink',
                'externalOptionValue' => '',
            ]);

        $initialChoicesMethod = new ReflectionMethod(ManageSyncFieldOptionMappings::class, 'initialExternalOptionChoices');
        $initialChoicesMethod->setAccessible(true);
        $secondChoices = $initialChoicesMethod->invoke($secondComponent->instance());
        $this->assertArrayHasKey('199', $secondChoices);
    }

    /**
     * @return list<string|int>
     */
    private function mountedActionSelectOptionKeys(Testable $component, string $fieldName): array
    {
        $component->assertSchemaComponentExists($fieldName);

        $schemaName = $component->instance()->getMountedActionSchemaName();
        $select = $component->instance()->{$schemaName}->getFlatComponents(withHidden: true)[$fieldName] ?? null;

        $this->assertInstanceOf(Select::class, $select);

        return array_keys($select->getOptions());
    }

    #[Test]
    public function invalid_external_option_notification_contains_value_and_set_without_internal_ids(): void
    {
        app()->setLocale('uk');

        $presenter = app(FieldOptionMappingSafeMessagePresenter::class);
        $message = $presenter->present(
            FieldMappingValidationException::invalidExternalOptionValue(
                '197',
                'c_carseats_color',
                presentationValue: 'Pink',
                attributeSetName: 'Carseats',
            ),
        );

        $this->assertStringContainsString('Pink', $message);
        $this->assertStringContainsString('Carseats', $message);
        $this->assertStringContainsString('c_carseats_color', $message);
        $this->assertStringNotContainsString('197', $message);
        $this->assertStringNotContainsString('SQLSTATE', $message);
    }

    #[Test]
    public function label_match_prefills_external_option_when_internal_label_matches_magento_label_case_insensitively(): void
    {
        [$account, $configuration, $mapping] = $this->dualSetScopedFixture();
        $this->setColorPinkCatalogLabel('Pink');

        Livewire::actingAs($this->actor)
            ->test(ManageSyncFieldOptionMappings::class, $this->optionPageParameters($account, $configuration, $mapping))
            ->mountAction('changeMapping', [
                'internalOptionKey' => 'pink',
                'externalOptionValue' => '',
            ])
            ->assertActionDataSet(['external_option_value' => '197']);
    }

    #[Test]
    public function brands_are_mapped_to_a_magento_list_by_identity_after_confirmation(): void
    {
        [$account, $configuration, $mapping] = $this->dualSetScopedFixture();
        $mapping->forceFill(['field_binding_id' => $this->productBinding('brand')->id])->save();
        $pink = $this->brandFixture($this->workspace, 'PINK');
        $other = $this->brandFixture($this->workspace, 'Medivon');

        Livewire::actingAs($this->actor)
            ->test(ManageSyncFieldOptionMappings::class, $this->optionPageParameters($account, $configuration, $mapping))
            ->assertSee('PINK')
            ->assertSee('Medivon')
            ->mountAction('confirmExactMatches')
            ->assertActionDataSet(['internal_option_keys' => [$pink->id]])
            ->callMountedAction()
            ->assertHasNoActionErrors()
            ->assertNotified(__('sync_option_mappings.exact.done', ['count' => 1]));

        $this->assertSame(
            [(string) $pink->id => '197'],
            $mapping->optionMappings()->pluck('external_option_value', 'internal_option_key')->all(),
        );

        $this->expectException(FieldMappingValidationException::class);
        app(FieldOptionMappingAuthorizationService::class)->confirm(
            $this->actor,
            $account->workspace_id,
            $account->id,
            $configuration->id,
            $mapping->id,
            $other->name,
            '198',
        );
    }

    #[Test]
    public function brand_options_added_in_magento_after_discovery_can_be_mapped(): void
    {
        [$account, $configuration, $mapping] = $this->dualSetScopedFixture();
        $mapping->forceFill(['field_binding_id' => $this->productBinding('brand')->id])->save();
        $this->brandFixture($this->workspace, 'Pink');
        ConnectorSchemaSnapshotField::withoutWorkspaceScope()
            ->where('external_field_key', 'c_carseats_color')
            ->firstOrFail()
            ->forceFill(['normalized_payload' => (object) ['options' => []]])
            ->save();

        Livewire::actingAs($this->actor)
            ->test(ManageSyncFieldOptionMappings::class, $this->optionPageParameters($account, $configuration, $mapping))
            ->assertSuccessful()
            ->assertSet('externalChoicesResolvable', true)
            ->assertSee('Pink');
    }

    #[Test]
    public function brand_mapped_to_a_field_without_options_has_no_option_page(): void
    {
        [, , $mapping] = $this->dualSetScopedFixture();
        $mapping->forceFill([
            'field_binding_id' => $this->productBinding('brand')->id,
            'external_field_key' => 'brand_text',
        ])->save();

        $this->assertFalse(app(FieldOptionMappingEligibilityResolver::class)->isEligibleMapping($mapping->fresh()));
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
        $this->app->forgetInstance(FieldOptionMappingAuthorizationService::class);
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

    /**
     * @return array<string, string>
     */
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
