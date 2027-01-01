<?php

namespace Tests\Feature\Sync;

use App\Enums\ExternalRecordLinkRemoteCatalogPresence;
use App\Enums\SyncLiveOutcome;
use App\Models\Customer;
use App\Models\ExternalRecordLink;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Sync\AdobeProductRemoteDeleteAuthorizationService;
use App\Services\Sync\AdobeProductRemoteDeletePreviewService;
use App\Support\Connectors\AdobePaaS\Command\AdobeProductRemoteDeleteExecutor;
use App\Support\Connectors\AdobePaaS\Command\AdobeProductRemoteDeleteSubject;
use App\Support\Connectors\AdobePaaS\Command\AdobeProductRemoteDeleteSubjectResolver;
use App\Support\Connectors\Transport\ConnectorHttpResult;
use App\Support\Connectors\Transport\ConnectorHttpTransport;
use App\Support\Workspace\WorkspacePermissions;
use Database\Seeders\ConnectorFoundationSeeder;
use Database\Seeders\WorkspaceRbacPermissionSeeder;
use Database\Seeders\WorkspaceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\CreatesConnectorAccountFixtures;
use Tests\Concerns\CreatesMerchantConfirmedExternalRecordLinks;
use Tests\Concerns\InteractsWithWorkspaceRbac;
use Tests\Support\Connectors\AdobePaaS\Command\AdobeProductCommandTestFixtures;
use Tests\Support\Connectors\RecordingConnectorHttpTransport;
use Tests\TestCase;

class AdobeProductRemoteDeleteTest extends TestCase
{
    use CreatesConnectorAccountFixtures;
    use CreatesMerchantConfirmedExternalRecordLinks;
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
    public function delete_succeeds_when_preflight_get_matches_then_delete_and_reconciliation_missing(): void
    {
        [$workspace, $account, $link, $subject] = $this->linkedSimpleSubject();
        $sku = $subject->sku;
        $calls = 0;

        $transport = $this->bindTransport(function () use (&$calls, $sku): ConnectorHttpResult {
            $calls++;

            return match ($calls) {
                1 => new ConnectorHttpResult(200, [], json_encode(
                    AdobeProductCommandTestFixtures::remoteProductPayload(['sku' => $sku, 'id' => 77]),
                    JSON_THROW_ON_ERROR,
                )),
                2 => new ConnectorHttpResult(200, [], '{}'),
                default => new ConnectorHttpResult(
                    404,
                    [],
                    AdobeProductCommandTestFixtures::trustedMissing404Body($sku),
                ),
            };
        });

        $result = $this->app->make(AdobeProductRemoteDeleteExecutor::class)->execute(
            $workspace->id,
            $account->id,
            $subject,
            $sku,
        );

        $this->assertSame(SyncLiveOutcome::Synchronized, $result->outcome);
        $this->assertSame(3, $transport->sendCount);
        $this->assertSame('DELETE', $transport->recordedRequests[1]->request->getMethod());
        $link->refresh();
        $this->assertSame(
            ExternalRecordLinkRemoteCatalogPresence::DeletedInRemote,
            $link->remote_catalog_presence,
        );
    }

    #[Test]
    public function entity_id_mismatch_skips_delete(): void
    {
        [, $account, , $subject] = $this->linkedSimpleSubject(entityId: '77');
        $sku = $subject->sku;

        $transport = $this->bindTransport(fn (): ConnectorHttpResult => new ConnectorHttpResult(
            200,
            [],
            json_encode(
                AdobeProductCommandTestFixtures::remoteProductPayload(['sku' => $sku, 'id' => 88]),
                JSON_THROW_ON_ERROR,
            ),
        ));

        $result = $this->app->make(AdobeProductRemoteDeleteExecutor::class)->execute(
            $this->defaultWorkspace()->id,
            $account->id,
            $subject,
            $sku,
        );

        $this->assertSame(SyncLiveOutcome::NotApplied, $result->outcome);
        $this->assertSame('remote_delete_entity_id_mismatch', $result->reasonCode);
        $this->assertSame(1, $transport->sendCount);
        $this->assertSame('GET', $transport->recordedRequests[0]->request->getMethod());
    }

