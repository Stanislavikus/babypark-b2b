<?php

namespace Tests\Feature\Sources\Odoo;

use App\Enums\ProductLifecycleStatus;
use App\Enums\SourceRecordIntakeState;
use App\Enums\SourceSyncCursorState;
use App\Filament\Pages\Sources\ManageOdooDataSource;
use App\Filament\Pages\Sources\OdooNewProductsQueue;
use App\Models\DataSource;
use App\Models\Product;
use App\Models\SourceRecord;
use App\Models\SourceSyncCursor;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Sources\Odoo\Exceptions\OdooAccessDeniedException;
use App\Services\Sources\Odoo\Exceptions\OdooIntakeValidationException;
use App\Services\Sources\Odoo\OdooConnectionSetupService;
use App\Services\Sources\Odoo\OdooIntakeQueueQuery;
use App\Services\Sources\Odoo\OdooIntakeQueueService;
use App\Services\Sources\Odoo\OdooManualReadDispatchService;
use App\Services\Sources\Odoo\OdooProductReader;
use App\Services\Sources\Records\SourceRecordInput;
use App\Services\Sources\Records\SourceRecordUpserter;
use App\Support\Connectors\Transport\ConnectorDestinationKind;
use App\Support\Connectors\Transport\ConnectorDestinationResolver;
use App\Support\Connectors\Transport\ConnectorTransportDeadline;
use App\Support\Connectors\Transport\ValidatedConnectorDestination;
use App\Support\Workspace\WorkspacePermissions;
use Carbon\CarbonImmutable;
use Database\Seeders\ConnectorFoundationSeeder;
use Database\Seeders\WorkspacePermissionSeeder;
use Database\Seeders\WorkspaceRbacPermissionSeeder;
use Database\Seeders\WorkspaceSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\UriInterface;
use Tests\Concerns\CreatesConnectorAccountFixtures;
use Tests\Concerns\InteractsWithWorkspaceRbac;
use Tests\Support\InteractsWithOdooTestFixtures;
use Tests\TestCase;

final class OdooE1bAmend1Test extends TestCase
{
    use CreatesConnectorAccountFixtures;
    use InteractsWithOdooTestFixtures;
    use InteractsWithWorkspaceRbac;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(WorkspaceSeeder::class);
        $this->seed(ConnectorFoundationSeeder::class);
        $this->seed(WorkspacePermissionSeeder::class);
        $this->seed(WorkspaceRbacPermissionSeeder::class);
        $this->bindFakeOdooTransport();
        $this->bindSsrfResolverStub();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    private function bindSsrfResolverStub(): void
    {
        $this->app->instance(ConnectorDestinationResolver::class, new class implements ConnectorDestinationResolver
        {
            public function resolveAndValidate(UriInterface $uri, ConnectorTransportDeadline $deadline): ValidatedConnectorDestination
            {
                return new ValidatedConnectorDestination(
                    ConnectorDestinationKind::DnsHostname,
                    'https',
                    (string) $uri->getHost(),
                    443,
                    null,
                );
            }
        });
    }

    private function manager(Workspace $workspace): User
    {
        $user = User::factory()->create();
        $this->grantExactWorkspacePermissions($workspace, $user, [
            WorkspacePermissions::MANAGE_CONNECTOR_ACCOUNTS,
            WorkspacePermissions::VIEW_CONNECTOR_ACCOUNTS,
        ]);

        return $user;
    }

    private function viewer(Workspace $workspace): User
    {
        $user = User::factory()->create();
        $this->grantExactWorkspacePermissions($workspace, $user, [
            WorkspacePermissions::VIEW_CONNECTOR_ACCOUNTS,
        ]);

        return $user;
    }

    private function seedTemplate(
        DataSource $source,
        string $externalId,
        string $sku,
        string $name = 'Queue item',
    ): SourceRecord {
        app(SourceRecordUpserter::class)->upsert($source, SourceRecordInput::make(
            externalModel: OdooProductReader::SCOPE_TEMPLATE,
            externalId: $externalId,
            externalUid: null,
            parentExternalId: null,
            sku: $sku,
            barcode: null,
            active: true,
            updatedAt: CarbonImmutable::parse('2026-12-01 10:00:00'),
            significantFields: ['name' => $name, 'variant_count' => 1],
            snapshot: ['name' => $name, 'variant_count' => 1, 'create_date' => '2026-12-01 09:00:00', 'active' => true],
        ));

        return SourceRecord::withoutWorkspaceScope()->where('external_id', $externalId)->firstOrFail();
    }

