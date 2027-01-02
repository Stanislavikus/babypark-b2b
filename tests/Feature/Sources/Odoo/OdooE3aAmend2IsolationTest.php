<?php

namespace Tests\Feature\Sources\Odoo;

use App\Enums\ConnectorAccountConnectionStatus;
use App\Enums\PriceListItemStatus;
use App\Enums\PriceListStatus;
use App\Enums\SyncConfigurationOperationalState;
use App\Enums\SyncDataDomain;
use App\Enums\SyncLiveOutcome;
use App\Enums\SyncPreviewOutcome;
use App\Enums\SyncRunMode;
use App\Enums\SyncRunStatus;
use App\Enums\SyncSemanticOperation;
use App\Enums\UserRole;
use App\Jobs\Connectors\SyncLiveRunJob;
use App\Jobs\Sources\PushOdooStatusJob;
use App\Models\AdobeProductAttributeSet;
use App\Models\AdobeProductCategory;
use App\Models\AdobeProductCategoryOverride;
use App\Models\AdobeProductTypeAttributeSetDefault;
use App\Models\Category;
use App\Models\ConnectorAccount;
use App\Models\ConnectorCategoryMapping;
use App\Models\PriceList;
use App\Models\PriceListItem;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\SyncConfiguration;
use App\Models\SyncRun;
use App\Models\SyncRunItem;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Connectors\ConnectorDiscoverySourceResolver;
use App\Services\Sources\Odoo\Write\OdooPushStatusScheduler;
use App\Services\Sources\Odoo\Write\OdooStatusWriteBackService;
use App\Services\Sources\Odoo\Write\OdooWriteBackSaasUrlResolver;
use App\Services\Sync\CreateSyncConfigurationInput;
use App\Services\Sync\FieldMappingMutationService;
use App\Services\Sync\ProductChannelSelectionService;
use App\Services\Sync\ProductMagentoClassificationEditor;
use App\Services\Sync\SyncConfigurationService;
use App\Services\Sync\SyncPreviewConfigurationSnapshotBuilder;
use App\Services\Sync\SyncProductSelectionService;
use App\Support\Connectors\AdobePaaS\AdobeProductExportLiveCapability;
use App\Support\Connectors\AdobePaaS\AdobeProductExportLiveRuntimeReadiness;
use App\Support\Connectors\Transport\ConnectorHttpResult;
use App\Support\Connectors\Transport\ConnectorHttpTransport;
use App\Support\Sync\ConnectorExecutionConfiguration;
use App\Support\Sync\Live\ConnectorLiveRuntimeReadiness;
use App\Support\Sync\Live\SyncLiveConnectorCapability;
use App\Support\Sync\Live\SyncLiveConnectorCapabilityResolver;
use App\Support\Sync\Live\SyncLiveConsequentialWriteGate;
use App\Support\Sync\Live\SyncLiveProductExecutionResult;
use App\Support\Sync\Preview\ProductExecutionAggregate;
use App\Support\Sync\Preview\ProductExecutionAggregateBuilder;
use App\Support\Sync\SyncExternalContext;
use App\Support\Workspace\WorkspacePermissions;
use Database\Seeders\ConnectorFoundationSeeder;
use Database\Seeders\WorkspaceRbacPermissionSeeder;
use Database\Seeders\WorkspaceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\Concerns\ConfiguresSyncSupportProfiles;
use Tests\Concerns\CreatesConnectorAccountFixtures;
use Tests\Concerns\InteractsWithFieldMappingFixtures;
use Tests\Support\Connectors\RecordingConnectorHttpTransport;
use Tests\Support\CreatesOdooWriteReadyFixtures;
use Tests\Support\ThrowingOdooStatusBusDispatcher;
use Tests\TestCase;

/**
 * E-3a AMEND 2 (A1, A2, B1, B2): Odoo status write-back must never break Magento export or classification saves.
 */
