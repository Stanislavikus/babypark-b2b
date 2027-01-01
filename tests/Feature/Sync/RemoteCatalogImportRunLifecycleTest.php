<?php

namespace Tests\Feature\Sync;

use App\Enums\SyncDataDomain;
use App\Models\ConnectorAccount;
use App\Models\RemoteCatalogSnapshotItem;
use App\Services\Connectors\RemoteCatalogScanService;
use App\Services\RemoteCatalog\Import\RemoteCatalogImportRunService;
use App\Support\Connectors\AdobePaaS\EntityTrust\AdobeConnectorAccountTargetSnapshotResolver;
use App\Support\Connectors\RemoteCatalog\RemoteCatalogItemCandidate;
use App\Support\RemoteCatalog\Import\RemoteCatalogImportRowResult;
use App\Support\Workspace\WorkspacePermissions;
use Database\Seeders\ConnectorFoundationSeeder;
use Database\Seeders\WorkspaceRbacPermissionSeeder;
use Database\Seeders\WorkspaceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\Concerns\CreatesConnectorAccountFixtures;
use Tests\Concerns\InteractsWithEntityTrustFixtures;
use Tests\Concerns\InteractsWithFieldMappingFixtures;
use Tests\Concerns\InteractsWithWorkspaceRbac;
use Tests\Support\Sync\EntityTrust\EntityTrustAdobeTransportResponder;
use Tests\TestCase;

class RemoteCatalogImportRunLifecycleTest extends TestCase
{
    use CreatesConnectorAccountFixtures;
    use InteractsWithEntityTrustFixtures;
    use InteractsWithFieldMappingFixtures;
    use InteractsWithWorkspaceRbac;
    use RefreshDatabase;

