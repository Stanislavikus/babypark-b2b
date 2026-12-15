<?php

namespace Tests\Feature\Sync;

use App\Enums\ProductLifecycleStatus;
use App\Enums\RemoteCatalog\RemoteCatalogImportDisposition;
use App\Enums\SyncDataDomain;
use App\Filament\Pages\Sync\ManageAdobeRemoteCatalog;
use App\Models\ConnectorAccount;
use App\Models\Product;
use App\Models\RemoteCatalogSnapshotItem;
use App\Services\Catalog\MasterProductDraftCreator;
use App\Services\Connectors\AdobeRemoteCatalogProjectionService;
use App\Services\Connectors\RemoteCatalogScanService;
use App\Services\RemoteCatalog\Import\RemoteCatalogImportClassifier;
use App\Services\RemoteCatalog\Import\RemoteCatalogImportRowExecutor;
use App\Services\RemoteCatalog\Import\RemoteCatalogImportRunService;
use App\Services\RemoteCatalog\Import\RemoteCatalogImportSkuIndex;
use App\Services\Sync\EntityTrust\AdobeProductEntityTrustIntentResolver;
use App\Services\Sync\SyncConfigurationLookupService;
use App\Support\Connectors\AdobePaaS\EntityTrust\AdobeConnectorAccountTargetSnapshotResolver;
use App\Support\Connectors\RemoteCatalog\RemoteCatalogItemCandidate;
use App\Support\RemoteCatalog\Import\AdobeRemoteCatalogImportLineFactory;
use App\Support\RemoteCatalog\Import\RemoteCatalogImportRowResult;
use App\Support\Sync\EntityTrust\Exceptions\EntityTrustException;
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
use Tests\Support\Sync\EntityTrust\EntityTrustAdobeTransportResponder;
use Tests\TestCase;

class RemoteCatalogImportTest extends TestCase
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
    public function draft_name_and_sku_fails_entity_trust_intent_resolver(): void
    {
        $account = $this->createConnectorAccount();
        $this->prepareEntityTrustConfiguration($account);
        $product = app(MasterProductDraftCreator::class)->create($account->workspace, [
            'name' => 'Fresh draft',
            'sku' => 'INTENT-BLOCK-SKU',
            'lifecycle_status' => ProductLifecycleStatus::Draft->value,
        ]);
        $configuration = app(SyncConfigurationLookupService::class)->findProductsDefaultContext($account);
        $this->assertNotNull($configuration);

        try {
            app(AdobeProductEntityTrustIntentResolver::class)->resolve($configuration, $product, null, false);
            $this->fail('Expected accountConfigurationNotCurrent.');
        } catch (EntityTrustException $exception) {
            $this->assertSame('account_configuration_not_current', $exception->reason->value);
        }
    }

    #[Test]
    public function import_creates_draft_product_link_without_channel_selection_or_post_http(): void
    {
        $account = $this->createConnectorAccount();
        $this->prepareEntityTrustConfiguration($account);
        $actor = $this->createEntityTrustActor($account->workspace);
        $this->grantExactWorkspacePermissions($account->workspace, $actor, [WorkspacePermissions::MANAGE_PRODUCTS]);
        $this->responder->registerProduct('IMPORT-1', 701, 'simple', ['name' => 'Import me']);
        $item = $this->publishRemoteItem($account, '701', 'IMPORT-1', 'Import me', 'simple');

        $result = app(RemoteCatalogImportRowExecutor::class)->execute(
            $actor,
            $account->workspace,
            $account,
            $this->projectionItem($account, $item),
        );

        $this->assertSame(RemoteCatalogImportRowResult::OUTCOME_CREATED_LINKED, $result->outcome);
        $this->assertDatabaseCount('external_record_links', 1);
        $this->assertDatabaseCount('sync_configuration_product_selections', 0);
        $this->assertSame(['GET'], array_values(array_unique($this->responder->recordedMethods)));
    }

    #[Test]
    public function import_run_service_marks_done_after_run(): void
    {
        $account = $this->createConnectorAccount();
        $this->prepareEntityTrustConfiguration($account);
        $actor = $this->createEntityTrustActor($account->workspace);
        $this->grantExactWorkspacePermissions($account->workspace, $actor, [WorkspacePermissions::MANAGE_PRODUCTS]);
        $this->responder->registerProduct('RUN-1', 801, 'simple', ['name' => 'Run import']);
        $item = $this->publishRemoteItem($account, '801', 'RUN-1', 'Run import', 'simple');
        $projectionItem = $this->projectionItem($account, $item);

        app(RemoteCatalogImportRunService::class)->dispatchRun($actor, $account->workspace, $account, [(string) $projectionItem->id]);
        app(RemoteCatalogImportRunService::class)->run($actor, $account->workspace, $account);

        $this->assertSame('done', app(RemoteCatalogImportRunService::class)->runStatus($account->workspace, $account)['status']);
    }

    #[Test]
    public function classifier_integration_with_database_skus(): void
    {
        $account = $this->createConnectorAccount();
        [$product] = $this->createSimpleEntityTrustProduct($account->workspace, 'CLASSIFY-EXISTS');
        $this->assertInstanceOf(Product::class, $product);
        $index = RemoteCatalogImportSkuIndex::build($account->workspace, ['CLASSIFY-EXISTS', 'CLASSIFY-NEW']);
        $factory = app(AdobeRemoteCatalogImportLineFactory::class);
        $classifier = app(RemoteCatalogImportClassifier::class);

        $exists = $classifier->classify($factory->fromSnapshotItem($this->syntheticItem('CLASSIFY-EXISTS')), false, $index);
        $creatable = $classifier->classify($factory->fromSnapshotItem($this->syntheticItem('CLASSIFY-NEW')), false, $index);

        $this->assertSame(RemoteCatalogImportDisposition::ExistsInPlatform, $exists);
        $this->assertSame(RemoteCatalogImportDisposition::Creatable, $creatable);
    }

    #[Test]
    public function livewire_import_wizard_shows_soon_label_without_skip_copy(): void
    {
        $account = $this->createConnectorAccount();
        $this->prepareEntityTrustConfiguration($account);
        $actor = $this->createEntityTrustActor($account->workspace);
        $this->grantExactWorkspacePermissions($account->workspace, $actor, [WorkspacePermissions::MANAGE_PRODUCTS]);
        $this->actingAs($actor);
        $this->responder->registerProduct('UI-IMPORT', 901, 'simple', ['name' => 'UI Import']);
        $item = $this->publishRemoteItem($account, '901', 'UI-IMPORT', 'UI Import', 'simple');

        Livewire::test(ManageAdobeRemoteCatalog::class, ['account' => $account->id])
            ->call('openRemoteCatalogImportDialog', (string) $item->id)
            ->assertSet('remoteCatalogImportWizard', 'dialog')
            ->assertSee(__('product_channels.remote_catalog.import.dialog.soon'))
            ->assertDontSee('Пропустити');
    }

    private function syntheticItem(string $sku): RemoteCatalogSnapshotItem
    {
        $item = new RemoteCatalogSnapshotItem;
        $item->forceFill(['sku' => $sku, 'name' => 'Synthetic', 'remote_type' => 'simple', 'remote_identifier' => '123']);

        return $item;
    }

    private function projectionItem(ConnectorAccount $account, RemoteCatalogSnapshotItem $item): RemoteCatalogSnapshotItem
    {
        $snapshot = app(AdobeRemoteCatalogProjectionService::class)->currentSnapshot($account);

        return app(AdobeRemoteCatalogProjectionService::class)->itemsQuery($account, $snapshot)->whereKey($item->id)->firstOrFail();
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
