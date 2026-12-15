<?php

namespace Tests\Feature\Sync;

use App\Enums\ExternalRecordLinkTrustOrigin;
use App\Enums\SyncDataDomain;
use App\Filament\Pages\Sync\ManageAdobeRemoteCatalog;
use App\Models\ConnectorAccount;
use App\Models\ExternalRecordLink;
use App\Models\Product;
use App\Models\RemoteCatalogSnapshotItem;
use App\Models\User;
use App\Models\WorkspaceUser;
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

class RemoteCatalogImportAllCreatableTest extends TestCase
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
    public function import_all_creatable_from_banner_populates_selection_preview_and_runs_three_creatable_rows(): void
    {
        app()->setLocale('uk');
        $account = $this->createConnectorAccount();
        $this->prepareEntityTrustConfiguration($account);
        $actor = $this->createEntityTrustActor($account->workspace);
        $this->grantExactWorkspacePermissions($account->workspace, $actor, [WorkspacePermissions::MANAGE_PRODUCTS]);
        $this->actingAs($actor);

        $creatables = $this->seedImportAllFixture($account, $actor);

        Queue::fake();

        $component = Livewire::test(ManageAdobeRemoteCatalog::class, ['account' => $account->id])
            ->call('importAllCreatableFromFilteredTable')
            ->assertSet('remoteCatalogImportWizard', 'dialog');

        $selection = $component->get('remoteCatalogImportSelection');
        $this->assertCount(3, $selection);
        foreach ($selection as $id) {
            $this->assertIsString($id);
        }
        $this->assertSame($creatables, $selection);

        $preview = $component->get('remoteCatalogImportPreview');
        $this->assertSame(3, $preview['creatable_count']);
        $component
            ->assertSee('Створимо 3')
            ->assertSee('Імпортувати 3');

        $component->call('openRemoteCatalogImportPreview');
        $this->assertCount(3, $component->get('remoteCatalogImportPreview')['creatable'] ?? []);

        $component->call('startRemoteCatalogImport');

        app(RemoteCatalogImportRunService::class)->run($actor, $account->workspace, $account);

        $this->assertSame(4, Product::withoutWorkspaceScope()->where('workspace_id', $account->workspace_id)->count());
        $this->assertSame(4, ExternalRecordLink::withoutWorkspaceScope()->where('connector_account_id', $account->id)->count());
    }

    #[Test]
    public function open_import_dialog_without_row_argument_selects_all_creatable_rows(): void
    {
        app()->setLocale('uk');
        $account = $this->createConnectorAccount();
        $this->prepareEntityTrustConfiguration($account);
        $actor = $this->createEntityTrustActor($account->workspace);
        $this->grantExactWorkspacePermissions($account->workspace, $actor, [WorkspacePermissions::MANAGE_PRODUCTS]);
        $this->actingAs($actor);

        $creatables = $this->seedImportAllFixture($account, $actor);

        Livewire::test(ManageAdobeRemoteCatalog::class, ['account' => $account->id])
            ->assertSet('remoteCatalogImportSelection', [])
            ->call('openRemoteCatalogImportDialog')
            ->assertSet('remoteCatalogImportWizard', 'dialog')
            ->assertSet('remoteCatalogImportSelection', $creatables)
            ->assertSet('remoteCatalogImportPreview.creatable_count', 3)
            ->assertSee('Створимо 3');
    }

    /**
     * @return list<string>
     */
    private function seedImportAllFixture(ConnectorAccount $account, User $actor): array
    {
        $this->responder->registerProduct('ALL-C1', 1001, 'simple', ['name' => 'Creatable 1']);
        $this->responder->registerProduct('ALL-C2', 1002, 'simple', ['name' => 'Creatable 2']);
        $this->responder->registerProduct('ALL-C3', 1003, 'simple', ['name' => 'Creatable 3']);

        $scan = app(RemoteCatalogScanService::class)->begin(
            $account,
            SyncDataDomain::Products,
            app(AdobeConnectorAccountTargetSnapshotResolver::class)->resolve($account)->toEnvelopeArray(),
            5,
        );
        app(RemoteCatalogScanService::class)->append($scan, [
            new RemoteCatalogItemCandidate('1001', 'ALL-C1', 'Creatable 1', 'simple'),
            new RemoteCatalogItemCandidate('1002', 'ALL-C2', 'Creatable 2', 'simple'),
            new RemoteCatalogItemCandidate('1003', 'ALL-C3', 'Creatable 3', 'simple'),
            new RemoteCatalogItemCandidate('1004', 'ALL-LINKED', 'Linked row', 'simple'),
            new RemoteCatalogItemCandidate('1005', 'ALL-CONFIG', 'Configurable row', 'configurable'),
        ]);
        app(RemoteCatalogScanService::class)->publish($scan);

        [, $variant] = $this->createSimpleEntityTrustProduct($account->workspace, 'ALL-LINKED');
        $membership = WorkspaceUser::query()
            ->where('workspace_id', $account->workspace_id)
            ->where('user_id', $actor->id)
            ->firstOrFail();
        ExternalRecordLink::withoutWorkspaceScope()->create([
            'workspace_id' => $account->workspace_id,
            'connector_account_id' => $account->id,
            'product_variant_id' => $variant->id,
            'external_identifier' => 'ALL-LINKED',
            'trust_origin' => ExternalRecordLinkTrustOrigin::MerchantConfirmed->value,
            'external_record_discriminator' => '1004',
            'established_by_workspace_user_id' => $membership->id,
            'established_at' => now(),
        ]);

        $creatableItems = RemoteCatalogSnapshotItem::withoutWorkspaceScope()
            ->where('workspace_id', $account->workspace_id)
            ->whereIn('remote_identifier', ['1001', '1002', '1003'])
            ->orderBy('id')
            ->get();

        $ids = [];
        foreach ($creatableItems as $item) {
            $this->assertIsInt($item->id);
            $ids[] = (string) $item->id;
        }

        return $ids;
    }
}