final class OdooE3aAmend2IsolationTest extends TestCase
{
    use ConfiguresSyncSupportProfiles;
    use CreatesConnectorAccountFixtures;
    use CreatesOdooWriteReadyFixtures;
    use InteractsWithFieldMappingFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(WorkspaceSeeder::class);
        $this->seed(ConnectorFoundationSeeder::class);
        $this->seed(WorkspaceRbacPermissionSeeder::class);
        $this->seedFieldDefinitions();
    }

    // ---------------------------------------------------------------------
    // B1. SyncLiveRunJob
    // ---------------------------------------------------------------------

    #[Test]
    public function live_run_queues_exactly_one_status_job_per_synchronized_product_only(): void
    {
        Queue::fake();
        $run = $this->preparedLiveRunWithOdooProducts([
            'SYNC-A' => SyncLiveOutcome::Synchronized,
            'NOTAPPLIED-B' => SyncLiveOutcome::NotApplied,
            'SYNC-C' => SyncLiveOutcome::Synchronized,
            'PARTIAL-D' => SyncLiveOutcome::Partial,
            'AMBIGUOUS-E' => SyncLiveOutcome::Ambiguous,
        ], $products);

        $this->runLiveJob($run);

        $this->assertSame(SyncRunStatus::Completed, $run->fresh()->status);
        $this->assertSame(5, SyncRunItem::withoutWorkspaceScope()->where('sync_run_id', $run->id)->count());

        Queue::assertPushed(PushOdooStatusJob::class, 2);
        $queuedProductIds = Queue::pushed(PushOdooStatusJob::class)
            ->map(static fn (PushOdooStatusJob $job): int => $job->productId)
            ->sort()
            ->values()
            ->all();

        $expected = [(int) $products['SYNC-A']->id, (int) $products['SYNC-C']->id];
        sort($expected);
        $this->assertSame($expected, $queuedProductIds, 'one job per synchronized product, with that product id');
        $this->assertSame(count($queuedProductIds), count(array_unique($queuedProductIds)), 'never two jobs for one product');
    }

    #[Test]
    public function live_run_completes_and_processes_every_product_when_status_scheduling_throws(): void
    {
        Queue::fake();
        Exceptions::fake();
        $run = $this->preparedLiveRunWithOdooProducts([
            'SYNC-A' => SyncLiveOutcome::Synchronized,
            'SYNC-B' => SyncLiveOutcome::Synchronized,
            'NOTAPPLIED-C' => SyncLiveOutcome::NotApplied,
            'SYNC-D' => SyncLiveOutcome::Synchronized,
        ], $products);
        $dispatcher = ThrowingOdooStatusBusDispatcher::install($this->app, new RuntimeException('queue backend is down'));

        $this->runLiveJob($run);

        $this->assertSame(SyncRunStatus::Completed, $run->fresh()->status, 'Magento run must not fail because of Odoo');
        $this->assertSame(4, SyncRunItem::withoutWorkspaceScope()->where('sync_run_id', $run->id)->count());
        $this->assertSame(3, $dispatcher->failedDispatches, 'scheduling was attempted for each synchronized product');
        Queue::assertNothingPushed();
        Exceptions::assertReported(static fn (RuntimeException $e): bool => $e->getMessage() === 'queue backend is down');
        $this->assertCount(3, collect(Exceptions::reported())->filter(
            static fn (\Throwable $e): bool => $e->getMessage() === 'queue backend is down',
        ));
    }

    // ---------------------------------------------------------------------
    // A1. Scheduler never throws
    // ---------------------------------------------------------------------

    #[Test]
    public function scheduler_swallows_and_reports_any_throwable_including_errors(): void
    {
        Exceptions::fake();
        $workspace = $this->defaultWorkspace();
        $ready = $this->createOdooWriteReadySource([501]);
        $product = $this->createPlainProduct($workspace, 'SCHED-ERR');
        $this->linkProductToOdooTemplate($ready['source'], $product, 501);
        ThrowingOdooStatusBusDispatcher::install($this->app, new \TypeError('boom as Error, not Exception'));

        app(OdooPushStatusScheduler::class)->scheduleIfEligible($product);

        Exceptions::assertReported(\TypeError::class);
    }

    #[Test]
    public function scheduler_reports_failure_when_product_lookup_by_id_blows_up_inside_it(): void
    {
        Exceptions::fake();
        $workspace = $this->defaultWorkspace();
        $ready = $this->createOdooWriteReadySource([502]);
        $product = $this->createPlainProduct($workspace, 'SCHED-ID');
        $this->linkProductToOdooTemplate($ready['source'], $product, 502);
        ThrowingOdooStatusBusDispatcher::install($this->app, new RuntimeException('dispatch failed'));

        // by id (the SyncLiveRunJob call shape), not by model (the classification editor call shape)
        app(OdooPushStatusScheduler::class)->scheduleIfEligible((int) $product->id);

        Exceptions::assertReported(RuntimeException::class);
    }

    #[Test]
    public function scheduler_still_dispatches_one_job_when_eligible_and_nothing_fails(): void
    {
        Queue::fake();
        $workspace = $this->defaultWorkspace();
        $ready = $this->createOdooWriteReadySource([503]);
        $product = $this->createPlainProduct($workspace, 'SCHED-OK');
        $this->linkProductToOdooTemplate($ready['source'], $product, 503);

        app(OdooPushStatusScheduler::class)->scheduleIfEligible($product);

        Queue::assertPushed(PushOdooStatusJob::class, 1);
    }

    // ---------------------------------------------------------------------
    // A2. PushOdooStatusJob reports, does not rethrow, does not retry
    // ---------------------------------------------------------------------

    #[Test]
    public function push_status_job_reports_the_error_and_does_not_rethrow_or_retry(): void
    {
        Exceptions::fake();
        config(['app.url' => 'https://cabinet.example']);
        $workspace = $this->defaultWorkspace();
        $ready = $this->createOdooWriteReadySource([504]);
        $product = $this->createPlainProduct($workspace, 'JOB-ERR');
        $this->linkProductToOdooTemplate($ready['source'], $product, 504);
        $this->placeInMagento($product, $this->createConnectorAccount(), ['10' => 'Інструменти']);

        // pushAutomated() has an un-guarded path up to the Odoo call: make it blow up there, once.
        $calls = new \ArrayObject;
        $this->app->bind(OdooWriteBackSaasUrlResolver::class, static fn () => new class($calls) extends OdooWriteBackSaasUrlResolver
        {
            public function __construct(private readonly \ArrayObject $calls) {}

            public function absoluteProductViewUrl(Product $product): ?string
            {
                $this->calls[] = $product->id;

                throw new RuntimeException('saas url resolver exploded');
            }
        });

        $job = new PushOdooStatusJob((int) $product->id);
        $job->handle(app(OdooStatusWriteBackService::class));

        $this->assertCount(1, $calls, 'the job body ran exactly once: no internal retry loop was added');
        Exceptions::assertReported(static fn (RuntimeException $e): bool => $e->getMessage() === 'saas url resolver exploded');
        $this->assertFalse(property_exists(PushOdooStatusJob::class, 'tries'), 'no retry policy on top of the existing job');
    }

    // ---------------------------------------------------------------------
    // B2. ProductMagentoClassificationEditor::apply
    // ---------------------------------------------------------------------

    #[Test]
    public function category_change_queues_exactly_one_status_job_and_an_unchanged_resave_queues_none(): void
    {
        Queue::fake();
        [$editor, $actor, $workspace, $product, $account] = $this->classificationFixture();

        // automatic ['12'] -> override ['13']: a real change
        $editor->apply($actor, $workspace, $product, $this->classificationPayload($account, 'override', ['13']));
        Queue::assertPushed(PushOdooStatusJob::class, 1);
        $this->assertSame((int) $product->id, Queue::pushed(PushOdooStatusJob::class)->first()->productId);

        // ShouldBeUnique would silently swallow a second dispatch for 30 s: release it so every "zero" below
        // can only come from the editor's own change detection.
        $this->releaseStatusJobLock($product);

        // same override saved again: nothing changed
        $editor->apply($actor, $workspace, $product, $this->classificationPayload($account, 'override', ['13']));
        Queue::assertPushed(PushOdooStatusJob::class, 1);

        // override [13] -> automatic [12]: changed again
        $this->releaseStatusJobLock($product);
        $editor->apply($actor, $workspace, $product, $this->classificationPayload($account, 'automatic'));
        Queue::assertPushed(PushOdooStatusJob::class, 2);

        // automatic saved again: nothing changed
        $this->releaseStatusJobLock($product);
        $editor->apply($actor, $workspace, $product, $this->classificationPayload($account, 'automatic'));
        Queue::assertPushed(PushOdooStatusJob::class, 2);
    }

    #[Test]
    public function status_scheduling_failure_does_not_break_or_roll_back_the_category_save(): void
    {
        Queue::fake();
        Exceptions::fake();
        [$editor, $actor, $workspace, $product, $account] = $this->classificationFixture();
        $dispatcher = ThrowingOdooStatusBusDispatcher::install($this->app, new RuntimeException('queue backend is down'));

        $classification = $editor->apply($actor, $workspace, $product, $this->classificationPayload($account, 'override', ['13']));

        $this->assertSame(['13'], $classification->externalCategoryIds);
        $this->assertSame(1, $dispatcher->failedDispatches);
        $this->assertSame(
            ['13'],
            AdobeProductCategoryOverride::withoutWorkspaceScope()
                ->where('workspace_id', $workspace->id)
                ->where('connector_account_id', $account->id)
                ->where('product_id', $product->id)
                ->pluck('external_category_id')
                ->map(static fn ($id): string => (string) $id)
                ->all(),
            'the override row is committed',
        );
        Exceptions::assertReported(static fn (RuntimeException $e): bool => $e->getMessage() === 'queue backend is down');
    }

    // ---------------------------------------------------------------------
    // Fixtures: classification editor
    // ---------------------------------------------------------------------

    private function releaseStatusJobLock(Product $product): void
    {
        $job = new PushOdooStatusJob((int) $product->id);

        Cache::lock('laravel_unique_job:'.PushOdooStatusJob::class.':'.$job->uniqueId())->forceRelease();
    }

    /**
     * @return array{0: ProductMagentoClassificationEditor, 1: User, 2: Workspace, 3: Product, 4: ConnectorAccount}
     */
    private function classificationFixture(): array
    {
        $this->configureAdobeProductsExportSyncSupportProfile([
            [SyncDataDomain::Products, SyncSemanticOperation::Export],
        ]);

        $workspace = $this->defaultWorkspace();
        $actor = $this->createStaffUser(UserRole::Admin);
        $this->grantExactWorkspacePermissions($workspace, $actor, [
            WorkspacePermissions::MANAGE_PRODUCTS,
            WorkspacePermissions::VIEW_CONNECTOR_ACCOUNTS,
            WorkspacePermissions::MANAGE_SYNC_CONFIGURATIONS,
        ]);

        $account = $this->createConnectorAccount(overrides: [
            'connection_status' => ConnectorAccountConnectionStatus::Connected,
        ]);
        $configuration = SyncConfiguration::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'connector_account_id' => $account->id,
            'data_domain' => SyncDataDomain::Products,
            'external_context' => [],
            'enabled_operations' => [SyncSemanticOperation::Export->value],
            'operational_state' => SyncConfigurationOperationalState::Enabled,
            'configuration_revision' => 'seed-channel-revision',
        ]);

        $masterCategory = Category::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'name' => 'Master strollers',
        ]);
        $product = $this->createPlainProduct($workspace, 'AMEND2-CLASSIFICATION');
        $product->forceFill(['category_id' => $masterCategory->id])->save();

        ProductVariant::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'product_id' => $product->id,
            'onec_guid' => null,
            'sku' => 'AMEND2-CLASSIFICATION',
            'attributes' => [],
            'is_active' => true,
        ]);

        $source = app(ConnectorDiscoverySourceResolver::class)->resolve($account);
        $attributeSet = AdobeProductAttributeSet::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'connector_account_id' => $account->id,
            'connector_schema_source_id' => $source->id,
            'provider_attribute_set_id' => 4,
            'name' => 'Default',
            'first_seen_at' => now(),
            'last_seen_at' => now(),
            'missing_since' => null,
        ]);

        foreach ([['12', 'Strollers'], ['13', 'Travel strollers']] as [$externalId, $name]) {
            AdobeProductCategory::withoutWorkspaceScope()->create([
                'workspace_id' => $workspace->id,
                'connector_account_id' => $account->id,
                'external_category_id' => $externalId,
                'parent_external_category_id' => '2',
                'name' => $name,
                'provider_path' => '1/2/'.$externalId,
                'breadcrumb' => 'Baby > '.$name,
                'level' => 2,
                'position' => 1,
                'is_active' => true,
                'first_seen_at' => now(),
                'last_seen_at' => now(),
                'missing_since' => null,
            ]);
        }

        ConnectorCategoryMapping::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'connector_account_id' => $account->id,
            'category_id' => $masterCategory->id,
            'external_category_id' => '12',
        ]);

        AdobeProductTypeAttributeSetDefault::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'connector_account_id' => $account->id,
            'product_type_id' => $product->product_type_id,
            'adobe_product_attribute_set_id' => $attributeSet->id,
        ]);

        app(ProductChannelSelectionService::class)->add($actor, $workspace, $configuration->id, [$product->id]);

        // Odoo side: this product is linked and write-back is operational, so the scheduler really is eligible.
        $ready = $this->createOdooWriteReadySource([601]);
        $this->linkProductToOdooTemplate($ready['source'], $product, 601);

        return [app(ProductMagentoClassificationEditor::class), $actor, $workspace, $product->fresh(), $account];
    }

    /**
     * @param  list<string>  $categoryIds
     * @return array<string, mixed>
     */
    private function classificationPayload(ConnectorAccount $account, string $categoryMode, array $categoryIds = []): array
    {
        return [
            'account_id' => (string) $account->id,
            'category_mode' => $categoryMode,
            'category_ids' => $categoryIds,
            'attribute_set_mode' => 'automatic',
        ];
    }

    // ---------------------------------------------------------------------
    // Fixtures: live run
    // ---------------------------------------------------------------------

    /**
     * @param  array<string, SyncLiveOutcome>  $outcomeBySku
     * @param  array<string, Product>|null  $products  filled with products keyed by sku
     */
    private function preparedLiveRunWithOdooProducts(array $outcomeBySku, ?array &$products = null): SyncRun
    {
        $this->app->instance(ConnectorHttpTransport::class, new RecordingConnectorHttpTransport(
            static fn (): ConnectorHttpResult => new ConnectorHttpResult(404, [], '{}'),
        ));

        $account = $this->createConnectorAccount();
        $configuration = $this->prepareMappedConfiguration($account);
        $workspace = $account->workspace;

        $odooIds = [];
        $products = [];
        $outcomeByProductId = [];
        $nextOdooId = 700;
        foreach ($outcomeBySku as $sku => $outcome) {
            $product = $this->createPlainProduct($workspace, $sku, 'Product '.$sku);
            $variant = ProductVariant::withoutWorkspaceScope()->create([
                'workspace_id' => $workspace->id,
                'product_id' => $product->id,
                'onec_guid' => (string) Str::uuid(),
                'sku' => $sku,
                'is_active' => true,
                'base_price_cache' => 100,
            ]);
            $this->attachVariantPrice($workspace, $variant, 100.0);

            $odooIds[$sku] = ++$nextOdooId;
            $products[$sku] = $product;
            $outcomeByProductId[(string) $product->id] = $outcome;
        }

        $ready = $this->createOdooWriteReadySource(array_values($odooIds));
        foreach ($products as $sku => $product) {
            $this->linkProductToOdooTemplate($ready['source'], $product, $odooIds[$sku]);
        }

        $this->bindScriptedLiveCapability($outcomeByProductId);

        return $this->queuedLiveRun($account, $configuration);
    }

    /**
     * @param  array<string, SyncLiveOutcome>  $outcomeByProductId
     */
    private function bindScriptedLiveCapability(array $outcomeByProductId): void
    {
        $capability = new class($outcomeByProductId) implements SyncLiveConnectorCapability
        {
            /** @param array<string, SyncLiveOutcome> $outcomeByProductId */
            public function __construct(private readonly array $outcomeByProductId) {}

            public function prepareRun(string $workspaceId, string $connectorAccountId, array $snapshot): object
            {
                return new \stdClass;
            }

            public function executeProduct(
                ProductExecutionAggregate $aggregate,
                array $snapshot,
                object $runContext,
                SyncLiveConsequentialWriteGate $consequentialWriteGate,
            ): SyncLiveProductExecutionResult {
                return new SyncLiveProductExecutionResult($this->outcomeByProductId[$aggregate->productId], []);
            }
        };

        $this->app->bind(AdobeProductExportLiveCapability::class, static fn () => $capability);

        // Readiness normally probes Magento over HTTP; this test is about what happens after products are executed.
        $this->app->bind(AdobeProductExportLiveRuntimeReadiness::class, static fn () => new class implements ConnectorLiveRuntimeReadiness
        {
            public function isReady(string $workspaceId, string $connectorAccountId): bool
            {
                return true;
            }
        });
    }

    private function runLiveJob(SyncRun $run): void
    {
        (new SyncLiveRunJob($run->workspace_id, $this->liveRunAccountId($run), $run->id))->handle(
            app(ProductExecutionAggregateBuilder::class),
            app(SyncLiveConnectorCapabilityResolver::class),
        );
    }

    private function liveRunAccountId(SyncRun $run): string
    {
        return (string) SyncConfiguration::withoutWorkspaceScope()
            ->whereKey($run->sync_configuration_id)
            ->value('connector_account_id');
    }

    private function prepareMappedConfiguration(ConnectorAccount $account): SyncConfiguration
    {
        $configuration = app(SyncConfigurationService::class)->create($account, new CreateSyncConfigurationInput(
            dataDomain: SyncDataDomain::Products,
            externalContext: SyncExternalContext::default(),
            enabledOperations: [SyncSemanticOperation::Export],
            operationalState: SyncConfigurationOperationalState::Enabled,
        ));

        $configuration = app(SyncConfigurationService::class)->updateConnectorExecutionConfiguration(
            $account,
            $configuration->id,
            ConnectorExecutionConfiguration::fromPayload(['attribute_set_id' => 4]),
        );

        $this->publishAuthoritativeSnapshot($account, ['name', 'sku', 'status']);

        app(FieldMappingMutationService::class)->confirm($account, $configuration->id, $this->productBinding('name')->id, 'name');
        app(FieldMappingMutationService::class)->confirm($account, $configuration->id, $this->productVariantBinding('sku')->id, 'sku');
        app(FieldMappingMutationService::class)->confirm($account, $configuration->id, $this->productBinding('status')->id, 'status');

        return $configuration->refresh();
    }

    private function queuedLiveRun(ConnectorAccount $account, SyncConfiguration $configuration): SyncRun
    {
        $productIds = Product::withoutWorkspaceScope()
            ->where('workspace_id', $account->workspace_id)
            ->orderBy('id')
            ->pluck('id')
            ->map(static fn ($id): string => (string) $id)
            ->all();

        $configuration = app(SyncProductSelectionService::class)->replace($account, $configuration->id, $productIds)->refresh();
        $snapshot = app(SyncPreviewConfigurationSnapshotBuilder::class)->build($configuration, SyncSemanticOperation::Export);

        $sourcePreview = SyncRun::withoutWorkspaceScope()->create([
            'id' => (string) Str::uuid(),
            'workspace_id' => $account->workspace_id,
            'sync_configuration_id' => $configuration->id,
            'configuration_revision' => $configuration->configuration_revision,
            'mode' => SyncRunMode::Preview,
            'semantic_operation' => SyncSemanticOperation::Export,
            'status' => SyncRunStatus::Completed,
            'configuration_snapshot' => $snapshot,
            'completed_at' => now(),
        ]);

        foreach ($productIds as $productId) {
            SyncRunItem::withoutWorkspaceScope()->create([
                'id' => (string) Str::uuid(),
                'workspace_id' => $account->workspace_id,
                'sync_run_id' => $sourcePreview->id,
                'product_id' => $productId,
                'outcome' => SyncPreviewOutcome::Ready->value,
                'findings' => [],
            ]);
        }

        return SyncRun::withoutWorkspaceScope()->create([
            'id' => (string) Str::uuid(),
            'workspace_id' => $account->workspace_id,
            'sync_configuration_id' => $configuration->id,
            'configuration_revision' => $configuration->configuration_revision,
            'mode' => SyncRunMode::Live,
            'semantic_operation' => SyncSemanticOperation::Export,
            'status' => SyncRunStatus::Queued,
            'configuration_snapshot' => $snapshot,
            'source_preview_run_id' => $sourcePreview->id,
        ]);
    }

    private function attachVariantPrice(Workspace $workspace, ProductVariant $variant, float $price): void
    {
        $priceList = PriceList::withoutWorkspaceScope()->firstOrCreate(
            ['workspace_id' => $workspace->id, 'is_default' => true],
            ['name' => 'Workspace Default', 'currency' => 'UAH', 'priority' => 0, 'status' => PriceListStatus::Active],
        );

        PriceListItem::withoutWorkspaceScope()->updateOrCreate(
            [
                'workspace_id' => $workspace->id,
                'price_list_id' => $priceList->id,
                'product_variant_id' => $variant->id,
                'quantity_min' => 1,
            ],
            ['price' => $price, 'status' => PriceListItemStatus::Active],
        );
    }
}
