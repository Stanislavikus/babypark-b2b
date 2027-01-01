<?php

namespace Tests\Feature\Sync;

use App\Enums\AttributeDataType;
use App\Enums\AttributeScope;
use App\Enums\AttributeStatus;
use App\Enums\AttributeStorageType;
use App\Enums\ExternalRecordLinkTrustOrigin;
use App\Enums\FieldObjectType;
use App\Enums\SyncConfigurationOperationalState;
use App\Enums\SyncDataDomain;
use App\Enums\SyncSemanticOperation;
use App\Models\AdobeProductAttributeLineage;
use App\Models\AdobeProductAttributeOptionLineage;
use App\Models\AdobeProductAttributeSet;
use App\Models\AdobeProductAttributeSetMembership;
use App\Models\ConnectorAccount;
use App\Models\ExternalRecordLink;
use App\Models\FieldBinding;
use App\Models\FieldDefinition;
use App\Models\Product;
use App\Models\SyncConfiguration;
use App\Services\Connectors\AdobeRemoteCatalogProjectionService;
use App\Services\Connectors\ConnectorDiscoverySourceResolver;
use App\Services\Connectors\RemoteCatalogScanService;
use App\Services\Sync\FieldMappingMutationService;
use App\Support\Connectors\AdobePaaS\EntityTrust\AdobeConnectorAccountTargetSnapshotResolver;
use App\Support\Connectors\AdobePaaS\RemoteCatalog\AdobeRemoteCatalogBrandProjectionResolver;
use App\Support\Connectors\RemoteCatalog\RemoteCatalogItemCandidate;
use App\Support\Connectors\RemoteCatalog\RemoteCatalogItemCategoryCandidate;
use Database\Seeders\ConnectorFoundationSeeder;
use Database\Seeders\WorkspaceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\ConfiguresSyncSupportProfiles;
use Tests\Concerns\CreatesConnectorAccountFixtures;
use Tests\Concerns\InteractsWithFieldMappingFixtures;
use Tests\TestCase;