    #[Test]
    public function missing_trusted_link_is_not_resolvable(): void
    {
        $workspace = $this->defaultWorkspace();
        $account = $this->createConnectorAccount($workspace);
        [$product] = $this->createProductVariant($workspace);

        $resolution = $this->app->make(AdobeProductRemoteDeleteSubjectResolver::class)->resolve(
            $workspace->id,
            $account->id,
            $product,
        );

        $this->assertFalse($resolution->isResolved());
        $this->assertSame('trusted_link_required', $resolution->reasonCode);
    }

    #[Test]
    public function preflight_trusted_missing_records_already_absent_without_delete(): void
    {
        [, $account, $link, $subject] = $this->linkedSimpleSubject();
        $sku = $subject->sku;

        $transport = $this->bindTransport(fn (): ConnectorHttpResult => new ConnectorHttpResult(
            404,
            [],
            AdobeProductCommandTestFixtures::trustedMissing404Body($sku),
        ));

        $result = $this->app->make(AdobeProductRemoteDeleteExecutor::class)->execute(
            $this->defaultWorkspace()->id,
            $account->id,
            $subject,
            $sku,
        );

        $this->assertSame(SyncLiveOutcome::NotApplied, $result->outcome);
        $this->assertSame('remote_delete_already_absent', $result->reasonCode);
        $this->assertSame(1, $transport->sendCount);
        $link->refresh();
        $this->assertSame(
            ExternalRecordLinkRemoteCatalogPresence::DeletedInRemote,
            $link->remote_catalog_presence,
        );
    }

    #[Test]
    public function delete_server_error_is_ambiguous_without_auto_retry(): void
    {
        [, $account, , $subject] = $this->linkedSimpleSubject();
        $sku = $subject->sku;
        $calls = 0;

        $transport = $this->bindTransport(function () use (&$calls, $sku): ConnectorHttpResult {
            $calls++;

            return match ($calls) {
                1 => new ConnectorHttpResult(200, [], json_encode(
                    AdobeProductCommandTestFixtures::remoteProductPayload(['sku' => $sku, 'id' => 77]),
                    JSON_THROW_ON_ERROR,
                )),
                default => new ConnectorHttpResult(503, [], 'upstream error'),
            };
        });

        $result = $this->app->make(AdobeProductRemoteDeleteExecutor::class)->execute(
            $this->defaultWorkspace()->id,
            $account->id,
            $subject,
            $sku,
        );

        $this->assertSame(SyncLiveOutcome::Ambiguous, $result->outcome);
        $this->assertSame(2, $transport->sendCount);
    }

    #[Test]
    public function configurable_parent_preview_includes_child_warning(): void
    {
        $workspace = $this->defaultWorkspace();
        $account = $this->createConnectorAccount($workspace);
        [$product] = $this->createProductVariant($workspace);
        $sku = 'CFG-PARENT-1';

        ExternalRecordLink::withoutWorkspaceScope()->create(
            $this->merchantConfirmedParentLinkAttributes($workspace, $account->id, $product, $sku, '501'),
        );

        $calls = 0;
        $this->bindTransport(function () use (&$calls, $sku): ConnectorHttpResult {
            $calls++;

            if ($calls === 1) {
                return new ConnectorHttpResult(200, [], json_encode(
                    AdobeProductCommandTestFixtures::remoteProductPayload([
                        'sku' => $sku,
                        'id' => 501,
                        'type_id' => 'configurable',
                        'price' => 0,
                    ]),
                    JSON_THROW_ON_ERROR,
                ));
            }

            return new ConnectorHttpResult(200, [], json_encode([
                ['sku' => 'CHILD-1'],
                ['sku' => 'CHILD-2'],
            ], JSON_THROW_ON_ERROR));
        });

        $preview = $this->app->make(AdobeProductRemoteDeletePreviewService::class)->preview(
            $workspace->id,
            $account->id,
            $product,
        );

        $this->assertContains(
            'product_channels.workbench.remote_delete.warnings.configurable_children_remain',
            $preview->warningKeys,
        );
        $this->assertSame(2, $preview->configurableChildCount);
    }

