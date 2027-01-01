<?php

namespace Tests\Feature\Sync;

use App\Enums\AdobeProductCategoryAssignmentState;
use App\Enums\SyncConfigurationOperationalState;
use App\Enums\SyncDataDomain;
use App\Enums\SyncRunStatus;
use App\Enums\SyncSemanticOperation;
use App\Enums\UserRole;
use App\Filament\Pages\Sync\ManageAdobeProductsChannel;
use App\Models\AdobeProductCategoryAssignment;
use App\Models\ConnectorAccount;
use App\Models\ExternalRecordLink;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\SyncConfiguration;
use App\Models\SyncRunItem;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Sync\AdobeProductRepublishResult;
use App\Services\Sync\AdobeProductRepublishService;
use App\Services\Sync\CreateSyncConfigurationInput;
use App\Services\Sync\ProductChannelSelectionService;
use App\Services\Sync\SyncConfigurationService;
use App\Support\Connectors\Transport\ConnectorHttpResult;
use App\Support\Connectors\Transport\ConnectorHttpTransport;
use App\Support\Connectors\Transport\ConnectorOutboundRequest;
use App\Support\Sync\SyncExternalContext;
use App\Support\Workspace\WorkspacePermissions;
use Database\Seeders\ConnectorFoundationSeeder;
use Database\Seeders\WorkspaceRbacPermissionSeeder;
use Database\Seeders\WorkspaceSeeder;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\ConfiguresSyncSupportProfiles;
use Tests\Concerns\CreatesConnectorAccountFixtures;
use Tests\Concerns\CreatesMerchantConfirmedExternalRecordLinks;
use Tests\Concerns\InteractsWithWorkspaceRbac;
use Tests\Support\Connectors\AdobePaaS\Command\AdobeProductCommandTestFixtures;
use Tests\Support\Connectors\RecordingConnectorHttpTransport;
use Tests\TestCase;

final class AdobeProductRepublishTest extends TestCase
{
    use ConfiguresSyncSupportProfiles;
    use CreatesConnectorAccountFixtures;
    use CreatesMerchantConfirmedExternalRecordLinks;
    use InteractsWithWorkspaceRbac;
    use RefreshDatabase;

    private Workspace $workspace;

    private ConnectorAccount $account;

    private SyncConfiguration $configuration;

    private User $staff;

    /** @var array<string, int> SKU => entity_id currently in Magento */
    private array $magento = [];

    private int $forcedStatus = 0;

    private RecordingConnectorHttpTransport $transport;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(WorkspaceSeeder::class);
        $this->seed(ConnectorFoundationSeeder::class);
        $this->seed(WorkspaceRbacPermissionSeeder::class);
        $this->configureAdobeProductsExportSyncSupportProfile([
            [SyncDataDomain::Products, SyncSemanticOperation::Export],
        ]);