    #[Test]
    public function queue_page_renders_all_tabs_and_name_search(): void
    {
        $source = $this->odooSource();
        $workspace = $source->workspace;
        $record = $this->seedTemplate($source, '900', 'SKU-900', 'Alpha Odoo');
        $this->seedTemplate($source, '901', 'SKU-901', 'Beta Odoo');
        $manager = $this->manager($workspace);

        foreach ([
            OdooIntakeQueueQuery::TAB_NEW,
            OdooIntakeQueueQuery::TAB_DISMISSED,
            OdooIntakeQueueQuery::TAB_BASELINE,
            OdooIntakeQueueQuery::TAB_REMOTE_SKU_CHANGES,
        ] as $tab) {
            Livewire::actingAs($manager)
                ->test(OdooNewProductsQueue::class)
                ->call('setTab', $tab)
                ->assertSuccessful();
        }

        Livewire::actingAs($manager)
            ->test(OdooNewProductsQueue::class)
            ->searchTable('Alpha')
            ->assertCanSeeTableRecords([$record]);
    }

    #[Test]
    public function view_only_user_cannot_mutate_intake_via_service(): void
    {
        $source = $this->odooSource();
        $workspace = $source->workspace;
        $record = $this->seedTemplate($source, '902', 'SKU-902');
        $viewer = $this->viewer($workspace);
        $service = app(OdooIntakeQueueService::class);

        $this->expectException(OdooAccessDeniedException::class);
        $service->createCard($viewer, $workspace, $source, $record, ['name' => 'X']);
    }

    #[Test]
    public function manager_can_run_queue_table_actions(): void
    {
        $source = $this->odooSource();
        $workspace = $source->workspace;
        $record = $this->seedTemplate($source, '903', 'SKU-903');
        $manager = $this->manager($workspace);

        Livewire::actingAs($manager)
            ->test(OdooNewProductsQueue::class)
            ->callTableAction('create_card', $record, data: ['name' => 'From queue'])
            ->assertNotified();

        $this->assertNotNull($record->fresh()->product_id);

        $dismissed = $this->seedTemplate($source, '904', 'SKU-904');
        Livewire::actingAs($manager)
            ->test(OdooNewProductsQueue::class)
            ->callTableAction('dismiss', $dismissed)
            ->assertNotified();
        $this->assertSame(SourceRecordIntakeState::Dismissed, $dismissed->fresh()->intake_state);

        Livewire::actingAs($manager)
            ->test(OdooNewProductsQueue::class)
            ->call('setTab', OdooIntakeQueueQuery::TAB_DISMISSED)
            ->callTableAction('restore', $dismissed)
            ->assertNotified();
    }

    #[Test]
    public function link_rejects_product_from_other_workspace(): void
    {
        $source = $this->odooSource();
        $workspace = $source->workspace;
        $record = $this->seedTemplate($source, '905', 'SKU-905');
        $manager = $this->manager($workspace);

        $other = Workspace::query()->create(['name' => 'Foreign', 'is_default' => false]);
        $foreignProduct = Product::withoutWorkspaceScope()->create([
            'workspace_id' => $other->id,
            'name' => 'Foreign',
            'sku' => 'FOR-1',
            'is_active' => true,
            'lifecycle_status' => ProductLifecycleStatus::Draft,
        ]);

        $this->expectException(OdooAccessDeniedException::class);
        app(OdooIntakeQueueService::class)->linkToProduct(
            $manager,
            $workspace,
            $source,
            $record,
            $foreignProduct,
            null,
        );
    }

    #[Test]
    public function bulk_create_over_limit_is_rejected(): void
    {
        $source = $this->odooSource();
        $workspace = $source->workspace;
        $manager = $this->manager($workspace);
        $ids = [];

        for ($i = 0; $i < 101; $i++) {
            $ids[] = (string) $this->seedTemplate($source, '9'.$i, 'BULK-'.$i)->id;
        }

        $this->expectException(OdooIntakeValidationException::class);
        app(OdooIntakeQueueService::class)->bulkCreateCards($manager, $workspace, $source, $ids, []);
    }

    #[Test]
    public function successful_key_replace_resumes_auth_failed_cursors(): void
    {
        $this->odooTransport->pushJson(200, ['result' => 5]);

        $source = $this->odooSource(['reading_verified' => true]);
        $workspace = $source->workspace;
        $manager = $this->manager($workspace);
        $account = $this->connectorAccountFor($source);

        foreach ([
            OdooProductReader::SCOPE_TEMPLATE,
            OdooProductReader::SCOPE_VARIANT,
            'product.template:reconcile',
            'product.product:reconcile',
        ] as $scope) {
            SourceSyncCursor::withoutWorkspaceScope()->create([
                'workspace_id' => $workspace->id,
                'data_source_id' => $source->id,
                'scope' => $scope,
                'state' => SourceSyncCursorState::AuthFailed,
                'cursor' => [],
            ]);
        }

        $result = app(OdooConnectionSetupService::class)->verifyAndReplaceApiKey(
            $manager,
            $workspace,
            $source,
            $account,
            'new-valid-key',
        );

        $this->assertSame('ok', $result['check']->status);
        $this->assertSame('new-valid-key', $this->connectorAccountFor($source->fresh())->credentials['api_key'] ?? null);

        foreach ([
            OdooProductReader::SCOPE_TEMPLATE,
            OdooProductReader::SCOPE_VARIANT,
            'product.template:reconcile',
            'product.product:reconcile',
        ] as $scope) {
            $row = SourceSyncCursor::withoutWorkspaceScope()
                ->where('data_source_id', $source->id)
                ->where('scope', $scope)
                ->firstOrFail();
            $this->assertSame(SourceSyncCursorState::Idle, $row->state);
        }
    }