    #[Test]
    public function merchant_staff_user_with_permissions_and_eligible_live_target_can_execute_remote_delete(): void
    {
        $workspace = $this->defaultWorkspace();
        $account = $this->createConnectorAccount($workspace);
        $staff = User::factory()->create(['customer_id' => null]);
        $this->grantExactWorkspacePermissions($workspace, $staff, [
            WorkspacePermissions::RUN_SYNC_LIVE,
            WorkspacePermissions::MANAGE_WORKSPACE_ACCESS,
        ]);

        $this->assertTrue(
            app(AdobeProductRemoteDeleteAuthorizationService::class)->canExecute($staff, $workspace, $account->id),
        );
    }

    #[Test]
    public function merchant_staff_user_without_manage_workspace_access_cannot_execute_remote_delete(): void
    {
        $workspace = $this->defaultWorkspace();
        $account = $this->createConnectorAccount($workspace);
        $staff = User::factory()->create(['customer_id' => null]);
        $this->grantExactWorkspacePermissions($workspace, $staff, [
            WorkspacePermissions::RUN_SYNC_LIVE,
        ]);

        $this->assertFalse(
            app(AdobeProductRemoteDeleteAuthorizationService::class)->canExecute($staff, $workspace, $account->id),
        );
    }

    #[Test]
    public function customer_linked_user_cannot_execute_remote_delete(): void
    {
        $workspace = $this->defaultWorkspace();
        $account = $this->createConnectorAccount($workspace);
        $customer = Customer::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'onec_guid' => (string) Str::uuid(),
            'name' => 'Remote Delete Customer',
            'login' => 'remote-delete-'.Str::random(6),
            'password' => 'password',
            'is_active' => true,
        ]);
        $buyer = User::factory()->create(['customer_id' => $customer->id]);
        $this->grantExactWorkspacePermissions($workspace, $buyer, [
            WorkspacePermissions::RUN_SYNC_LIVE,
            WorkspacePermissions::MANAGE_WORKSPACE_ACCESS,
        ]);

        $this->assertFalse(
            app(AdobeProductRemoteDeleteAuthorizationService::class)->canExecute($buyer, $workspace, $account->id),
        );
    }

    #[Test]
    public function inactive_variant_lifecycle_never_sends_delete(): void
    {
        $transport = $this->bindTransport(fn (): ConnectorHttpResult => new ConnectorHttpResult(200, [], '[]'));
        $source = file_get_contents(base_path(
            'app/Support/Connectors/AdobePaaS/Command/AdobeConfigurableInactiveLinkedVariantLifecycleExecutor.php',
        ));

        $this->assertIsString($source);
        $this->assertStringNotContainsString('deleteProduct', $source);
        $this->assertStringContainsString('putProductStatus', $source);
        $this->assertSame(0, $transport->sendCount);
    }

    /**
     * @return array{0: Workspace, 1: mixed, 2: ExternalRecordLink, 3: AdobeProductRemoteDeleteSubject}
     */
    private function linkedSimpleSubject(string $entityId = '77'): array
    {
        $workspace = $this->defaultWorkspace();
        $account = $this->createConnectorAccount($workspace);
        [$product, $variant] = $this->createProductVariant($workspace);
        $sku = 'REMOTE-DEL-'.Str::upper(Str::random(4));

        $link = ExternalRecordLink::withoutWorkspaceScope()->create(
            $this->merchantConfirmedVariantLinkAttributes($workspace, $account->id, $variant, $sku, $entityId),
        );

        $subject = new AdobeProductRemoteDeleteSubject(
            link: $link,
            sku: $sku,
            isConfigurableParent: false,
            isConfigurableChild: false,
        );

        return [$workspace, $account, $link, $subject];
    }

    private function bindTransport(\Closure $responder): RecordingConnectorHttpTransport
    {
        $transport = new RecordingConnectorHttpTransport($responder);
        $this->app->instance(ConnectorHttpTransport::class, $transport);

        return $transport;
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
            'name' => 'Product '.Str::random(4),
            'is_active' => true,
        ]);

        $variant = ProductVariant::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'product_id' => $product->id,
            'onec_guid' => (string) Str::uuid(),
            'sku' => 'VAR-'.Str::random(8),
            'is_active' => true,
            'base_price_cache' => 100,
        ]);

        return [$product, $variant];
    }
}
