<?php

namespace Tests\Unit\Sync;

use App\Enums\SyncDataDomain;
use App\Models\ConnectorAccount;
use App\Models\RemoteCatalogSnapshotItem;
use App\Services\Connectors\RemoteCatalogScanService;
use App\Services\RemoteCatalog\Import\RemoteCatalogImportBrandResolver;
use App\Services\RemoteCatalog\Import\RemoteCatalogImportRunService;
use App\Support\Connectors\AdobePaaS\EntityTrust\AdobeConnectorAccountTargetSnapshotResolver;
use App\Support\Connectors\RemoteCatalog\RemoteCatalogItemCandidate;
use App\Support\Workspace\WorkspacePermissions;
use Database\Seeders\ConnectorFoundationSeeder;
use Database\Seeders\WorkspaceRbacPermissionSeeder;
use Database\Seeders\WorkspaceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\CreatesConnectorAccountFixtures;
use Tests\Concerns\InteractsWithEntityTrustFixtures;
use Tests\Concerns\InteractsWithFieldMappingFixtures;
use Tests\Concerns\InteractsWithWorkspaceRbac;
use Tests\Support\Sync\EntityTrust\EntityTrustAdobeTransportResponder;
use Tests\TestCase;

class RemoteCatalogImportBrandResolverTest extends TestCase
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
    public function brand_resolver_is_constructed_once_per_run_with_three_items(): void
    {
        $account = $this->createConnectorAccount();
        $this->prepareEntityTrustConfiguration($account);
        $actor = $this->createEntityTrustActor($account->workspace);
        $this->grantExactWorkspacePermissions($account->workspace, $actor, [WorkspacePermissions::MANAGE_PRODUCTS]);

        $candidates = [];
        foreach ([['A-1', 901], ['B-1', 902], ['C-1', 903]] as [$sku, $remoteId]) {
            $this->responder->registerProduct($sku, $remoteId, 'simple', ['name' => 'Item '.$sku]);
            $candidates[] = new RemoteCatalogItemCandidate((string) $remoteId, $sku, 'Item '.$sku, 'simple');
        }
        $scan = app(RemoteCatalogScanService::class)->begin(
            $account,
            SyncDataDomain::Products,
            app(AdobeConnectorAccountTargetSnapshotResolver::class)->resolve($account)->toEnvelopeArray(),
            count($candidates),
        );
        app(RemoteCatalogScanService::class)->append($scan, $candidates);
        app(RemoteCatalogScanService::class)->publish($scan);
        $ids = RemoteCatalogSnapshotItem::withoutWorkspaceScope()
            ->where('workspace_id', $account->workspace_id)
            ->whereIn('remote_identifier', ['901', '902', '903'])
            ->pluck('id')
            ->map(static fn ($id): string => (string) $id)
            ->all();

        $constructionCount = 0;
        $this->app->bind(RemoteCatalogImportBrandResolver::class, function ($app, array $parameters) use (&$constructionCount, $account): RemoteCatalogImportBrandResolver {
            $constructionCount++;
            $workspace = $parameters['workspace'] ?? $account->workspace;

            return new RemoteCatalogImportBrandResolver($workspace);
        });

        Queue::fake();
        app(RemoteCatalogImportRunService::class)->dispatchRun($actor, $account->workspace, $account, $ids);
        app(RemoteCatalogImportRunService::class)->run($actor, $account->workspace, $account);

        $this->assertSame(1, $constructionCount);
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
