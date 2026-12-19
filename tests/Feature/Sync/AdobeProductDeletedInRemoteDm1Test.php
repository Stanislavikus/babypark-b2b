<?php

namespace Tests\Feature\Sync;

use App\Enums\AttributeDataType;
use App\Enums\ExternalRecordLinkRemoteCatalogPresence;
use App\Enums\ExternalRecordLinkTrustOrigin;
use App\Enums\FieldObjectType;
use App\Enums\SyncConfigurationOperationalState;
use App\Enums\SyncDataDomain;
use App\Enums\SyncSemanticOperation;
use App\Models\Category;
use App\Models\ConnectorAccount;
use App\Models\ExternalRecordLink;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\SyncConfigurationProductSelection;
use App\Models\SyncRunItem;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Pricing\Resolution\PriceResolutionStatus;
use App\Services\Sync\AdobeProductClassificationReadService;
use App\Services\Sync\AdobeProductDeletedInRemoteAuthorizationService;
use App\Services\Sync\AdobeProductDeletedInRemoteMerchantService;
use App\Services\Sync\AdobeProductMagentoRemotePresenceVerificationService;
use App\Services\Sync\AdobeRemoteCatalogDeletedLinkCandidateVerifier;
use App\Services\Sync\CreateSyncConfigurationInput;
use App\Services\Sync\ProductChannelReadinessReadService;
use App\Services\Sync\SyncConfigurationService;
use App\Support\Connectors\AdobePaaS\Semantic\AdobeProductExportSemanticPlanner;
use App\Support\Connectors\Transport\ConnectorHttpResult;
use App\Support\Connectors\Transport\ConnectorHttpTransport;
use App\Support\Sync\Preview\MappedFieldValue;
use App\Support\Sync\Preview\ProductExecutionAggregate;
use App\Support\Sync\Preview\ProductExecutionImageInput;
use App\Support\Sync\Preview\ProductExecutionImageStructuralState;
use App\Support\Sync\Preview\ProductVariantExecutionSlice;
use App\Support\Sync\SyncExternalContext;
use App\Support\Workspace\WorkspacePermissions;
use Database\Seeders\ConnectorFoundationSeeder;
use Database\Seeders\WorkspaceRbacPermissionSeeder;
use Database\Seeders\WorkspaceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\CreatesConnectorAccountFixtures;
use Tests\Concerns\CreatesMerchantConfirmedExternalRecordLinks;
use Tests\Concerns\InteractsWithFieldMappingFixtures;
use Tests\Concerns\InteractsWithWorkspaceRbac;
use Tests\Support\Connectors\AdobePaaS\Command\AdobeProductCommandTestFixtures;
use Tests\Support\Connectors\RecordingConnectorHttpTransport;
use Tests\TestCase;

