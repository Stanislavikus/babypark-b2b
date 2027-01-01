<?php

namespace Tests\Feature\Sync;

use App\Enums\ExternalRecordLinkTrustOrigin;
use App\Enums\RemoteCatalog\RemoteCatalogImportDisposition;
use App\Enums\SyncDataDomain;
use App\Filament\Pages\Sync\ManageAdobeRemoteCatalog;
use App\Models\ExternalRecordLink;
use App\Models\RemoteCatalogSnapshotItem;
use App\Models\WorkspaceUser;
use App\Services\Connectors\AdobeRemoteCatalogProjectionService;
use App\Services\Connectors\RemoteCatalogScanService;
use App\Support\Connectors\AdobePaaS\EntityTrust\AdobeConnectorAccountTargetSnapshotResolver;
use App\Support\Connectors\RemoteCatalog\RemoteCatalogItemCandidate;
use App\Support\Workspace\WorkspacePermissions;
use Database\Seeders\ConnectorFoundationSeeder;
use Database\Seeders\WorkspaceRbacPermissionSeeder;
use Database\Seeders\WorkspaceSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\CreatesConnectorAccountFixtures;
use Tests\Concerns\InteractsWithEntityTrustFixtures;
use Tests\Concerns\InteractsWithFieldMappingFixtures;
use Tests\Concerns\InteractsWithWorkspaceRbac;
use Tests\TestCase;

class RemoteCatalogProjectionIsLinkedOrderTest extends TestCase
{
    use CreatesConnectorAccountFixtures;
    use InteractsWithEntityTrustFixtures;
    use InteractsWithFieldMappingFixtures;
    use InteractsWithWorkspaceRbac;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(WorkspaceSeeder::class);
        $this->seed(ConnectorFoundationSeeder::class);
        $this->seed(WorkspaceRbacPermissionSeeder::class);
        $this->seedFieldDefinitions();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    #[Test]
    public function is_linked_is_correct_for_every_row_under_different_orders_and_matches_linked_disposition(): void
    {
        $account = $this->createConnectorAccount();
        $this->prepareEntityTrustConfiguration($account);
        $actor = $this->createEntityTrustActor($account->workspace);
        $this->grantExactWorkspacePermissions($account->workspace, $actor, [WorkspacePermissions::MANAGE_PRODUCTS]);
        $this->actingAs($actor);

        $linkedRemoteIds = ['isl-01', 'isl-04', 'isl-05'];
        $candidates = [];
        for ($i = 1; $i <= 8; $i++) {
            $remoteId = sprintf('isl-%02d', $i);
            $candidates[] = new RemoteCatalogItemCandidate(
                $remoteId,
                'SKU-'.$remoteId,
                'Item '.$remoteId,
                'simple',
            );
        }

        $scan = app(RemoteCatalogScanService::class)->begin(
            $account,
            SyncDataDomain::Products,
            app(AdobeConnectorAccountTargetSnapshotResolver::class)->resolve($account)->toEnvelopeArray(),
            count($candidates),
        );
        app(RemoteCatalogScanService::class)->append($scan, $candidates);
        app(RemoteCatalogScanService::class)->publish($scan);

        $membership = WorkspaceUser::query()
            ->where('workspace_id', $account->workspace_id)
            ->where('user_id', $actor->id)
            ->firstOrFail();

        foreach ($linkedRemoteIds as $remoteId) {
            [, $variant] = $this->createSimpleEntityTrustProduct($account->workspace, 'SKU-'.$remoteId);
            ExternalRecordLink::withoutWorkspaceScope()->create([
                'workspace_id' => $account->workspace_id,
                'connector_account_id' => $account->id,
                'product_variant_id' => $variant->id,
                'external_identifier' => 'SKU-'.$remoteId,
                'trust_origin' => ExternalRecordLinkTrustOrigin::MerchantConfirmed->value,
                'external_record_discriminator' => $remoteId,
                'established_by_workspace_user_id' => $membership->id,
                'established_at' => now(),
            ]);
        }

        $projection = app(AdobeRemoteCatalogProjectionService::class);
        $snapshot = $projection->currentSnapshot($account);

        $assertAllRows = function (callable $configureQuery) use ($projection, $account, $snapshot, $linkedRemoteIds): void {
            $base = $projection->itemsQuery($account, $snapshot);
            $items = $configureQuery($base)->get();

            $this->assertGreaterThanOrEqual(3, $items->count());

            foreach ($items as $item) {
                $expectedLinked = in_array((string) $item->remote_identifier, $linkedRemoteIds, true);
                $this->assertSame(
                    $expectedLinked,
                    (bool) $item->getAttribute('is_linked'),
                    'is_linked mismatch for remote_identifier '.$item->remote_identifier,
                );
            }
        };

        $assertAllRows(fn ($query) => $query->orderBy('remote_catalog_snapshot_items.id'));
        $assertAllRows(fn ($query) => $query->orderByDesc('remote_catalog_snapshot_items.id'));
        $assertAllRows(fn ($query) => $query);
        $assertAllRows(fn ($query) => $query->orderBy('remote_catalog_snapshot_items.id')->limit(3));

        $page = Livewire::test(ManageAdobeRemoteCatalog::class, ['account' => $account->id]);
        $tableQuery = $page->instance()->getFilteredTableQuery();
        $this->assertNotNull($tableQuery);

        foreach ($tableQuery->orderBy('remote_catalog_snapshot_items.id')->get() as $item) {
            if (! $item instanceof RemoteCatalogSnapshotItem) {
                continue;
            }

            $expectedLinked = in_array((string) $item->remote_identifier, $linkedRemoteIds, true);
            $this->assertSame($expectedLinked, (bool) $item->getAttribute('is_linked'));
            $disposition = $page->instance()->importDispositionForRecord($item);
            $this->assertSame($expectedLinked, $disposition === RemoteCatalogImportDisposition::Linked);
        }
    }
}
