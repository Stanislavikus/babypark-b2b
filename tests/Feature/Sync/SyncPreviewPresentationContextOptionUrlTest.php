<?php

namespace Tests\Feature\Sync;

use App\Enums\SyncConfigurationOperationalState;
use App\Enums\SyncDataDomain;
use App\Enums\SyncSemanticOperation;
use App\Filament\Pages\Sync\ManageSyncFieldMappings;
use App\Models\AdobeProductAttributeLineage;
use App\Models\AdobeProductAttributeSet;
use App\Models\AdobeProductAttributeSetMembership;
use App\Models\ConnectorAccount;
use App\Models\FieldBinding;
use App\Models\SyncConfiguration;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Connectors\ConnectorDiscoverySourceResolver;
use App\Services\Sync\FieldMappingMutationService;
use App\Support\Sync\Preview\Presentation\SyncPreviewPresentationContext;
use Database\Seeders\ConnectorFoundationSeeder;
use Database\Seeders\WorkspaceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\ConfiguresSyncSupportProfiles;
use Tests\Concerns\CreatesConnectorAccountFixtures;
use Tests\Concerns\InteractsWithFieldMappingFixtures;
use Tests\TestCase;

class SyncPreviewPresentationContextOptionUrlTest extends TestCase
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
        $this->configureAdobeProductsExportSyncSupportProfile([
            [SyncDataDomain::Products, SyncSemanticOperation::Export],
        ]);
    }

    #[Test]
    public function option_mapping_url_for_single_row_points_to_option_mappings_page(): void
    {
        $workspace = $this->defaultWorkspace();
        $account = $this->createConnectorAccount();
        $configuration = $this->createProductsExportConfiguration($account->id);
        $set = $this->attributeSet($account, 10, 'Strollers');
        $this->membership($account, $set, 'c_strollers_color');
        $this->publishAuthoritativeSnapshot($account, ['c_strollers_color']);
        $binding = $this->productVariantBinding('color');
        app(FieldMappingMutationService::class)->confirm(
            $account,
            $configuration->id,
            $binding->id,
            'c_strollers_color',
            $set->id,
        );

        $context = $this->presentationContext($workspace, $account, $configuration, $binding);
        $url = $context->optionMappingUrl($binding->id);

        $this->assertNotNull($url);
        $this->assertStringContainsString('/options', $url);
        $this->assertStringNotContainsString('search=', $url);
    }

    #[Test]
    public function option_mapping_url_for_two_scoped_rows_uses_attributes_search(): void
    {
        $workspace = $this->defaultWorkspace();
        $account = $this->createConnectorAccount();
        $configuration = $this->createProductsExportConfiguration($account->id);
        $setA = $this->attributeSet($account, 10, 'Strollers');
        $setB = $this->attributeSet($account, 4, 'Default');
        $this->membership($account, $setA, 'c_strollers_color');
        $this->membership($account, $setB, 'c_default_color');
        $this->publishAuthoritativeSnapshot($account, ['c_strollers_color', 'c_default_color']);
        $binding = $this->productVariantBinding('color');
        $service = app(FieldMappingMutationService::class);
        $service->confirm($account, $configuration->id, $binding->id, 'c_strollers_color', $setA->id);
        $service->confirm($account, $configuration->id, $binding->id, 'c_default_color', $setB->id);

        $context = $this->presentationContext($workspace, $account, $configuration, $binding);
        $url = $context->optionMappingUrl($binding->id);

        $this->assertNotNull($url);
        $this->assertStringContainsString('search=', $url);
        $expected = ManageSyncFieldMappings::getUrl([
            'account' => $account->id,
            'configuration' => $configuration->id,
            'search' => $binding->fieldDefinition?->localizedLabel() ?? '',
        ]);
        $this->assertSame($expected, $url);
    }

    private function presentationContext(
        Workspace $workspace,
        ConnectorAccount $account,
        SyncConfiguration $configuration,
        FieldBinding $binding,
    ): SyncPreviewPresentationContext {
        $user = User::factory()->create();

        return new SyncPreviewPresentationContext(
            actor: $user,
            workspace: $workspace,
            accountId: $account->id,
            configuration: $configuration,
            configurationSnapshot: [],
            bindingsById: [$binding->id => $binding->loadMissing('fieldDefinition')],
            historicalMappingsByBindingId: [],
            currentMappingsByBindingId: [],
            variantsById: [],
            canManageSetup: true,
            canViewMappings: true,
            canManageMappings: true,
            historicalAttributeSetId: null,
            currentAttributeSetId: null,
        );
    }

    private function createProductsExportConfiguration(string $accountId): SyncConfiguration
    {
        return SyncConfiguration::withoutWorkspaceScope()->create([
            'workspace_id' => $this->defaultWorkspace()->id,
            'connector_account_id' => $accountId,
            'data_domain' => SyncDataDomain::Products,
            'external_context' => [],
            'enabled_operations' => [SyncSemanticOperation::Export->value],
            'operational_state' => SyncConfigurationOperationalState::Enabled,
            'configuration_revision' => 'seed-channel-revision',
        ]);
    }

    private function attributeSet(ConnectorAccount $account, int $providerId, string $name): AdobeProductAttributeSet
    {
        $source = app(ConnectorDiscoverySourceResolver::class)->resolve($account);

        return AdobeProductAttributeSet::withoutWorkspaceScope()->create([
            'workspace_id' => $account->workspace_id,
            'connector_account_id' => $account->id,
            'connector_schema_source_id' => $source->id,
            'provider_attribute_set_id' => $providerId,
            'name' => $name,
            'first_seen_at' => now(),
            'last_seen_at' => now(),
        ]);
    }

    private function membership(
        ConnectorAccount $account,
        AdobeProductAttributeSet $set,
        string $externalKey,
    ): void {
        $source = app(ConnectorDiscoverySourceResolver::class)->resolve($account);
        $lineage = AdobeProductAttributeLineage::withoutWorkspaceScope()->create([
            'workspace_id' => $account->workspace_id,
            'connector_account_id' => $account->id,
            'connector_schema_source_id' => $source->id,
            'provider_attribute_id' => abs(crc32($externalKey)),
            'last_external_field_key' => $externalKey,
            'first_seen_at' => now(),
            'last_seen_at' => now(),
        ]);

        AdobeProductAttributeSetMembership::withoutWorkspaceScope()->create([
            'workspace_id' => $account->workspace_id,
            'connector_account_id' => $account->id,
            'connector_schema_source_id' => $source->id,
            'adobe_product_attribute_lineage_id' => $lineage->id,
            'adobe_product_attribute_set_id' => $set->id,
            'first_seen_at' => now(),
            'last_seen_at' => now(),
        ]);
    }
}