    private EntityTrustAdobeTransportResponder $responder;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(WorkspaceSeeder::class);
        $this->seed(ConnectorFoundationSeeder::class);
        $this->seed(WorkspaceRbacPermissionSeeder::class);
        $this->seedFieldDefinitions();
        $this->responder = new EntityTrustAdobeTransportResponder;
        $this->bindEntityTrustTransport($this->responder);
    }

    #[Test]
    public function dispatch_run_throws_parallel_when_dispatch_lock_is_held(): void
    {
        $account = $this->createConnectorAccount();
        $this->prepareEntityTrustConfiguration($account);
        $actor = $this->createEntityTrustActor($account->workspace);
        $this->grantExactWorkspacePermissions($account->workspace, $actor, [WorkspacePermissions::MANAGE_PRODUCTS]);
        $this->responder->registerProduct('LOCK-1', 701, 'simple', ['name' => 'Lock']);
        $item = $this->publishRemoteItem($account, '701', 'LOCK-1', 'Lock', 'simple');

        $lock = Cache::lock($this->dispatchLockKey($account), 30);
        $this->assertTrue($lock->get());

        try {
            Queue::fake();
            try {
                app(RemoteCatalogImportRunService::class)->dispatchRun(
                    $actor,
                    $account->workspace,
                    $account,
                    [(string) $item->id],
                );
                $this->fail('Expected parallel while dispatch lock is held.');
            } catch (RuntimeException $exception) {
                $this->assertSame(__('product_channels.remote_catalog.import.errors.parallel'), $exception->getMessage());
            }

            $this->assertSame('none', app(RemoteCatalogImportRunService::class)->runStatus($account->workspace, $account)['status']);
        } finally {
            $lock->release();
        }
    }

    #[Test]
    public function second_dispatch_run_while_running_rejects_and_keeps_first_selection(): void
    {
        $account = $this->createConnectorAccount();
        $this->prepareEntityTrustConfiguration($account);
        $actor = $this->createEntityTrustActor($account->workspace);
        $this->grantExactWorkspacePermissions($account->workspace, $actor, [WorkspacePermissions::MANAGE_PRODUCTS]);
        $this->responder->registerProduct('RUN-A', 711, 'simple', ['name' => 'Run A']);
        $this->responder->registerProduct('RUN-B', 712, 'simple', ['name' => 'Run B']);
        $scan = app(RemoteCatalogScanService::class)->begin(
            $account,
            SyncDataDomain::Products,
            app(AdobeConnectorAccountTargetSnapshotResolver::class)->resolve($account)->toEnvelopeArray(),
            2,
        );
        app(RemoteCatalogScanService::class)->append($scan, [
            new RemoteCatalogItemCandidate('711', 'RUN-A', 'Run A', 'simple'),
            new RemoteCatalogItemCandidate('712', 'RUN-B', 'Run B', 'simple'),
        ]);
        app(RemoteCatalogScanService::class)->publish($scan);
        $itemA = RemoteCatalogSnapshotItem::withoutWorkspaceScope()
            ->where('workspace_id', $account->workspace_id)
            ->where('remote_identifier', '711')
            ->sole();
        $itemB = RemoteCatalogSnapshotItem::withoutWorkspaceScope()
            ->where('workspace_id', $account->workspace_id)
            ->where('remote_identifier', '712')
            ->sole();

        Queue::fake();
        app(RemoteCatalogImportRunService::class)->dispatchRun($actor, $account->workspace, $account, [(string) $itemA->id]);

        try {
            app(RemoteCatalogImportRunService::class)->dispatchRun($actor, $account->workspace, $account, [(string) $itemB->id]);
            $this->fail('Expected running on second dispatch.');
        } catch (RuntimeException $exception) {
            $this->assertSame(__('product_channels.remote_catalog.import.errors.running'), $exception->getMessage());
        }

        $state = Cache::get($this->stateKey($account));
        $this->assertIsArray($state);
        $this->assertSame([(string) $itemA->id], $state['item_ids']);
    }

    #[Test]
    public function run_uses_snapshot_pinned_at_dispatch_when_newer_snapshot_is_published(): void
    {
        $account = $this->createConnectorAccount();
        $this->prepareEntityTrustConfiguration($account);
        $actor = $this->createEntityTrustActor($account->workspace);
        $this->grantExactWorkspacePermissions($account->workspace, $actor, [WorkspacePermissions::MANAGE_PRODUCTS]);
        $this->responder->registerProduct('PIN-OLD', 721, 'simple', ['name' => 'Pinned']);
        $item = $this->publishRemoteItem($account, '721', 'PIN-OLD', 'Pinned', 'simple');

        Queue::fake();
        app(RemoteCatalogImportRunService::class)->dispatchRun($actor, $account->workspace, $account, [(string) $item->id]);

        $this->responder->registerProduct('PIN-NEW', 722, 'simple', ['name' => 'New only']);
        $this->publishRemoteItem($account, '722', 'PIN-NEW', 'New only', 'simple');

        app(RemoteCatalogImportRunService::class)->run($actor, $account->workspace, $account);
        $status = app(RemoteCatalogImportRunService::class)->runStatus($account->workspace, $account);

        $this->assertSame('done', $status['status']);
        $this->assertSame(1, $status['progress']['processed']);
        $this->assertSame(RemoteCatalogImportRowResult::OUTCOME_CREATED_LINKED, $status['rows'][0]['outcome']);
    }

    #[Test]
    public function dispatch_run_rejects_ids_from_previous_snapshot_after_catalog_refresh(): void
    {
        $account = $this->createConnectorAccount();
        $this->prepareEntityTrustConfiguration($account);
        $actor = $this->createEntityTrustActor($account->workspace);
        $this->grantExactWorkspacePermissions($account->workspace, $actor, [WorkspacePermissions::MANAGE_PRODUCTS]);
        $this->responder->registerProduct('STALE-1', 731, 'simple', ['name' => 'Stale']);
        $staleItem = $this->publishRemoteItem($account, '731', 'STALE-1', 'Stale', 'simple');
        $staleId = (string) $staleItem->id;

        $this->responder->registerProduct('STALE-NEW', 732, 'simple', ['name' => 'Only in new']);
        $this->publishRemoteItem($account, '732', 'STALE-NEW', 'Only in new', 'simple');

        Queue::fake();
        try {
            app(RemoteCatalogImportRunService::class)->dispatchRun($actor, $account->workspace, $account, [$staleId]);
            $this->fail('Expected snapshot_changed.');
        } catch (RuntimeException $exception) {
            $this->assertSame(__('product_channels.remote_catalog.import.errors.snapshot_changed'), $exception->getMessage());
        }

        $this->assertSame('none', app(RemoteCatalogImportRunService::class)->runStatus($account->workspace, $account)['status']);
    }

    #[Test]
    public function run_marks_missing_pinned_items_as_failed_item_missing_with_full_progress(): void
    {
        $account = $this->createConnectorAccount();
        $this->prepareEntityTrustConfiguration($account);
        $actor = $this->createEntityTrustActor($account->workspace);
        $this->grantExactWorkspacePermissions($account->workspace, $actor, [WorkspacePermissions::MANAGE_PRODUCTS]);
        $this->responder->registerProduct('MISS-1', 741, 'simple', ['name' => 'Missing']);
        $item = $this->publishRemoteItem($account, '741', 'MISS-1', 'Missing', 'simple');
        $itemId = (string) $item->id;

        Queue::fake();
        app(RemoteCatalogImportRunService::class)->dispatchRun($actor, $account->workspace, $account, [$itemId]);
        RemoteCatalogSnapshotItem::withoutWorkspaceScope()->whereKey($itemId)->delete();

        app(RemoteCatalogImportRunService::class)->run($actor, $account->workspace, $account);
        $status = app(RemoteCatalogImportRunService::class)->runStatus($account->workspace, $account);

        $this->assertSame('done', $status['status']);
        $this->assertSame(1, $status['progress']['processed']);
        $this->assertSame(1, $status['progress']['total']);
        $this->assertSame('item_missing', $status['rows'][0]['failure_code']);
        $this->assertSame(
            'product_channels.remote_catalog.import.result.failed_item_missing',
            $status['rows'][0]['message_key'],
        );
    }

    #[Test]
    public function run_marks_all_rows_snapshot_unavailable_when_pinned_snapshot_was_deleted(): void
    {
        $account = $this->createConnectorAccount();
        $this->prepareEntityTrustConfiguration($account);
        $actor = $this->createEntityTrustActor($account->workspace);
        $this->grantExactWorkspacePermissions($account->workspace, $actor, [WorkspacePermissions::MANAGE_PRODUCTS]);
        $this->responder->registerProduct('SNAP-DEL', 751, 'simple', ['name' => 'Snap del']);
        $item = $this->publishRemoteItem($account, '751', 'SNAP-DEL', 'Snap del', 'simple');
        $itemId = (string) $item->id;

        Queue::fake();
        app(RemoteCatalogImportRunService::class)->dispatchRun($actor, $account->workspace, $account, [$itemId]);

        $state = Cache::get($this->stateKey($account));
        $this->assertIsArray($state);
        $state['snapshot_id'] = (string) Str::uuid();
        Cache::put($this->stateKey($account), $state, now()->addDay());

        app(RemoteCatalogImportRunService::class)->run($actor, $account->workspace, $account);
        $status = app(RemoteCatalogImportRunService::class)->runStatus($account->workspace, $account);

        $this->assertSame('done', $status['status']);
        $this->assertSame(1, $status['progress']['processed']);
        $this->assertSame(1, $status['progress']['total']);
        $this->assertSame('snapshot_unavailable', $status['rows'][0]['failure_code']);
    }

    #[Test]
    public function clear_run_does_not_erase_active_running_state_but_clears_finished_state(): void
    {
        $account = $this->createConnectorAccount();
        $this->prepareEntityTrustConfiguration($account);
        $actor = $this->createEntityTrustActor($account->workspace);
        $this->grantExactWorkspacePermissions($account->workspace, $actor, [WorkspacePermissions::MANAGE_PRODUCTS]);
        $this->responder->registerProduct('CLEAR-1', 761, 'simple', ['name' => 'Clear']);
        $item = $this->publishRemoteItem($account, '761', 'CLEAR-1', 'Clear', 'simple');

        Queue::fake();
        app(RemoteCatalogImportRunService::class)->dispatchRun($actor, $account->workspace, $account, [(string) $item->id]);
        app(RemoteCatalogImportRunService::class)->clearRun($account->workspace, $account);
        $this->assertSame('running', app(RemoteCatalogImportRunService::class)->runStatus($account->workspace, $account)['status']);

        app(RemoteCatalogImportRunService::class)->run($actor, $account->workspace, $account);
        app(RemoteCatalogImportRunService::class)->clearRun($account->workspace, $account);
        $this->assertSame('none', app(RemoteCatalogImportRunService::class)->runStatus($account->workspace, $account)['status']);
    }

    private function dispatchLockKey(ConnectorAccount $account): string
    {
        return 'remote-catalog-import:dispatch-lock:'.$account->workspace_id.':'.$account->id;
    }

    private function stateKey(ConnectorAccount $account): string
    {
        return 'remote-catalog-import:state:'.$account->workspace_id.':'.$account->id;
    }

    private function publishRemoteItem(ConnectorAccount $account, string $remoteIdentifier, string $sku, string $name, string $type): RemoteCatalogSnapshotItem
    {
        $scan = app(RemoteCatalogScanService::class)->begin(
            $account,
            SyncDataDomain::Products,
            app(AdobeConnectorAccountTargetSnapshotResolver::class)->resolve($account)->toEnvelopeArray(),
            1,
        );
        app(RemoteCatalogScanService::class)->append($scan, [new RemoteCatalogItemCandidate($remoteIdentifier, $sku, $name, $type)]);
        app(RemoteCatalogScanService::class)->publish($scan);

        return RemoteCatalogSnapshotItem::withoutWorkspaceScope()
            ->where('workspace_id', $account->workspace_id)
            ->where('remote_identifier', $remoteIdentifier)
            ->sole();
    }
}