class AdobeProductDeletedInRemoteDm1Test extends TestCase
{
    use CreatesConnectorAccountFixtures;
    use CreatesMerchantConfirmedExternalRecordLinks;
    use InteractsWithFieldMappingFixtures;
    use InteractsWithWorkspaceRbac;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(WorkspaceSeeder::class);
        $this->seed(ConnectorFoundationSeeder::class);
        $this->seed(WorkspaceRbacPermissionSeeder::class);
    }

    #[Test]
    public function classification_marks_deleted_in_magento_blocker_when_link_is_marked_deleted(): void
    {
        [$workspace, $account, $product, $variant] = $this->linkedSimpleProduct();
        ExternalRecordLink::withoutWorkspaceScope()
            ->where('product_variant_id', $variant->id)
            ->update([
                'remote_catalog_presence' => ExternalRecordLinkRemoteCatalogPresence::DeletedInRemote,
            ]);

        $classification = app(AdobeProductClassificationReadService::class)->resolve($account, $product);

        $this->assertContains(
            AdobeProductClassificationReadService::REMOTE_PRESENCE_BLOCKER_DELETED_IN_MAGENTO,
            $classification->blockers,
        );
        $this->assertFalse($classification->hasTrustedRemoteSubject);
    }

    #[Test]
    public function classification_reports_partial_child_deletion_when_some_variant_links_remain_active(): void
    {
        $workspace = $this->defaultWorkspace();
        $account = $this->createConnectorAccount($workspace);
        $product = $this->product($workspace, $this->category($workspace, 'Cfg'));
        $variantA = $this->variant($product, 'CFG-A');
        $variantB = $this->variant($product, 'CFG-B');

        ExternalRecordLink::withoutWorkspaceScope()->create(
            $this->merchantConfirmedVariantLinkAttributes($workspace, $account->id, $variantA, 'CFG-A', '101'),
        );
        ExternalRecordLink::withoutWorkspaceScope()->create(array_merge(
            $this->merchantConfirmedVariantLinkAttributes($workspace, $account->id, $variantB, 'CFG-B', '102'),
            ['remote_catalog_presence' => ExternalRecordLinkRemoteCatalogPresence::DeletedInRemote],
        ));

        $classification = app(AdobeProductClassificationReadService::class)->resolve($account, $product);

        $this->assertContains(
            AdobeProductClassificationReadService::REMOTE_PRESENCE_BLOCKER_PARTIAL_CHILD_DELETION,
            $classification->blockers,
        );
    }

    #[Test]
    public function readiness_service_exposes_deleted_in_magento_badge_and_actions(): void
    {
        [$workspace, $account, $product, $variant] = $this->linkedSimpleProduct();
        ExternalRecordLink::withoutWorkspaceScope()
            ->where('product_variant_id', $variant->id)
            ->update([
                'remote_catalog_presence' => ExternalRecordLinkRemoteCatalogPresence::DeletedInRemote,
            ]);

        $this->attachProductToAdobeChannel($workspace, $account, $product);

        $rows = app(ProductChannelReadinessReadService::class)->rows($product->fresh());
        $magento = collect($rows)->firstWhere('platform', 'adobe_commerce');

        $this->assertNotNull($magento);
        $this->assertTrue($magento['deleted_in_magento']);
        $this->assertSame(__('product_channels.deleted_in_magento.badge'), $magento['status_label']);
        $this->assertContains('verify_deleted_in_magento', $magento['actions']);
    }

    #[Test]
    public function export_semantic_planner_blocks_when_classification_has_deleted_in_magento_blocker(): void
    {
        $aggregate = $this->minimalAggregate();
        $snapshot = [
            'field_mappings' => [
                ['field_binding_id' => 'binding-name', 'external_field_key' => 'name'],
                ['field_binding_id' => 'binding-sku', 'external_field_key' => 'sku'],
                ['field_binding_id' => 'binding-status', 'external_field_key' => 'status'],
            ],
            'adobe_product_classifications' => [[
                'product_id' => 'product-1',
                'external_category_ids' => ['5'],
                'provider_attribute_set_id' => 4,
                'blockers' => [AdobeProductClassificationReadService::REMOTE_PRESENCE_BLOCKER_DELETED_IN_MAGENTO],
                'advisories' => [],
            ]],
        ];

        $result = app(AdobeProductExportSemanticPlanner::class)->evaluate($aggregate, $snapshot);

        $this->assertTrue($result->hasBlockingFindings());
        $this->assertTrue($result->hasFindingCode('remote_catalog_deleted_in_magento'));
    }

    #[Test]
    public function verification_marks_deleted_on_trusted_404_and_leaves_presence_on_401(): void
    {
        [$workspace, $account, , , $link] = $this->linkedSimpleProduct(returnLink: true);
        $sku = 'SKU-DM1';

        $this->bindTransport(function () use ($sku): ConnectorHttpResult {
            static $calls = 0;
            $calls++;

            return $calls === 1
                ? new ConnectorHttpResult(
                    404,
                    [],
                    AdobeProductCommandTestFixtures::trustedMissing404Body($sku),
                )
                : new ConnectorHttpResult(401, [], '{"message":"unauthorized"}');
        });

        $service = app(AdobeProductMagentoRemotePresenceVerificationService::class);
        $first = $service->verifyLink($workspace->id, $account->id, $link->fresh());
        $link->refresh();

        $this->assertTrue($first->markedDeletedInRemote);
        $this->assertSame(
            ExternalRecordLinkRemoteCatalogPresence::DeletedInRemote,
            $link->remote_catalog_presence,
        );

        $second = $service->verifyLink($workspace->id, $account->id, $link->fresh());
        $link->refresh();

        $this->assertTrue($second->presenceUnchanged);
        $this->assertSame(
            ExternalRecordLinkRemoteCatalogPresence::DeletedInRemote,
            $link->remote_catalog_presence,
        );
    }

    #[Test]
    public function unlink_writes_sync_run_item_journal_entry(): void
    {
        [$workspace, $account, $product, $variant] = $this->linkedSimpleProduct();
        ExternalRecordLink::withoutWorkspaceScope()
            ->where('product_variant_id', $variant->id)
            ->update([
                'remote_catalog_presence' => ExternalRecordLinkRemoteCatalogPresence::DeletedInRemote,
            ]);

        $actor = User::factory()->create(['customer_id' => null]);
        $this->grantExactWorkspacePermissions($workspace, $actor, [
            WorkspacePermissions::RUN_SYNC_LIVE,
            WorkspacePermissions::MANAGE_WORKSPACE_ACCESS,
        ]);
        $this->attachProductToAdobeChannel($workspace, $account, $product);
        $this->bindTransport(fn (): ConnectorHttpResult => new ConnectorHttpResult(200, [], '{}'));

        $removed = app(AdobeProductDeletedInRemoteMerchantService::class)->unlink(
            $actor,
            $workspace,
            $account,
            $product,
        );

        $this->assertSame(1, $removed);
        $this->assertDatabaseMissing('external_record_links', ['product_variant_id' => $variant->id]);
        $this->assertDatabaseHas('sync_run_items', [
            'workspace_id' => $workspace->id,
            'product_id' => $product->id,
        ]);

        $item = SyncRunItem::withoutWorkspaceScope()
            ->where('product_id', $product->id)
            ->latest('id')
            ->first();

        $this->assertNotNull($item);
        $this->assertSame('unlink_deleted_in_remote_magento_link', $item->findings[0]['code'] ?? null);
    }

    #[Test]
    public function merchant_actions_reject_cross_workspace_actor(): void
    {
        [$workspace, $account] = $this->linkedSimpleProduct();
        $otherWorkspace = Workspace::query()->create([
            'name' => 'Other workspace DM1',
            'is_default' => false,
        ]);
        $actor = User::factory()->create(['customer_id' => null]);
        $this->grantExactWorkspacePermissions($otherWorkspace, $actor, [
            WorkspacePermissions::RUN_SYNC_LIVE,
            WorkspacePermissions::MANAGE_WORKSPACE_ACCESS,
        ]);

        $this->assertFalse(
            app(AdobeProductDeletedInRemoteAuthorizationService::class)->canExecute($actor, $workspace, $account->id),
        );
    }

    #[Test]
    public function candidate_verifier_constant_limits_post_publish_checks(): void
    {
        $this->assertSame(50, AdobeRemoteCatalogDeletedLinkCandidateVerifier::MAX_CANDIDATES_AFTER_PUBLISH);
    }

    #[Test]
    public function external_record_link_active_trusted_identity_excludes_deleted_in_remote(): void
    {
        $link = new ExternalRecordLink([
            'trust_origin' => ExternalRecordLinkTrustOrigin::PlatformCreated->value,
            'external_record_discriminator' => '42',
            'established_at' => now(),
            'remote_catalog_presence' => ExternalRecordLinkRemoteCatalogPresence::DeletedInRemote,
        ]);

        $this->assertTrue($link->hasTrustedIdentity());
        $this->assertTrue($link->isMarkedDeletedInRemote());
        $this->assertFalse($link->hasActiveTrustedIdentity());
    }

    /**
     * @return array{0: Workspace, 1: mixed, 2: Product, 3: ProductVariant}|array{0: Workspace, 1: mixed, 2: Product, 3: ProductVariant, 4: ExternalRecordLink}
     */
    private function linkedSimpleProduct(bool $returnLink = false): array
    {
        $workspace = $this->defaultWorkspace();
        $account = $this->createConnectorAccount($workspace);
        [$product, $variant] = $this->createProductVariant($workspace);

        $link = ExternalRecordLink::withoutWorkspaceScope()->create(
            $this->merchantConfirmedVariantLinkAttributes($workspace, $account->id, $variant, 'SKU-DM1', '77'),
        );

        if ($returnLink) {
            return [$workspace, $account, $product, $variant, $link];
        }

        return [$workspace, $account, $product, $variant];
    }

    /**
     * @return array{0: Product, 1: ProductVariant}
     */
    private function createProductVariant(Workspace $workspace): array
    {
        $product = Product::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'onec_guid' => (string) Str::uuid(),
            'sku' => 'SKU-'.Str::random(8),
            'name' => 'DM1 Product',
            'is_active' => true,
        ]);

        $variant = ProductVariant::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'product_id' => $product->id,
            'onec_guid' => (string) Str::uuid(),
            'sku' => 'SKU-DM1',
            'is_active' => true,
        ]);

        return [$product, $variant];
    }

    private function product(Workspace $workspace, ?Category $category = null): Product
    {
        return Product::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'onec_guid' => (string) Str::uuid(),
            'sku' => 'CLASSIFY-'.Str::random(8),
            'name' => 'Classification fixture',
            'category_id' => $category?->id,
            'is_active' => true,
        ]);
    }

    private function variant(Product $product, string $sku): ProductVariant
    {
        return ProductVariant::withoutWorkspaceScope()->create([
            'workspace_id' => $product->workspace_id,
            'product_id' => $product->id,
            'onec_guid' => (string) Str::uuid(),
            'sku' => $sku,
            'is_active' => true,
        ]);
    }

    private function category(Workspace $workspace, string $name): Category
    {
        return Category::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'name' => $name,
        ]);
    }

    private function attachProductToAdobeChannel(Workspace $workspace, ConnectorAccount $account, Product $product): void
    {
        $configuration = app(SyncConfigurationService::class)->create($account, new CreateSyncConfigurationInput(
            dataDomain: SyncDataDomain::Products,
            externalContext: SyncExternalContext::default(),
            enabledOperations: [SyncSemanticOperation::Export],
            operationalState: SyncConfigurationOperationalState::Enabled,
        ));
        SyncConfigurationProductSelection::withoutWorkspaceScope()->create([
            'id' => (string) Str::uuid(),
            'workspace_id' => $workspace->id,
            'sync_configuration_id' => $configuration->id,
            'product_id' => $product->id,
        ]);
    }

    private function bindTransport(callable $responder): RecordingConnectorHttpTransport
    {
        $transport = new RecordingConnectorHttpTransport($responder);
        $this->app->instance(ConnectorHttpTransport::class, $transport);

        return $transport;
    }

    private function minimalAggregate(): ProductExecutionAggregate
    {
        return new ProductExecutionAggregate(
            productId: 'product-1',
            productValues: [
                'binding-name' => new MappedFieldValue(
                    fieldBindingId: 'binding-name',
                    internalCode: 'name',
                    objectType: FieldObjectType::Product,
                    dataType: AttributeDataType::Text,
                    isRequired: false,
                    isMultiValue: false,
                    value: 'Simple Product',
                ),
                'binding-status' => new MappedFieldValue(
                    fieldBindingId: 'binding-status',
                    internalCode: 'status',
                    objectType: FieldObjectType::Product,
                    dataType: AttributeDataType::Boolean,
                    isRequired: true,
                    isMultiValue: false,
                    value: true,
                ),
            ],
            variants: [
                new ProductVariantExecutionSlice(
                    variantId: 'variant-1',
                    values: [
                        'binding-sku' => new MappedFieldValue(
                            fieldBindingId: 'binding-sku',
                            internalCode: 'sku',
                            objectType: FieldObjectType::ProductVariant,
                            dataType: AttributeDataType::Text,
                            isRequired: false,
                            isMultiValue: false,
                            value: 'SKU-1',
                        ),
                    ],
                    resolvedPrice: null,
                    priceResolutionStatus: PriceResolutionStatus::Resolved->value,
                ),
            ],
            sellableVariantCount: 1,
            imageInput: new ProductExecutionImageInput(ProductExecutionImageStructuralState::Valid, []),
        );
    }
}