        $this->workspace = $this->defaultWorkspace();
        $this->account = $this->createConnectorAccount($this->workspace);
        $this->configuration = app(SyncConfigurationService::class)->create($this->account, new CreateSyncConfigurationInput(
            dataDomain: SyncDataDomain::Products,
            externalContext: SyncExternalContext::default(),
            enabledOperations: [SyncSemanticOperation::Export],
            operationalState: SyncConfigurationOperationalState::Enabled,
        ));
        $this->staff = $this->createStaffUser(UserRole::Admin);
        $this->grantExactWorkspacePermissions($this->workspace, $this->staff, [
            WorkspacePermissions::VIEW_CONNECTOR_ACCOUNTS,
            WorkspacePermissions::MANAGE_SYNC_CONFIGURATIONS,
            WorkspacePermissions::RUN_SYNC_LIVE,
            WorkspacePermissions::MANAGE_WORKSPACE_ACCESS,
        ]);
        $this->transport = $this->fakeMagento();
    }

    #[Test]
    public function a_deleted_product_is_released_with_its_categories_and_an_audit_record(): void
    {
        [$product, $link] = $this->linkedProduct('GONE-1', '77');
        $assignment = AdobeProductCategoryAssignment::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'connector_account_id' => $this->account->id,
            'external_record_link_id' => $link->id,
            'external_category_id' => '12',
            'state' => AdobeProductCategoryAssignmentState::cases()[0],
            'anchor_entity_id' => '77',
            'attempt_dispatched_at' => now(),
        ]);
        $assignmentRow = $assignment->fresh()->getAttributes();

        $result = $this->prepare($product);

        $this->assertSame([(int) $product->id], $result->prepared);
        $this->assertSame([], $result->refused);
        $this->assertSame(0, ExternalRecordLink::withoutWorkspaceScope()->count());
        $this->assertSame(0, AdobeProductCategoryAssignment::withoutWorkspaceScope()->count());

        $item = SyncRunItem::withoutWorkspaceScope()->with('run')->sole();
        $this->assertSame('not_applied', $item->outcome);
        $this->assertSame(SyncRunStatus::Completed, $item->run->status);
        $this->assertSame($this->staff->id, $item->run->initiated_by_user_id);
        $this->assertSame(AdobeProductRepublishService::OPERATION, $item->findings[0]['code']);
        $this->assertSame('GONE-1', $item->findings[0]['subject']);
        $this->assertSame([$assignmentRow], json_decode($item->findings[0]['context']['released_categories'], true));
        $released = json_decode($item->findings[0]['context']['released_link'], true);
        $this->assertSame($link->id, $released['id']);
        $this->assertSame('77', $released['external_record_discriminator']);

        $this->assertOnlyReads();
    }

    #[Test]
    public function a_product_that_is_still_in_magento_is_left_alone(): void
    {
        [$product] = $this->linkedProduct('HERE-1', '77');
        $this->magento = ['HERE-1' => 77];

        $result = $this->prepare($product);

        $this->assertSame([(int) $product->id], $result->stillInMagento);
        $this->assertUnchanged();
    }

    #[Test]
    public function a_renamed_sku_is_not_a_deletion(): void
    {
        [$product] = $this->linkedProduct('OLD-SKU', '77');
        $this->magento = ['NEW-SKU' => 77];

        $this->assertSame([(int) $product->id => 'sku_changed_in_magento'], $this->prepare($product)->refused);
        $this->assertUnchanged();
    }

    #[Test]
    public function another_magento_product_on_the_same_sku_is_never_taken_over(): void
    {
        [$product] = $this->linkedProduct('TAKEN-1', '77');
        $this->magento = ['TAKEN-1' => 88];

        $this->assertSame([(int) $product->id => 'sku_taken_by_other_product'], $this->prepare($product)->refused);
        $this->assertUnchanged();
    }

    #[Test]
    public function an_unclear_magento_answer_changes_nothing(): void
    {
        [$product] = $this->linkedProduct('DOWN-1', '77');
        $this->forcedStatus = 503;

        $this->assertSame([(int) $product->id => 'magento_unavailable'], $this->prepare($product)->refused);
        $this->assertUnchanged();
    }

    #[Test]
    public function only_missing_variants_are_released(): void
    {
        [$product, $kept] = $this->linkedProduct('CHILD-1', '77');
        $second = $this->variant($product, 'CHILD-2');
        $gone = $this->link($second, 'CHILD-2', '78');
        $this->magento = ['CHILD-1' => 77];

        $this->assertSame([(int) $product->id], $this->prepare($product)->prepared);
        $this->assertNotNull(ExternalRecordLink::withoutWorkspaceScope()->find($kept->id));
        $this->assertNull(ExternalRecordLink::withoutWorkspaceScope()->find($gone->id));
    }

    #[Test]
    public function the_action_needs_the_remote_delete_permission(): void
    {
        [$product] = $this->linkedProduct('GONE-1', '77');
        $this->staff = $this->createStaffUser(UserRole::Admin);
        $this->grantExactWorkspacePermissions($this->workspace, $this->staff, [WorkspacePermissions::RUN_SYNC_LIVE]);

        try {
            $this->prepare($product);
            $this->fail('Expected an authorization error.');
        } catch (AuthorizationException) {
            $this->assertUnchanged();
            $this->assertSame(0, $this->transport->sendCount);
        }
    }

    #[Test]
    public function the_merchant_prepares_selected_products_from_the_channel_page(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        [$gone] = $this->linkedProduct('GONE-1', '77');
        [$here] = $this->linkedProduct('HERE-1', '90');
        $this->magento = ['HERE-1' => 90];
        app(ProductChannelSelectionService::class)->add(
            $this->staff,
            $this->workspace,
            $this->configuration->id,
            [$gone->id, $here->id],
        );

        Livewire::actingAs($this->staff)
            ->test(ManageAdobeProductsChannel::class, ['account' => $this->account->id])
            ->callTableBulkAction('prepareRepublishBulk', [$gone, $here])
            ->assertHasNoErrors()
            ->assertNotified(__('product_channels.workbench.republish.done', ['count' => 1]));

        $this->assertSame(['HERE-1'], ExternalRecordLink::withoutWorkspaceScope()->pluck('external_identifier')->all());
    }

    private function prepare(Product $product): AdobeProductRepublishResult
    {
        return app(AdobeProductRepublishService::class)->prepare(
            $this->staff,
            $this->workspace,
            $this->account,
            [(int) $product->id],
        );
    }

    private function assertUnchanged(): void
    {
        $this->assertSame(1, ExternalRecordLink::withoutWorkspaceScope()->count());
        $this->assertSame(0, SyncRunItem::withoutWorkspaceScope()->count());
        $this->assertOnlyReads();
    }

    private function assertOnlyReads(): void
    {
        foreach ($this->transport->recordedRequests as $recorded) {
            $this->assertSame('GET', $recorded->request->getMethod());
        }
    }

    /** @return array{0: Product, 1: ExternalRecordLink} */
    private function linkedProduct(string $sku, string $entityId): array
    {
        $product = Product::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'onec_guid' => (string) Str::uuid(),
            'sku' => 'P-'.$sku,
            'name' => 'Product '.$sku,
            'is_active' => true,
        ]);

        return [$product, $this->link($this->variant($product, $sku), $sku, $entityId)];
    }

    private function variant(Product $product, string $sku): ProductVariant
    {
        return ProductVariant::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'product_id' => $product->id,
            'onec_guid' => (string) Str::uuid(),
            'sku' => $sku,
            'is_active' => true,
            'base_price_cache' => 100,
        ]);
    }

    private function link(ProductVariant $variant, string $sku, string $entityId): ExternalRecordLink
    {
        return ExternalRecordLink::withoutWorkspaceScope()->create(
            $this->merchantConfirmedVariantLinkAttributes($this->workspace, $this->account->id, $variant, $sku, $entityId),
        );
    }

    private function fakeMagento(): RecordingConnectorHttpTransport
    {
        $transport = new RecordingConnectorHttpTransport(function (ConnectorOutboundRequest $outbound): ConnectorHttpResult {
            if ($this->forcedStatus !== 0) {
                return new ConnectorHttpResult($this->forcedStatus, [], '{}');
            }

            $uri = $outbound->request->getUri();
            parse_str($uri->getQuery(), $query);

            if (isset($query['searchCriteria'])) {
                $entityId = (int) $query['searchCriteria']['filterGroups'][1]['filters'][0]['value'];
                $sku = array_search($entityId, $this->magento, true);
                $items = $sku === false ? [] : [[
                    'id' => $entityId,
                    'sku' => $sku,
                    'name' => 'Renamed',
                    'attribute_set_id' => 4,
                    'type_id' => 'simple',
                    'status' => 1,
                    'updated_at' => '2026-12-22 10:00:00',
                    'extension_attributes' => ['category_links' => []],
                    'media_gallery_entries' => [],
                    'custom_attributes' => [],
                ]];

                return $this->magentoReply(200, ['items' => $items, 'search_criteria' => [], 'total_count' => count($items)]);
            }

            $sku = rawurldecode(basename($uri->getPath()));

            return isset($this->magento[$sku])
                ? $this->magentoReply(200, AdobeProductCommandTestFixtures::remoteProductPayload([
                    'sku' => $sku,
                    'id' => $this->magento[$sku],
                ]))
                : new ConnectorHttpResult(404, [], AdobeProductCommandTestFixtures::trustedMissing404Body($sku));
        });
        $this->app->instance(ConnectorHttpTransport::class, $transport);

        return $transport;
    }

    /** @param  array<string, mixed>  $body */
    private function magentoReply(int $status, array $body): ConnectorHttpResult
    {
        return new ConnectorHttpResult($status, [], json_encode($body, JSON_THROW_ON_ERROR));
    }
}
