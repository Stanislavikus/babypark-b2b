<?php

namespace Tests\Feature\Sync;

use App\Enums\ExternalRecordLinkTrustOrigin;
use App\Enums\ProductLifecycleStatus;
use App\Enums\RemoteCatalog\RemoteCatalogImportDisposition;
use App\Enums\SyncDataDomain;
use App\Enums\UserRole;
use App\Filament\Pages\Sync\ManageAdobeRemoteCatalog;
use App\Jobs\RemoteCatalog\ApplyRemoteCatalogImportJob;
use App\Models\ConnectorAccount;
use App\Models\ExternalRecordLink;
use App\Models\Product;
use App\Models\RemoteCatalogSnapshotItem;
use App\Models\WorkspaceUser;
use App\Services\Catalog\MasterProductDraftCreator;
use App\Services\Connectors\AdobeRemoteCatalogProjectionService;
use App\Services\Connectors\RemoteCatalogScanService;
use App\Services\ProductImport\ProductImportApplyContext;
use App\Services\RemoteCatalog\Import\RemoteCatalogImportAuthorization;
use App\Services\RemoteCatalog\Import\RemoteCatalogImportBrandResolver;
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
use Filament\Notifications\Notification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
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
            new RemoteCatalogImportBrandResolver($account->workspace),
        );

        $this->assertSame(RemoteCatalogImportRowResult::OUTCOME_CREATED_LINKED, $result->outcome);
        $this->assertDatabaseCount('external_record_links', 1);
        $this->assertDatabaseCount('sync_configuration_product_selections', 0);
        $this->assertSame(['GET'], array_values(array_unique($this->responder->recordedMethods)));
    }

    /**
     * Ambiguous в БД недостижим из-за уникального индекса (workspace_id, sku) под utf8mb4_unicode_ci; покрыто unit-тестом.
     */
    #[Test]
    public function classifier_on_database_covers_seven_dispositions_and_case_insensitive_sku(): void
    {
        $account = $this->createConnectorAccount();
        $workspace = $account->workspace;
        $factory = app(AdobeRemoteCatalogImportLineFactory::class);
        $classifier = app(RemoteCatalogImportClassifier::class);

        [$existsProduct] = $this->createSimpleEntityTrustProduct($workspace, 'CLASS-ACTIVE');
        $this->assertInstanceOf(Product::class, $existsProduct);

        Product::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'onec_guid' => (string) Str::uuid(),
            'sku' => 'CLASS-DRAFT',
            'name' => 'Draft only product sku',
            'is_active' => true,
            'lifecycle_status' => ProductLifecycleStatus::Draft,
        ]);

        Product::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'onec_guid' => (string) Str::uuid(),
            'sku' => 'CLASS-ARCH',
            'name' => 'Archived product',
            'is_active' => false,
            'lifecycle_status' => ProductLifecycleStatus::Archived,
        ]);

        $index = RemoteCatalogImportSkuIndex::build($workspace, [
            'CLASS-ACTIVE',
            'class-active',
            'CLASS-DRAFT',
            'CLASS-ARCH',
            'CLASS-NEW',
        ]);

        $linked = $classifier->classify($factory->fromSnapshotItem($this->syntheticItem('CLASS-LINK', 'simple')), true, $index);
        $unsupported = $classifier->classify($factory->fromSnapshotItem($this->syntheticItem('CFG-1', 'configurable')), false, $index);
        $emptySku = $classifier->classify($factory->fromSnapshotItem($this->syntheticItem('   ', 'simple')), false, $index);
        $creatable = $classifier->classify($factory->fromSnapshotItem($this->syntheticItem('CLASS-NEW', 'simple')), false, $index);
        $exists = $classifier->classify($factory->fromSnapshotItem($this->syntheticItem('CLASS-ACTIVE', 'simple')), false, $index);
        $caseRemote = $classifier->classify($factory->fromSnapshotItem($this->syntheticItem('CLASS-active', 'simple')), false, $index);
        $draft = $classifier->classify($factory->fromSnapshotItem($this->syntheticItem('CLASS-DRAFT', 'simple')), false, $index);
        $archived = $classifier->classify($factory->fromSnapshotItem($this->syntheticItem('CLASS-ARCH', 'simple')), false, $index);

        $this->assertSame(RemoteCatalogImportDisposition::Linked, $linked);
        $this->assertSame(RemoteCatalogImportDisposition::Unsupported, $unsupported);
        $this->assertSame(RemoteCatalogImportDisposition::EmptySku, $emptySku);
        $this->assertSame(RemoteCatalogImportDisposition::Creatable, $creatable);
        $this->assertSame(RemoteCatalogImportDisposition::ExistsInPlatform, $exists);
        $this->assertSame(RemoteCatalogImportDisposition::ExistsInPlatform, $caseRemote);
        $this->assertSame(RemoteCatalogImportDisposition::DraftInPlatform, $draft);
        $this->assertSame(RemoteCatalogImportDisposition::ArchivedInPlatform, $archived);
    }

    #[Test]
    public function import_run_rolls_back_product_on_link_collision_and_surfaces_message(): void
    {
        $account = $this->createConnectorAccount();
        $this->prepareEntityTrustConfiguration($account);
        $actor = $this->createEntityTrustActor($account->workspace);
        $this->grantExactWorkspacePermissions($account->workspace, $actor, [WorkspacePermissions::MANAGE_PRODUCTS]);
        $this->responder->registerProduct('COLLIDE-1', 751, 'simple', ['name' => 'Collide']);
        $item = $this->publishRemoteItem($account, '751', 'COLLIDE-1', 'Collide', 'simple');

        [, $blockingVariant] = $this->createSimpleEntityTrustProduct($account->workspace, 'BLOCKING-SKU');
        $membership = WorkspaceUser::query()
            ->where('workspace_id', $account->workspace_id)
            ->where('user_id', $actor->id)
            ->firstOrFail();
        ExternalRecordLink::withoutWorkspaceScope()->create([
            'workspace_id' => $account->workspace_id,
            'connector_account_id' => $account->id,
            'product_variant_id' => $blockingVariant->id,
            'external_identifier' => 'BLOCKING-SKU',
            'trust_origin' => ExternalRecordLinkTrustOrigin::MerchantConfirmed->value,
            'external_record_discriminator' => '751',
            'established_by_workspace_user_id' => $membership->id,
            'established_at' => now(),
        ]);

        $productCountBefore = Product::withoutWorkspaceScope()->where('workspace_id', $account->workspace_id)->count();

        $result = app(RemoteCatalogImportRowExecutor::class)->execute(
            $actor,
            $account->workspace,
            $account,
            $this->projectionItem($account, $item),
            new RemoteCatalogImportBrandResolver($account->workspace),
        );

        $this->assertSame(RemoteCatalogImportRowResult::OUTCOME_FAILED, $result->outcome);
        $this->assertSame('link_collision', $result->failureCode);
        $this->assertSame(
            'product_channels.remote_catalog.import.result.failed_link_collision',
            $result->messageKey,
        );
        $this->assertSame($productCountBefore, Product::withoutWorkspaceScope()->where('workspace_id', $account->workspace_id)->count());
        $this->assertDatabaseCount('external_record_links', 1);
    }

    #[Test]
    public function import_skips_when_remote_sku_changed_since_snapshot(): void
    {
        $this->assertRemoteChangedAfterMutation(function (ConnectorAccount $account): void {
            $this->responder->renameProductSku('WAS-HERE', 'NOW-HERE');
        }, '761', 'WAS-HERE');
    }

    #[Test]
    public function import_skips_when_remote_type_changed_since_snapshot(): void
    {
        $this->assertRemoteChangedAfterMutation(function (ConnectorAccount $account): void {
            $this->responder->registerProduct('TYPE-1', 762, 'configurable', ['name' => 'Type changed']);
        }, '762', 'TYPE-1');
    }

    #[Test]
    public function import_skips_when_remote_logical_entity_id_changed_since_snapshot(): void
    {
        $this->assertRemoteChangedAfterMutation(function (ConnectorAccount $account): void {
            $this->responder->registerProduct('LOGIC-1', 763, 'simple', ['name' => 'Logic']);
            $this->responder->remapLogicalEntityId('LOGIC-1', 7999);
        }, '763', 'LOGIC-1');
    }

    #[Test]
    public function race_sku_appearing_between_dispatch_and_apply_skips_without_orphan_product(): void
    {
        $account = $this->createConnectorAccount();
        $this->prepareEntityTrustConfiguration($account);
        $actor = $this->createEntityTrustActor($account->workspace);
        $this->grantExactWorkspacePermissions($account->workspace, $actor, [WorkspacePermissions::MANAGE_PRODUCTS]);
        $this->responder->registerProduct('RACE-SKU', 771, 'simple', ['name' => 'Race']);
        $item = $this->publishRemoteItem($account, '771', 'RACE-SKU', 'Race', 'simple');
        $projectionItem = $this->projectionItem($account, $item);

        Queue::fake();
        app(RemoteCatalogImportRunService::class)->dispatchRun($actor, $account->workspace, $account, [(string) $projectionItem->id]);

        app(MasterProductDraftCreator::class)->create($account->workspace, [
            'name' => 'Draft race',
            'sku' => 'race-sku',
            'lifecycle_status' => ProductLifecycleStatus::Draft->value,
        ]);

        app(RemoteCatalogImportRunService::class)->run($actor, $account->workspace, $account);
        $status = app(RemoteCatalogImportRunService::class)->runStatus($account->workspace, $account);

        $this->assertSame('done', $status['status']);
        $this->assertCount(1, $status['rows']);
        $this->assertSame(RemoteCatalogImportRowResult::OUTCOME_SKIPPED_EXISTS, $status['rows'][0]['outcome']);
        $this->assertSame(
            'product_channels.remote_catalog.import.result.already_in_platform',
            $status['rows'][0]['message_key'],
        );
        $this->assertDatabaseCount('external_record_links', 0);
        $this->assertSame(1, Product::withoutWorkspaceScope()->where('workspace_id', $account->workspace_id)->count());
    }

    #[Test]
    public function duplicate_dispatch_of_same_selection_does_not_duplicate_products(): void
    {
        $account = $this->createConnectorAccount();
        $this->prepareEntityTrustConfiguration($account);
        $actor = $this->createEntityTrustActor($account->workspace);
        $this->grantExactWorkspacePermissions($account->workspace, $actor, [WorkspacePermissions::MANAGE_PRODUCTS]);
        $this->responder->registerProduct('DUP-1', 781, 'simple', ['name' => 'Dup']);
        $item = $this->publishRemoteItem($account, '781', 'DUP-1', 'Dup', 'simple');
        $projectionItem = $this->projectionItem($account, $item);
        $id = (string) $projectionItem->id;

        Queue::fake();
        app(RemoteCatalogImportRunService::class)->dispatchRun($actor, $account->workspace, $account, [$id]);
        app(RemoteCatalogImportRunService::class)->run($actor, $account->workspace, $account);
        app(RemoteCatalogImportRunService::class)->clearRun($account->workspace, $account);

        try {
            app(RemoteCatalogImportRunService::class)->dispatchRun($actor, $account->workspace, $account, [$id]);
            $this->fail('Expected not_creatable on second dispatch.');
        } catch (RuntimeException $exception) {
            $this->assertSame(__('product_channels.remote_catalog.import.errors.not_creatable'), $exception->getMessage());
        }

        $this->assertSame(1, Product::withoutWorkspaceScope()->where('workspace_id', $account->workspace_id)->where('sku', 'DUP-1')->count());
        $this->assertDatabaseCount('external_record_links', 1);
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

        Queue::fake();
        app(RemoteCatalogImportRunService::class)->dispatchRun($actor, $account->workspace, $account, [(string) $projectionItem->id]);
        app(RemoteCatalogImportRunService::class)->run($actor, $account->workspace, $account);

        $this->assertSame('done', app(RemoteCatalogImportRunService::class)->runStatus($account->workspace, $account)['status']);
    }

    #[Test]
    public function import_card_filters_and_archived_linked_row_stays_linked_without_skip_copy(): void
    {
        app()->setLocale('uk');
        $account = $this->createConnectorAccount();
        $this->prepareEntityTrustConfiguration($account);
        $actor = $this->createEntityTrustActor($account->workspace);
        $this->grantExactWorkspacePermissions($account->workspace, $actor, [WorkspacePermissions::MANAGE_PRODUCTS]);
        $this->actingAs($actor);

        $this->responder->registerProduct('FILTER-NEW', 811, 'simple', ['name' => 'Filter new']);
        $this->responder->registerProduct('FILTER-LINKED', 812, 'simple', ['name' => 'Filter linked']);

        $filterScan = app(RemoteCatalogScanService::class)->begin(
            $account,
            SyncDataDomain::Products,
            app(AdobeConnectorAccountTargetSnapshotResolver::class)->resolve($account)->toEnvelopeArray(),
            2,
        );
        app(RemoteCatalogScanService::class)->append($filterScan, [
            new RemoteCatalogItemCandidate('811', 'FILTER-NEW', 'Filter new', 'simple'),
            new RemoteCatalogItemCandidate('812', 'FILTER-LINKED', 'Filter linked', 'simple'),
        ]);
        app(RemoteCatalogScanService::class)->publish($filterScan);

        [, $variant] = $this->createSimpleEntityTrustProduct($account->workspace, 'FILTER-LINKED');
        $linkedItem = RemoteCatalogSnapshotItem::withoutWorkspaceScope()
            ->where('workspace_id', $account->workspace_id)
            ->where('remote_identifier', '812')
            ->sole();
        $membership = WorkspaceUser::query()
            ->where('workspace_id', $account->workspace_id)
            ->where('user_id', $actor->id)
            ->firstOrFail();
        ExternalRecordLink::withoutWorkspaceScope()->create([
            'workspace_id' => $account->workspace_id,
            'connector_account_id' => $account->id,
            'product_variant_id' => $variant->id,
            'external_identifier' => 'FILTER-LINKED',
            'trust_origin' => ExternalRecordLinkTrustOrigin::MerchantConfirmed->value,
            'external_record_discriminator' => '812',
            'established_by_workspace_user_id' => $membership->id,
            'established_at' => now(),
        ]);

        $archivedProduct = Product::withoutWorkspaceScope()->findOrFail($variant->product_id);
        $archivedProduct->forceFill([
            'lifecycle_status' => ProductLifecycleStatus::Archived,
            'is_active' => false,
        ])->save();

        $component = Livewire::test(ManageAdobeRemoteCatalog::class, ['account' => $account->id])
            ->call('setRemoteCatalogImportCardFilter', 'needs_action')
            ->assertSet('remoteCatalogImportCardFilter', 'needs_action');
        $needsActionCreatable = $component->instance()->remoteCatalogCreatableCount();
        $this->assertSame(1, $needsActionCreatable);

        Livewire::test(ManageAdobeRemoteCatalog::class, ['account' => $account->id])
            ->call('setRemoteCatalogImportCardFilter', 'linked')
            ->assertSet('remoteCatalogImportCardFilter', 'linked')
            ->assertSee('Filter linked')
            ->assertTableActionHidden('importRemoteProduct', $linkedItem)
            ->assertDontSee('Пропустити')
            ->assertDontSee('Пропущені');

        Livewire::test(ManageAdobeRemoteCatalog::class, ['account' => $account->id])
            ->call('setRemoteCatalogImportCardFilter', null)
            ->assertSet('remoteCatalogImportCardFilter', null);
    }

    #[Test]
    public function start_import_surfaces_snapshot_changed_notification_and_clears_stale_selection(): void
    {
        app()->setLocale('uk');
        $account = $this->createConnectorAccount();
        $this->prepareEntityTrustConfiguration($account);
        $actor = $this->createEntityTrustActor($account->workspace);
        $this->grantExactWorkspacePermissions($account->workspace, $actor, [WorkspacePermissions::MANAGE_PRODUCTS]);
        $this->actingAs($actor);
        $this->responder->registerProduct('LW-STALE-1', 831, 'simple', ['name' => 'Stale row']);
        $staleItem = $this->publishRemoteItem($account, '831', 'LW-STALE-1', 'Stale row', 'simple');
        $staleId = (string) $staleItem->id;

        Queue::fake();

        $component = Livewire::test(ManageAdobeRemoteCatalog::class, ['account' => $account->id])
            ->call('openRemoteCatalogImportDialog', $staleId)
            ->assertSet('remoteCatalogImportSelection', [$staleId]);

        $this->responder->registerProduct('LW-STALE-NEW', 832, 'simple', ['name' => 'Fresh scan only']);
        $this->publishRemoteItem($account, '832', 'LW-STALE-NEW', 'Fresh scan only', 'simple');

        $component
            ->call('startRemoteCatalogImport')
            ->assertNotified(
                Notification::make()
                    ->danger()
                    ->title(__('product_channels.remote_catalog.import.errors.title'))
                    ->body(__('product_channels.remote_catalog.import.errors.snapshot_changed')),
            )
            ->assertSet('remoteCatalogImportWizard', 'closed')
            ->assertSet('remoteCatalogImportSelection', []);

        $this->assertSame('none', app(RemoteCatalogImportRunService::class)->runStatus($account->workspace, $account)['status']);
    }

    #[Test]
    public function second_start_import_while_run_is_active_keeps_wizard_running_and_first_selection(): void
    {
        app()->setLocale('uk');
        $account = $this->createConnectorAccount();
        $this->prepareEntityTrustConfiguration($account);
        $actor = $this->createEntityTrustActor($account->workspace);
        $this->grantExactWorkspacePermissions($account->workspace, $actor, [WorkspacePermissions::MANAGE_PRODUCTS]);
        $this->actingAs($actor);
        $this->responder->registerProduct('LW-RUN-A', 841, 'simple', ['name' => 'Run A']);
        $this->responder->registerProduct('LW-RUN-B', 842, 'simple', ['name' => 'Run B']);
        $scan = app(RemoteCatalogScanService::class)->begin(
            $account,
            SyncDataDomain::Products,
            app(AdobeConnectorAccountTargetSnapshotResolver::class)->resolve($account)->toEnvelopeArray(),
            2,
        );
        app(RemoteCatalogScanService::class)->append($scan, [
            new RemoteCatalogItemCandidate('841', 'LW-RUN-A', 'Run A', 'simple'),
            new RemoteCatalogItemCandidate('842', 'LW-RUN-B', 'Run B', 'simple'),
        ]);
        app(RemoteCatalogScanService::class)->publish($scan);
        $itemA = RemoteCatalogSnapshotItem::withoutWorkspaceScope()
            ->where('workspace_id', $account->workspace_id)
            ->where('remote_identifier', '841')
            ->sole();
        $itemB = RemoteCatalogSnapshotItem::withoutWorkspaceScope()
            ->where('workspace_id', $account->workspace_id)
            ->where('remote_identifier', '842')
            ->sole();

        Queue::fake();

        $component = Livewire::test(ManageAdobeRemoteCatalog::class, ['account' => $account->id])
            ->call('openRemoteCatalogImportDialog', (string) $itemA->id)
            ->call('openRemoteCatalogImportPreview')
            ->call('startRemoteCatalogImport')
            ->assertSet('remoteCatalogImportWizard', 'running');

        $firstItemIds = Cache::get('remote-catalog-import:state:'.$account->workspace_id.':'.$account->id)['item_ids'] ?? null;
        $this->assertSame([(string) $itemA->id], $firstItemIds);

        $component
            ->set('remoteCatalogImportSelection', [(string) $itemB->id])
            ->call('startRemoteCatalogImport')
            ->assertNotified(
                Notification::make()
                    ->warning()
                    ->title(__('product_channels.remote_catalog.import.errors.title'))
                    ->body(__('product_channels.remote_catalog.import.errors.running')),
            )
            ->assertSet('remoteCatalogImportWizard', 'running');

        $afterItemIds = Cache::get('remote-catalog-import:state:'.$account->workspace_id.':'.$account->id)['item_ids'] ?? null;
        $this->assertSame($firstItemIds, $afterItemIds);
    }

    #[Test]
    public function start_import_from_livewire_queues_job_and_sets_running_status(): void
    {
        $account = $this->createConnectorAccount();
        $this->prepareEntityTrustConfiguration($account);
        $actor = $this->createEntityTrustActor($account->workspace);
        $this->grantExactWorkspacePermissions($account->workspace, $actor, [WorkspacePermissions::MANAGE_PRODUCTS]);
        $this->actingAs($actor);
        $this->responder->registerProduct('LW-START', 851, 'simple', ['name' => 'Start row']);
        $item = $this->publishRemoteItem($account, '851', 'LW-START', 'Start row', 'simple');

        Queue::fake();

        Livewire::test(ManageAdobeRemoteCatalog::class, ['account' => $account->id])
            ->call('openRemoteCatalogImportDialog', (string) $item->id)
            ->call('startRemoteCatalogImport')
            ->assertSet('remoteCatalogImportWizard', 'running');

        $this->assertSame('running', app(RemoteCatalogImportRunService::class)->runStatus($account->workspace, $account)['status']);
        Queue::assertPushed(ApplyRemoteCatalogImportJob::class);
    }

    #[Test]
    public function start_import_does_not_swallow_unexpected_runtime_exceptions_from_dispatch(): void
    {
        app()->setLocale('uk');
        $account = $this->createConnectorAccount();
        $this->prepareEntityTrustConfiguration($account);
        $actor = $this->createEntityTrustActor($account->workspace);
        $this->grantExactWorkspacePermissions($account->workspace, $actor, [WorkspacePermissions::MANAGE_PRODUCTS]);
        $this->actingAs($actor);
        $this->responder->registerProduct('LW-BOOM', 861, 'simple', ['name' => 'Boom row']);
        $item = $this->publishRemoteItem($account, '861', 'LW-BOOM', 'Boom row', 'simple');

        Queue::fake();

        $component = Livewire::test(ManageAdobeRemoteCatalog::class, ['account' => $account->id])
            ->call('openRemoteCatalogImportDialog', (string) $item->id)
            ->assertSet('remoteCatalogImportWizard', 'dialog');

        $projection = \Mockery::mock(app(AdobeRemoteCatalogProjectionService::class))->makePartial();
        $projection->shouldReceive('currentSnapshot')
            ->andThrow(new RuntimeException('SQLSTATE[HY000] boom'));
        $this->app->instance(AdobeRemoteCatalogProjectionService::class, $projection);

        $propagatedBoom = false;
        try {
            $component->call('startRemoteCatalogImport');
        } catch (RuntimeException $exception) {
            if ($exception->getMessage() === 'SQLSTATE[HY000] boom') {
                $propagatedBoom = true;
            } else {
                throw $exception;
            }
        }

        $this->assertTrue($propagatedBoom, 'SQLSTATE[HY000] boom should propagate from startRemoteCatalogImport.');

        Notification::assertNotNotified(
            Notification::make()
                ->danger()
                ->title(__('product_channels.remote_catalog.import.errors.title'))
                ->body('SQLSTATE[HY000] boom'),
        );

        $component->assertSet('remoteCatalogImportWizard', 'dialog');
        $component->assertSet('remoteCatalogImportSelection', [(string) $item->id]);
    }

    #[Test]
    public function import_requires_manage_products_on_server_actions(): void
    {
        $account = $this->createConnectorAccount();
        $this->prepareEntityTrustConfiguration($account);
        $actor = $this->createStaffUser(UserRole::Manager);
        $this->grantExactWorkspacePermissions($account->workspace, $actor, [
            WorkspacePermissions::MANAGE_SYNC_CONFIGURATIONS,
            WorkspacePermissions::RUN_SYNC_LIVE,
            WorkspacePermissions::VIEW_CONNECTOR_ACCOUNTS,
        ]);
        $this->actingAs($actor);
        $this->responder->registerProduct('PERM-1', 821, 'simple', ['name' => 'Perm']);
        $item = $this->publishRemoteItem($account, '821', 'PERM-1', 'Perm', 'simple');

        $this->assertFalse(app(RemoteCatalogImportAuthorization::class)->canImport($actor, $account->workspace));

        Livewire::test(ManageAdobeRemoteCatalog::class, ['account' => $account->id])
            ->call('openRemoteCatalogImportDialog', (string) $item->id)
            ->assertForbidden();

        Livewire::test(ManageAdobeRemoteCatalog::class, ['account' => $account->id])
            ->set('remoteCatalogImportSelection', [(string) $item->id])
            ->call('startRemoteCatalogImport')
            ->assertForbidden();
    }

    #[Test]
    public function livewire_import_wizard_shows_uk_strings_and_disabled_soon_checkboxes(): void
    {
        app()->setLocale('uk');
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
            ->assertSee(__('product_channels.remote_catalog.import.dialog.heading'))
            ->assertSee(__('product_channels.remote_catalog.import.dialog.field_core'))
            ->assertSee(__('product_channels.remote_catalog.import.dialog.soon'))
            ->assertSeeHtml('<input type="checkbox" checked disabled')
            ->assertSeeHtml('<input type="checkbox" disabled />')
            ->assertDontSee('Пропустити')
            ->call('openRemoteCatalogImportPreview')
            ->assertSet('remoteCatalogImportWizard', 'preview')
            ->assertSee(__('product_channels.remote_catalog.import.preview.heading'))
            ->assertSee(__('product_channels.remote_catalog.import.preview.action_create'));
    }

    #[Test]
    public function file_import_draft_same_sku_shows_draft_badge_without_import_button(): void
    {
        app()->setLocale('uk');
        $account = $this->createConnectorAccount();
        $this->prepareEntityTrustConfiguration($account);
        $actor = $this->createEntityTrustActor($account->workspace);
        $this->grantExactWorkspacePermissions($account->workspace, $actor, [WorkspacePermissions::MANAGE_PRODUCTS]);
        $this->actingAs($actor);

        app(MasterProductDraftCreator::class)->create($account->workspace, [
            'name' => 'File draft',
            'sku' => 'FILE-DRAFT-SKU',
            'lifecycle_status' => ProductLifecycleStatus::Draft->value,
        ]);

        $item = $this->publishRemoteItem($account, '931', 'FILE-DRAFT-SKU', 'Remote draft twin', 'simple');

        Livewire::test(ManageAdobeRemoteCatalog::class, ['account' => $account->id])
            ->assertSee(__('product_channels.remote_catalog.import.disposition.draft_in_platform'))
            ->assertTableActionHidden('importRemoteProduct', $item)
            ->assertTableActionHidden('linkMasterProductPrimary', $item);
    }

    #[Test]
    public function product_import_apply_context_sku_exists_aligns_with_classifier(): void
    {
        $account = $this->createConnectorAccount();
        $workspace = $account->workspace;
        $factory = app(AdobeRemoteCatalogImportLineFactory::class);
        $classifier = app(RemoteCatalogImportClassifier::class);

        [$activeProduct] = $this->createSimpleEntityTrustProduct($workspace, 'ALIGN-ACTIVE');

        app(MasterProductDraftCreator::class)->create($workspace, [
            'name' => 'Align draft',
            'sku' => 'ALIGN-DRAFT',
            'lifecycle_status' => ProductLifecycleStatus::Draft->value,
        ]);

        Product::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'onec_guid' => (string) Str::uuid(),
            'sku' => 'ALIGN-ARCH',
            'name' => 'Align archived',
            'is_active' => false,
            'lifecycle_status' => ProductLifecycleStatus::Archived,
        ]);

        Product::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'onec_guid' => (string) Str::uuid(),
            'sku' => 'product-only-sku',
            'name' => 'Product sku only',
            'is_active' => true,
        ]);

        $context = new ProductImportApplyContext($workspace, []);

        $index = RemoteCatalogImportSkuIndex::build($workspace, [
            'align-active',
            'ALIGN-DRAFT',
            'ALIGN-ARCH',
            'product-only-sku',
            'PRODUCT-ONLY-SKU',
        ]);

        foreach (['align-active', 'ALIGN-DRAFT', 'align-arch', 'product-only-sku', 'PRODUCT-ONLY-SKU'] as $sku) {
            $this->assertTrue($context->skuExists($sku), $sku);
            $disposition = $classifier->classify($factory->fromSnapshotItem($this->syntheticItem($sku, 'simple')), false, $index);
            $this->assertNotSame(
                RemoteCatalogImportDisposition::Creatable,
                $disposition,
                'SKU '.$sku.' should not be creatable',
            );
        }

        $this->assertInstanceOf(Product::class, $activeProduct);
    }

    #[Test]
    public function manage_adobe_remote_catalog_table_query_count_is_stable_for_per_page(): void
    {
        $account = $this->createConnectorAccount();
        $this->prepareEntityTrustConfiguration($account);
        $actor = $this->createEntityTrustActor($account->workspace);
        $this->grantExactWorkspacePermissions($account->workspace, $actor, [WorkspacePermissions::MANAGE_PRODUCTS]);

        $candidates = [];
        for ($i = 1; $i <= 20; $i++) {
            $this->responder->registerProduct('BULK-'.$i, 9000 + $i, 'simple', ['name' => 'Bulk '.$i]);
            $candidates[] = new RemoteCatalogItemCandidate(
                (string) (9000 + $i),
                'BULK-'.$i,
                'Bulk '.$i,
                'simple',
            );
        }
        $scan = app(RemoteCatalogScanService::class)->begin(
            $account,
            SyncDataDomain::Products,
            app(AdobeConnectorAccountTargetSnapshotResolver::class)->resolve($account)->toEnvelopeArray(),
            20,
        );
        app(RemoteCatalogScanService::class)->append($scan, $candidates);
        app(RemoteCatalogScanService::class)->publish($scan);

        session()->put('tables.'.md5(ManageAdobeRemoteCatalog::class).'_per_page', 20);

        $twenty = $this->countQueriesForRemoteCatalogRender($account, $actor);

        $moreCandidates = $candidates;
        for ($i = 21; $i <= 100; $i++) {
            $this->responder->registerProduct('BULK-'.$i, 9000 + $i, 'simple', ['name' => 'Bulk '.$i]);
            $moreCandidates[] = new RemoteCatalogItemCandidate(
                (string) (9000 + $i),
                'BULK-'.$i,
                'Bulk '.$i,
                'simple',
            );
        }
        $fullScan = app(RemoteCatalogScanService::class)->begin(
            $account,
            SyncDataDomain::Products,
            app(AdobeConnectorAccountTargetSnapshotResolver::class)->resolve($account)->toEnvelopeArray(),
            100,
        );
        app(RemoteCatalogScanService::class)->append($fullScan, $moreCandidates);
        app(RemoteCatalogScanService::class)->publish($fullScan);

        $hundred = $this->countQueriesForRemoteCatalogRender($account, $actor);

        $this->assertLessThanOrEqual(12, abs($twenty - $hundred));
    }

    #[Test]
    public function unexpected_row_failure_writes_warning_log(): void
    {
        Event::fake([MessageLogged::class]);
        $account = $this->createConnectorAccount();
        $this->prepareEntityTrustConfiguration($account);
        $actor = $this->createEntityTrustActor($account->workspace);
        $this->grantExactWorkspacePermissions($account->workspace, $actor, [WorkspacePermissions::MANAGE_PRODUCTS]);

        Product::creating(function (): void {
            throw new RuntimeException('synthetic unexpected');
        });

        $this->responder->registerProduct('LOG-1', 951, 'simple', ['name' => 'Log']);
        $item = $this->publishRemoteItem($account, '951', 'LOG-1', 'Log', 'simple');

        $result = app(RemoteCatalogImportRowExecutor::class)->execute(
            $actor,
            $account->workspace,
            $account,
            $this->projectionItem($account, $item),
            new RemoteCatalogImportBrandResolver($account->workspace),
        );

        $this->assertSame(RemoteCatalogImportRowResult::OUTCOME_FAILED, $result->outcome);
        $this->assertSame('unexpected', $result->failureCode);
        Event::assertDispatched(MessageLogged::class, function (MessageLogged $event): bool {
            return $event->level === 'warning'
                && $event->message === 'remote_catalog_import.row_failed'
                && ($event->context['failure_code'] ?? null) === 'unexpected';
        });
    }

    private function assertRemoteChangedAfterMutation(callable $mutate, string $remoteId, string $sku): void
    {
        $account = $this->createConnectorAccount();
        $this->prepareEntityTrustConfiguration($account);
        $actor = $this->createEntityTrustActor($account->workspace);
        $this->grantExactWorkspacePermissions($account->workspace, $actor, [WorkspacePermissions::MANAGE_PRODUCTS]);
        $this->responder->registerProduct($sku, (int) $remoteId, 'simple', ['name' => 'Remote snapshot']);
        $item = $this->publishRemoteItem($account, $remoteId, $sku, 'Remote snapshot', 'simple');
        $mutate($account);

        $productCountBefore = Product::withoutWorkspaceScope()->where('workspace_id', $account->workspace_id)->count();

        $result = app(RemoteCatalogImportRowExecutor::class)->execute(
            $actor,
            $account->workspace,
            $account,
            $this->projectionItem($account, $item),
            new RemoteCatalogImportBrandResolver($account->workspace),
        );

        $this->assertSame(RemoteCatalogImportRowResult::OUTCOME_SKIPPED_REMOTE_CHANGED, $result->outcome);
        $this->assertSame('remote_changed', $result->failureCode);
        $this->assertSame($productCountBefore, Product::withoutWorkspaceScope()->where('workspace_id', $account->workspace_id)->count());
        $this->assertDatabaseCount('external_record_links', 0);
    }

    private function countQueriesForRemoteCatalogRender(ConnectorAccount $account, $actor): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();

        Livewire::actingAs($actor)
            ->test(ManageAdobeRemoteCatalog::class, ['account' => $account->id]);

        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }

    private function syntheticItem(string $sku, string $type = 'simple'): RemoteCatalogSnapshotItem
    {
        $item = new RemoteCatalogSnapshotItem;
        $item->forceFill([
            'sku' => $sku,
            'name' => 'Synthetic',
            'remote_type' => $type,
            'remote_identifier' => '123',
        ]);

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
