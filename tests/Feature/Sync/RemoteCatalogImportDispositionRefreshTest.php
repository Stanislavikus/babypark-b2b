<?php

namespace Tests\Feature\Sync;

use App\Enums\RemoteCatalog\RemoteCatalogImportDisposition;
use App\Enums\SyncDataDomain;
use App\Filament\Pages\Sync\ManageAdobeRemoteCatalog;
use App\Models\ConnectorAccount;
use App\Models\RemoteCatalogSnapshotItem;
use App\Services\Connectors\RemoteCatalogScanService;
use App\Services\RemoteCatalog\Import\RemoteCatalogImportRunService;
use App\Support\Connectors\AdobePaaS\EntityTrust\AdobeConnectorAccountTargetSnapshotResolver;
use App\Support\Connectors\RemoteCatalog\RemoteCatalogItemCandidate;
use App\Support\Workspace\WorkspacePermissions;
use Database\Seeders\ConnectorFoundationSeeder;
use Database\Seeders\WorkspaceRbacPermissionSeeder;
use Database\Seeders\WorkspaceSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\CreatesConnectorAccountFixtures;
use Tests\Concerns\InteractsWithEntityTrustFixtures;
use Tests\Concerns\InteractsWithFieldMappingFixtures;
use Tests\Concerns\InteractsWithWorkspaceRbac;
use Tests\Support\Sync\EntityTrust\EntityTrustAdobeTransportResponder;
use Tests\TestCase;

class RemoteCatalogImportDispositionRefreshTest extends TestCase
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
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    #[Test]
    public function disposition_cache_is_fresh_on_the_next_livewire_request_after_import_finishes(): void
    {
        $account = $this->createConnectorAccount();
        $this->prepareEntityTrustConfiguration($account);
        $actor = $this->createEntityTrustActor($account->workspace);
        $this->grantExactWorkspacePermissions($account->workspace, $actor, [WorkspacePermissions::MANAGE_PRODUCTS]);
        $this->actingAs($actor);
        $this->responder->registerProduct('CACHE-REF-1', 1201, 'simple', ['name' => 'Test Product']);
        $item = $this->publishRemoteItem($account, '1201', 'CACHE-REF-1', 'Test Product', 'simple');

        $warm = Livewire::test(ManageAdobeRemoteCatalog::class, ['account' => $account->id]);
        $beforeCount = $warm->instance()->remoteCatalogCreatableCount();
        $this->assertGreaterThan(0, $beforeCount);
        $this->assertSame(
            RemoteCatalogImportDisposition::Creatable,
            $warm->instance()->importDispositionForRecord($item),
        );

        Queue::fake();
        app(RemoteCatalogImportRunService::class)->dispatchRun(
            $actor,
            $account->workspace,
            $account,
            [(string) $item->id],
        );
        app(RemoteCatalogImportRunService::class)->run($actor, $account->workspace, $account);

        $after = Livewire::test(ManageAdobeRemoteCatalog::class, ['account' => $account->id])
            ->call('refreshRemoteCatalogImportRunStatus')
            ->assertSet('remoteCatalogImportWizard', 'done')
            ->call('finishRemoteCatalogImportWizard')
            ->assertSet('remoteCatalogImportWizard', 'closed');

        $this->assertSame($beforeCount - 1, $after->instance()->remoteCatalogCreatableCount());
        $this->assertSame(
            RemoteCatalogImportDisposition::Linked,
            $after->instance()->importDispositionForRecord($item->fresh()),
        );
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