    #[Test]
    public function failed_key_replace_keeps_previous_key(): void
    {
        $this->odooTransport->pushJson(401, ['error' => 'auth']);

        $source = $this->odooSource();
        $workspace = $source->workspace;
        $manager = $this->manager($workspace);
        $account = $this->connectorAccountFor($source);
        $before = $account->credentials['api_key'] ?? null;

        $result = app(OdooConnectionSetupService::class)->verifyAndReplaceApiKey(
            $manager,
            $workspace,
            $source,
            $account,
            'bad-key',
        );

        $this->assertNotSame('ok', $result['check']->status);
        $this->assertSame($before, $this->connectorAccountFor($source->fresh())->credentials['api_key'] ?? null);
    }

    #[Test]
    public function manual_read_dispatch_uses_atomic_rate_limit(): void
    {
        $source = $this->odooSource();
        $workspace = $source->workspace;
        $manager = $this->manager($workspace);
        $dispatch = app(OdooManualReadDispatchService::class);

        Cache::flush();
        $dispatch->dispatch($manager, $workspace, $source);

        $this->expectException(OdooIntakeValidationException::class);
        $dispatch->dispatch($manager, $workspace, $source);
    }

    #[Test]
    public function acknowledge_shrink_works_on_queue_page(): void
    {
        $source = $this->odooSource();
        $workspace = $source->workspace;
        $manager = $this->manager($workspace);

        SourceSyncCursor::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'data_source_id' => $source->id,
            'scope' => OdooProductReader::SCOPE_TEMPLATE,
            'state' => SourceSyncCursorState::Idle,
            'cursor' => [],
        ]);

        Livewire::actingAs($manager)
            ->test(OdooNewProductsQueue::class)
            ->call('acknowledgeShrink')
            ->assertNotified();
    }

    #[Test]
    public function create_card_peer_reapply_query_count_does_not_scale_with_source_size(): void
    {
        $source = $this->odooSource();
        $workspace = $source->workspace;
        $manager = $this->manager($workspace);
        $upserter = app(SourceRecordUpserter::class);

        for ($i = 0; $i < 30; $i++) {
            $upserter->upsert($source, SourceRecordInput::make(
                externalModel: OdooProductReader::SCOPE_TEMPLATE,
                externalId: 'peer-'.$i,
                externalUid: null,
                parentExternalId: null,
                sku: 'PEER-'.$i,
                barcode: null,
                active: true,
                updatedAt: CarbonImmutable::parse('2026-12-01 10:00:00'),
                significantFields: ['name' => 'Peer', 'variant_count' => 1],
                snapshot: ['name' => 'Peer', 'variant_count' => 1, 'active' => true],
            ));
        }

        $target = $this->seedTemplate($source, 'peer-target', 'PEER-TARGET', 'Target');

        DB::flushQueryLog();
        DB::enableQueryLog();
        app(OdooIntakeQueueService::class)->createCard($manager, $workspace, $source, $target, ['name' => 'Target card']);
        $smallLogCount = count(DB::getQueryLog());

        for ($i = 30; $i < 80; $i++) {
            $upserter->upsert($source, SourceRecordInput::make(
                externalModel: OdooProductReader::SCOPE_TEMPLATE,
                externalId: 'peer-'.$i,
                externalUid: null,
                parentExternalId: null,
                sku: 'PEER-'.$i,
                barcode: null,
                active: true,
                updatedAt: CarbonImmutable::parse('2026-12-01 10:00:00'),
                significantFields: ['name' => 'Peer', 'variant_count' => 1],
                snapshot: ['name' => 'Peer', 'variant_count' => 1, 'active' => true],
            ));
        }

        $target2 = $this->seedTemplate($source, 'peer-target-2', 'PEER-TARGET-2', 'Target 2');

        DB::flushQueryLog();
        DB::enableQueryLog();
        app(OdooIntakeQueueService::class)->createCard($manager, $workspace, $source, $target2, ['name' => 'Target card 2']);
        $largeLogCount = count(DB::getQueryLog());

        $this->assertLessThanOrEqual($smallLogCount + 15, $largeLogCount);
    }

    #[Test]
    public function connection_page_save_surfaces_localized_http_rejection_via_livewire(): void
    {
        $workspace = $this->defaultWorkspace();
        $manager = $this->manager($workspace);

        Livewire::actingAs($manager)
            ->test(ManageOdooDataSource::class)
            ->fillForm([
                'name' => 'Odoo',
                'base_url' => 'http://insecure.example.com',
                'key_expires_at' => '2027-01-01',
                'api_key' => 'key',
            ])
            ->call('saveAndVerify')
            ->assertNotified();
    }
}