class RemoteCatalogProjectionV2Test extends TestCase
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
        $this->configureSyncSupportProfile([
            [SyncDataDomain::Products, SyncSemanticOperation::Import],
        ]);
    }

    #[Test]
    public function brand_mapping_with_attribute_set_scope_does_not_project(): void
    {
        $account = $this->createConnectorAccount();
        $configuration = SyncConfiguration::withoutWorkspaceScope()->create([
            'workspace_id' => $account->workspace_id,
            'connector_account_id' => $account->id,
            'data_domain' => SyncDataDomain::Products,
            'external_context' => [],
            'enabled_operations' => [SyncSemanticOperation::Import->value],
            'operational_state' => SyncConfigurationOperationalState::Enabled,
            'configuration_revision' => hash('sha256', 'brand-scope-'.Str::uuid()),
        ]);
        $definition = FieldDefinition::withoutWorkspaceScope()->create([
            'workspace_id' => $account->workspace_id,
            'code' => 'brand',
            'data_type' => AttributeDataType::Select,
            'scope' => AttributeScope::WorkspaceCustom,
            'localized_labels' => ['uk' => 'Бренд'],
            'description' => null,
            'validation_rules' => ['options' => [['code' => 'carrello', 'labels' => ['uk' => 'Carrello']]]],
            'is_localizable' => false,
            'is_multi_value' => false,
            'status' => AttributeStatus::Active,
        ]);
        $binding = FieldBinding::withoutWorkspaceScope()->create([
            'workspace_id' => $account->workspace_id,
            'field_definition_id' => $definition->id,
            'object_type' => FieldObjectType::Product,
            'storage_type' => AttributeStorageType::Dynamic,
            'storage_path' => null,
            'field_group' => 'characteristics',
            'is_required' => false,
            'is_filterable' => false,
            'is_sortable' => false,
            'visibility_settings' => ['admin' => true, 'b2b' => true, 'channels' => []],
            'sort_order' => 100,
            'status' => AttributeStatus::Active,
        ]);
        $set = $this->attributeSet($account, 10, 'Brand set');
        $this->attributeSetMembership($account, $set, 'scoped_brand_attr');
        $this->publishAuthoritativeSnapshot($account, ['scoped_brand_attr']);
        app(FieldMappingMutationService::class)->confirm(
            $account,
            $configuration->id,
            $binding->id,
            'scoped_brand_attr',
            $set->id,
        );

        $resolver = app(AdobeRemoteCatalogBrandProjectionResolver::class);
        $this->assertNull($resolver->resolve($account));
    }

    #[Test]
    public function provider_manufacturer_evidence_projects_without_claiming_canonical_brand(): void
    {
        $account = $this->createConnectorAccount();
        $resolver = app(AdobeRemoteCatalogBrandProjectionResolver::class);

        $this->assertNull($resolver->resolve($account));

        $source = app(ConnectorDiscoverySourceResolver::class)->resolve($account);
        $lineage = AdobeProductAttributeLineage::withoutWorkspaceScope()->create([
            'workspace_id' => $account->workspace_id,
            'connector_account_id' => $account->id,
            'connector_schema_source_id' => $source->id,
            'provider_attribute_id' => 83,
            'last_external_field_key' => 'manufacturer',
            'first_seen_at' => now(),
            'last_seen_at' => now(),
            'missing_since' => null,
        ]);
        AdobeProductAttributeOptionLineage::withoutWorkspaceScope()->create([
            'workspace_id' => $account->workspace_id,
            'connector_account_id' => $account->id,
            'connector_schema_source_id' => $source->id,
            'adobe_product_attribute_lineage_id' => $lineage->id,
            'provider_option_id' => '991',
            'default_label' => 'Carrello',
            'labels_by_store' => [],
            'first_seen_at' => now(),
            'last_seen_at' => now(),
            'missing_since' => null,
        ]);

        $context = $resolver->resolve($account);
        $this->assertNotNull($context);
        $this->assertSame('manufacturer', $context->fieldKey);
        $this->assertSame([
            'field_key' => 'manufacturer',
            'value' => '991',
            'label' => 'Carrello',
        ], $context->project(['manufacturer' => '991']));

    }

    #[Test]
    public function platform_created_product_is_projected_as_linked(): void
    {
        $account = $this->createConnectorAccount();
        $product = Product::withoutWorkspaceScope()->create([
            'workspace_id' => $account->workspace_id,
            'onec_guid' => (string) Str::uuid(),
            'sku' => 'LOCAL-PLATFORM-701',
            'name' => 'Local platform-created product',
            'is_active' => true,
        ]);

        ExternalRecordLink::withoutWorkspaceScope()->create([
            'workspace_id' => $account->workspace_id,
            'connector_account_id' => $account->id,
            'product_id' => $product->id,
            'external_identifier' => 'REMOTE-PLATFORM-701',
            'trust_origin' => ExternalRecordLinkTrustOrigin::PlatformCreated->value,
            'external_record_discriminator' => '701',
            'established_by_workspace_user_id' => null,
            'established_at' => now(),
        ]);

        $scans = app(RemoteCatalogScanService::class);
        $scan = $scans->begin(
            $account,
            SyncDataDomain::Products,
            app(AdobeConnectorAccountTargetSnapshotResolver::class)->resolve($account)->toEnvelopeArray(),
            1,
        );
        $scans->append($scan, [
            new RemoteCatalogItemCandidate(
                remoteIdentifier: '701',
                sku: 'REMOTE-PLATFORM-701',
                name: 'Remote platform-created product',
                remoteType: 'simple',
                remoteStatus: '1',
                externalAttributeSetId: 10,
            ),
        ]);
        $scans->publish($scan);

        $projection = app(AdobeRemoteCatalogProjectionService::class);
        $summary = $projection->summary($account);
        $item = $projection->itemsQuery($account)->firstOrFail();

        $this->assertSame(1, $summary->linkedCount);
        $this->assertSame(0, $summary->remoteOnlyCount);
        $this->assertTrue((bool) $item->is_linked);
        $this->assertSame((int) $product->id, (int) $item->linked_product_id);
        $this->assertSame(1, $projection->filterItemsByLinkStatus($projection->itemsQuery($account), $account, 'linked')->count());
        $this->assertSame(0, $projection->remoteOnlyItemsQuery($account)->count());
    }

    #[Test]
    public function merchant_projection_returns_attribute_set_label_and_normalized_categories(): void
    {
        $account = $this->createConnectorAccount();
        $source = app(ConnectorDiscoverySourceResolver::class)->resolve($account);

        AdobeProductAttributeSet::withoutWorkspaceScope()->create([
            'workspace_id' => $account->workspace_id,
            'connector_account_id' => $account->id,
            'connector_schema_source_id' => $source->id,
            'provider_attribute_set_id' => 10,
            'name' => 'Attribute Set - Strollers',
            'first_seen_at' => now(),
            'last_seen_at' => now(),
            'missing_since' => null,
        ]);

        $scans = app(RemoteCatalogScanService::class);
        $scan = $scans->begin(
            $account,
            SyncDataDomain::Products,
            app(AdobeConnectorAccountTargetSnapshotResolver::class)->resolve($account)->toEnvelopeArray(),
            1,
        );
        $scans->append($scan, [
            new RemoteCatalogItemCandidate(
                remoteIdentifier: '501',
                sku: 'REMOTE-501',
                name: 'Remote stroller',
                remoteType: 'simple',
                remoteStatus: '1',
                externalAttributeSetId: 10,
                thumbnailLocator: '/r/e/remote.jpg',
                categories: [
                    new RemoteCatalogItemCategoryCandidate('6', 'BabyPark > Strollers', 1),
                    new RemoteCatalogItemCategoryCandidate('8', 'BabyPark > Sale', 2),
                ],
            ),
        ]);
        $scans->publish($scan);

        $item = app(AdobeRemoteCatalogProjectionService::class)
            ->itemsQuery($account)
            ->firstOrFail();

        $this->assertSame(10, $item->external_attribute_set_id);
        $this->assertSame('Attribute Set - Strollers', $item->attribute_set_name);
        $this->assertSame('/r/e/remote.jpg', $item->thumbnail_locator);
        $this->assertSame(
            ['BabyPark > Strollers', 'BabyPark > Sale'],
            $item->categories->pluck('category_path')->all(),
        );
        $this->assertSame(['6', '8'], $item->categories->pluck('external_category_id')->all());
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

    private function attributeSetMembership(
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
            'missing_since' => null,
        ]);

        AdobeProductAttributeSetMembership::withoutWorkspaceScope()->create([
            'workspace_id' => $account->workspace_id,
            'connector_account_id' => $account->id,
            'connector_schema_source_id' => $source->id,
            'adobe_product_attribute_set_id' => $set->id,
            'adobe_product_attribute_lineage_id' => $lineage->id,
            'first_seen_at' => now(),
            'last_seen_at' => now(),
            'missing_since' => null,
        ]);
    }
}
