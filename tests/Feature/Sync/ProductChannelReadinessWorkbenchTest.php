<?php

namespace Tests\Feature\Sync;

use App\Enums\ConnectorAccountConnectionStatus;
use App\Enums\ProductChannelTransferDisabledReason;
use App\Enums\ProductChannelWorkbenchPanelState;
use App\Enums\SyncConfigurationOperationalState;
use App\Enums\SyncDataDomain;
use App\Enums\SyncPreviewOutcome;
use App\Enums\SyncRunMode;
use App\Enums\SyncRunStatus;
use App\Enums\SyncSemanticOperation;
use App\Enums\UserRole;
use App\Filament\Pages\Sync\ManageAdobeProductsChannel;
use App\Models\ConnectorAccount;
use App\Models\Product;
use App\Models\SyncConfiguration;
use App\Models\SyncRun;
use App\Models\SyncRunItem;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Sync\CreateSyncConfigurationInput;
use App\Services\Sync\ProductChannelSelectionService;
use App\Services\Sync\ProductChannelWorkbenchReadService;
use App\Services\Sync\ProductChannelWorklistPresentationService;
use App\Services\Sync\SyncConfigurationService;
use App\Support\Connectors\Transport\ConnectorTransportDeadline;
use App\Support\Connectors\Transport\Dns\DnsResolutionResult;
use App\Support\Connectors\Transport\Dns\DnsResolver;
use App\Support\Sync\SyncExternalContext;
use App\Support\Workspace\WorkspacePermissions;
use Database\Seeders\ConnectorFoundationSeeder;
use Database\Seeders\WorkspaceRbacPermissionSeeder;
use Database\Seeders\WorkspaceSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\ConfiguresSyncSupportProfiles;
use Tests\Concerns\CreatesBrandFixtures;
use Tests\Concerns\CreatesConnectorAccountFixtures;
use Tests\Concerns\InteractsWithWorkspaceRbac;
use Tests\TestCase;

class ProductChannelReadinessWorkbenchTest extends TestCase
{
    use ConfiguresSyncSupportProfiles;
    use CreatesBrandFixtures;
    use CreatesConnectorAccountFixtures;
    use InteractsWithWorkspaceRbac;
    use RefreshDatabase;

    private Workspace $workspace;

    private User $actor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(WorkspaceSeeder::class);
        $this->seed(ConnectorFoundationSeeder::class);
        $this->seed(WorkspaceRbacPermissionSeeder::class);
        $this->configureAdobeProductsExportSyncSupportProfile([
            [SyncDataDomain::Products, SyncSemanticOperation::Export],
            [SyncDataDomain::Products, SyncSemanticOperation::Export, SyncRunMode::Live],
        ]);

        if (PHP_OS_FAMILY !== 'Linux') {
            app()->instance(DnsResolver::class, new class implements DnsResolver
            {
                public function resolve(string $absoluteHostname, ConnectorTransportDeadline $deadline): DnsResolutionResult
                {
                    return new DnsResolutionResult(
                        success: true,
                        requestedHostname: $absoluteHostname,
                        cnameChain: [],
                        terminalOwner: $absoluteHostname,
                        addresses: ['127.0.0.1'],
                        errorReason: null,
                        timedOut: false,
                        protocolFailed: false,
                        cleanupFailed: false,
                    );
                }
            });
        }

        $this->workspace = $this->defaultWorkspace();
        $this->actor = $this->createStaffUser(UserRole::Admin);
        $this->grantExactWorkspacePermissions($this->workspace, $this->actor, [
            WorkspacePermissions::VIEW_CONNECTOR_ACCOUNTS,
            WorkspacePermissions::MANAGE_SYNC_CONFIGURATIONS,
            WorkspacePermissions::RUN_SYNC_PREVIEW,
            WorkspacePermissions::RUN_SYNC_LIVE,
        ]);

        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    #[Test]
    public function readiness_severity_sorting_loads_with_mixed_preview_outcomes_without_sql_binding_errors(): void
    {
        $account = $this->channelAccount();
        $configuration = $this->createProductsExportConfiguration($account);

        $blocked = $this->createProduct('WB-SORT-BLOCKED');
        $blocked->pivot_outcome = 'blocked';
        $warning = $this->createProduct('WB-SORT-WARN');
        $warning->pivot_outcome = 'warning';
        $ready = $this->createProduct('WB-SORT-READY');
        $ready->pivot_outcome = 'ready';
        $notChecked = $this->createProduct('WB-SORT-NONE');
        $notChecked->pivot_outcome = 'none';

        foreach ([$blocked, $warning, $ready, $notChecked] as $product) {
            app(ProductChannelSelectionService::class)->add(
                $this->actor,
                $this->workspace,
                $configuration->id,
                [$product->id],
            );
        }

        $this->createCompletedPreviewRun($configuration, [$blocked, $warning, $ready, $notChecked]);

        Livewire::actingAs($this->actor)
            ->test(ManageAdobeProductsChannel::class, ['account' => $account->id])
            ->sortTable('preview_outcome', 'asc')
            ->assertSeeInOrder([
                'Product WB-SORT-BLOCKED',
                'Product WB-SORT-WARN',
                'Product WB-SORT-NONE',
                'Product WB-SORT-READY',
            ]);
    }

    #[Test]
    public function worklist_presentation_loads_only_current_table_page_product_ids(): void
    {
        $account = $this->channelAccount();
        $configuration = $this->createProductsExportConfiguration($account);

        $buckets = array_map(
            static fn (int $index): array => ['ready', 1],
            range(1, 30),
        );
        $products = $this->seedChannelProducts($configuration, $buckets);
        $this->createCompletedPreviewRun($configuration, $products);

        $spy = new class
        {
            /** @var list<int|string>|null */
            public ?array $receivedProductIds = null;

            /**
             * @param  iterable<int|string>  $productIds
             * @return array<string, array<string, mixed>>
             */
            public function rowsByProductId(
                User $user,
                Workspace $workspace,
                string $connectorAccountId,
                ?string $displayedRunId,
                ?string $configurationId,
                iterable $productIds,
            ): array {
                $this->receivedProductIds = is_array($productIds)
                    ? $productIds
                    : iterator_to_array($productIds, false);

                return [];
            }
        };

        app()->instance(ProductChannelWorklistPresentationService::class, $spy);

        session()->put('tables.'.md5(ManageAdobeProductsChannel::class).'_per_page', 10);

        $component = Livewire::actingAs($this->actor)
            ->test(ManageAdobeProductsChannel::class, ['account' => $account->id]);

        // The details of the check are read when the problems of a product are opened, not for the table.
        $this->assertNull($spy->receivedProductIds);

        $component->mountTableAction('productProblems', $component->instance()->getTableRecords()->first());

        $this->assertIsArray($spy->receivedProductIds);
        $this->assertGreaterThan(0, count($spy->receivedProductIds));
        $this->assertLessThanOrEqual(10, count($spy->receivedProductIds));
    }

    #[Test]
    public function add_products_search_finds_workspace_products_before_export_configuration_exists(): void
    {
        $account = $this->channelAccount();
        $product = $this->createProduct('WB-NOCONF-ADD');

        $this->assertNull(
            SyncConfiguration::withoutWorkspaceScope()
                ->where('workspace_id', $this->workspace->id)
                ->where('connector_account_id', $account->id)
                ->where('data_domain', SyncDataDomain::Products)
                ->first(),
        );

        $component = Livewire::actingAs($this->actor)
            ->test(ManageAdobeProductsChannel::class, ['account' => $account->id])
            ->assertSet('configurationId', null);

        $page = $component->instance();
        $this->assertInstanceOf(ManageAdobeProductsChannel::class, $page);

        $search = new \ReflectionMethod(ManageAdobeProductsChannel::class, 'addProductsSearchOptions');
        $search->setAccessible(true);

        $options = $search->invoke($page, 'WB-NOCONF-ADD');
        $this->assertArrayHasKey((string) $product->id, $options);

        $component
            ->callAction('addProducts', ['product_ids' => [$product->id]])
            ->assertSet('configurationId', fn (?string $id): bool => $id !== null)
            ->assertSet('selectedProductCount', 1);

        $configuration = SyncConfiguration::withoutWorkspaceScope()
            ->where('workspace_id', $this->workspace->id)
            ->where('connector_account_id', $account->id)
            ->where('data_domain', SyncDataDomain::Products)
            ->first();

        $this->assertNotNull($configuration);
        $this->assertDatabaseHas('sync_configuration_product_selections', [
            'workspace_id' => $this->workspace->id,
            'sync_configuration_id' => $configuration->id,
            'product_id' => $product->id,
        ]);

        $optionsAfter = $search->invoke($component->instance(), 'WB-NOCONF-ADD');
        $this->assertArrayNotHasKey((string) $product->id, $optionsAfter);
    }

    #[Test]
    public function workbench_read_model_counts_only_channel_products_for_completed_preview_run(): void
    {
        $account = $this->channelAccount();
        $configuration = $this->createProductsExportConfiguration($account);

        $products = $this->seedChannelProducts($configuration, [
            ['ready', 2],
            ['warning', 1],
            ['blocked', 3],
            ['none', 1],
        ]);

        $notInChannel = $this->createProduct('WB-EXTRA');
        $this->createCompletedPreviewRun($configuration, $products, $notInChannel);

        Livewire::actingAs($this->actor)
            ->test(ManageAdobeProductsChannel::class, ['account' => $account->id])
            ->assertSet('readinessTotalInChannel', 7)
            ->assertSet('readinessReadyCount', 2)
            ->assertSet('readinessWarningCount', 1)
            ->assertSet('readinessBlockedCount', 3)
            ->assertSet('readinessNotCheckedCount', 1);

        $readModel = app(ProductChannelWorkbenchReadService::class)->project(
            $this->actor,
            $this->workspace,
            (string) $account->id,
        );

        $this->assertSame(7, $readModel->totalInChannel);
        $this->assertSame(2, $readModel->readyCount);
        $this->assertSame(1, $readModel->warningCount);
        $this->assertSame(3, $readModel->blockedCount);
        $this->assertSame(1, $readModel->notCheckedCount);
    }

    #[Test]
    public function blocked_readiness_card_filters_table_and_clears_on_repeat_or_reset(): void
    {
        $account = $this->channelAccount();
        $configuration = $this->createProductsExportConfiguration($account);
        $products = $this->seedChannelProducts($configuration, [
            ['ready', 1],
            ['blocked', 1],
        ]);
        $this->createCompletedPreviewRun($configuration, $products);

        $blocked = collect($products)->first(fn (Product $product): bool => ($product->pivot_outcome ?? null) === 'blocked');
        $ready = collect($products)->first(fn (Product $product): bool => ($product->pivot_outcome ?? null) === 'ready');

        Livewire::actingAs($this->actor)
            ->test(ManageAdobeProductsChannel::class, ['account' => $account->id])
            ->call('setReadinessFilter', 'blocked')
            ->assertSet('readinessFilter', 'blocked')
            ->assertSee($blocked->name)
            ->assertDontSee($ready->name)
            ->call('setReadinessFilter', 'blocked')
            ->assertSet('readinessFilter', null)
            ->assertSee($ready->name)
            ->call('setReadinessFilter', 'blocked')
            ->call('clearReadinessFilter')
            ->assertSet('readinessFilter', null)
            ->assertSee($ready->name);
    }

    #[Test]
    public function transfer_stays_enabled_when_preview_matches_current_revision_but_last_live_used_an_older_revision(): void
    {
        $account = $this->channelAccount();
        $configuration = $this->createProductsExportConfiguration($account);
        $products = $this->seedChannelProducts($configuration, [['ready', 1]]);

        $revisionBeforeSettingsChange = $configuration->configuration_revision;

        $this->createCompletedLiveRun($configuration, $revisionBeforeSettingsChange);

        SyncConfiguration::withoutWorkspaceScope()
            ->where('id', $configuration->id)
            ->update([
                'connector_execution_configuration' => json_encode(['attribute_set_id' => 5], JSON_THROW_ON_ERROR),
                'configuration_revision' => 'revision-after-settings-change',
            ]);

        $configuration->refresh();
        $this->createCompletedPreviewRun($configuration, $products);

        $readModel = app(ProductChannelWorkbenchReadService::class)->project(
            $this->actor,
            $this->workspace,
            (string) $account->id,
        );

        $this->assertFalse($readModel->configurationChangedSinceRun);
        $this->assertNotSame(ProductChannelWorkbenchPanelState::PreviewStale, $readModel->panelState);
        $this->assertTrue($readModel->canTransfer);
        $this->assertNull($readModel->transferDisabledReason);

        Livewire::actingAs($this->actor)
            ->test(ManageAdobeProductsChannel::class, ['account' => $account->id])
            ->assertSet('readinessCanTransfer', true)
            ->assertSet('readinessConfigurationChangedSinceRun', false);
    }

    #[Test]
    public function transfer_blocked_when_preview_run_configuration_revision_is_stale(): void
    {
        $account = $this->channelAccount();
        $configuration = $this->createProductsExportConfiguration($account);
        $products = $this->seedChannelProducts($configuration, [['ready', 1]]);

        $this->createCompletedPreviewRun($configuration, $products);

        SyncConfiguration::withoutWorkspaceScope()
            ->where('id', $configuration->id)
            ->update([
                'connector_execution_configuration' => json_encode(['attribute_set_id' => 7], JSON_THROW_ON_ERROR),
                'configuration_revision' => 'revision-without-fresh-preview',
            ]);

        $configuration->refresh();

        $readModel = app(ProductChannelWorkbenchReadService::class)->project(
            $this->actor,
            $this->workspace,
            (string) $account->id,
        );

        $this->assertTrue($readModel->configurationChangedSinceRun);
        $this->assertSame(ProductChannelWorkbenchPanelState::PreviewStale, $readModel->panelState);
        $this->assertFalse($readModel->canTransfer);
        $this->assertSame(ProductChannelTransferDisabledReason::Stale, $readModel->transferDisabledReason);
    }

    #[Test]
    public function transfer_enabled_when_no_live_runs_and_preview_is_fresh(): void
    {
        $account = $this->channelAccount();
        $configuration = $this->createProductsExportConfiguration($account);
        $products = $this->seedChannelProducts($configuration, [['ready', 1]]);
        $this->createCompletedPreviewRun($configuration, $products);

        $readModel = app(ProductChannelWorkbenchReadService::class)->project(
            $this->actor,
            $this->workspace,
            (string) $account->id,
        );

        $this->assertSame(ProductChannelWorkbenchPanelState::PreviewFresh, $readModel->panelState);
        $this->assertTrue($readModel->canTransfer);
        $this->assertNull($readModel->transferDisabledReason);
    }

    #[Test]
    public function channel_table_search_with_no_matches_shows_localized_empty_heading_without_english_model_name(): void
    {
        app()->setLocale('uk');

        $account = $this->channelAccount();
        $configuration = $this->createProductsExportConfiguration($account);
        $products = $this->seedChannelProducts($configuration, [['ready', 1]]);
        $this->createCompletedPreviewRun($configuration, $products);

        Livewire::actingAs($this->actor)
            ->test(ManageAdobeProductsChannel::class, ['account' => $account->id])
            ->searchTable('ZZZ-NO-MATCH-999')
            ->assertSee('Товарів не знайдено')
            ->assertDontSee('Не знайдено products');
    }

    #[Test]
    public function adding_product_marks_workbench_stale_and_disables_transfer(): void
    {
        $account = $this->channelAccount();
        $configuration = $this->createProductsExportConfiguration($account);
        $products = $this->seedChannelProducts($configuration, [['ready', 1]]);
        $this->createCompletedPreviewRun($configuration, $products);

        $extra = $this->createProduct('WB-STALE-NEW');

        Livewire::actingAs($this->actor)
            ->test(ManageAdobeProductsChannel::class, ['account' => $account->id])
            ->callAction('addProducts', ['product_ids' => [$extra->id]])
            ->assertSet('readinessCanTransfer', false)
            ->assertSet('readinessNotCheckedCount', 1)
            ->assertSet('readinessTransferDisabledReason', ProductChannelTransferDisabledReason::Stale->value);
    }

    #[Test]
    public function bulk_remove_requires_manage_permission_and_only_removes_selected_rows(): void
    {
        $account = $this->channelAccount();
        $configuration = $this->createProductsExportConfiguration($account);
        $products = $this->seedChannelProducts($configuration, [
            ['ready', 1],
            ['ready', 1],
        ]);

        $viewer = $this->createStaffUser(UserRole::Manager);
        $this->grantExactWorkspacePermissions($this->workspace, $viewer, [
            WorkspacePermissions::VIEW_CONNECTOR_ACCOUNTS,
            WorkspacePermissions::RUN_SYNC_PREVIEW,
        ]);

        Livewire::actingAs($viewer)
            ->test(ManageAdobeProductsChannel::class, ['account' => $account->id])
            ->assertTableBulkActionHidden('removeFromChannelBulk');

        $otherWorkspace = Workspace::query()->create([
            'name' => 'Foreign workspace',
            'is_default' => false,
        ]);
        $foreign = Product::withoutWorkspaceScope()->create([
            'workspace_id' => $otherWorkspace->id,
            'onec_guid' => (string) Str::uuid(),
            'sku' => 'FOREIGN-SKU',
            'name' => 'Foreign product',
            'is_active' => true,
        ]);

        $channelPage = Livewire::actingAs($this->actor)
            ->test(ManageAdobeProductsChannel::class, ['account' => $account->id]);

        $this->assertSame(
            'danger',
            $channelPage->instance()->getTable()->getBulkAction('removeFromChannelBulk')?->getColor(),
        );

        $channelPage
            ->callTableBulkAction('removeFromChannelBulk', [$products[0]])
            ->assertSet('selectedProductCount', 1);

        $this->assertDatabaseMissing('sync_configuration_product_selections', [
            'sync_configuration_id' => $configuration->id,
            'product_id' => $products[0]->id,
        ]);
        $this->assertDatabaseHas('sync_configuration_product_selections', [
            'sync_configuration_id' => $configuration->id,
            'product_id' => $products[1]->id,
        ]);

        $selectionCountBefore = DB::table('sync_configuration_product_selections')
            ->where('sync_configuration_id', $configuration->id)
            ->count();

        Livewire::actingAs($this->actor)
            ->test(ManageAdobeProductsChannel::class, ['account' => $account->id])
            ->callAction('addProducts', ['product_ids' => [$foreign->id]]);

        $this->assertDatabaseMissing('sync_configuration_product_selections', [
            'sync_configuration_id' => $configuration->id,
            'product_id' => $foreign->id,
        ]);

        $this->assertSame(
            $selectionCountBefore,
            DB::table('sync_configuration_product_selections')->where('sync_configuration_id', $configuration->id)->count(),
        );
    }

    #[Test]
    public function readiness_check_creates_one_preview_run_through_admission(): void
    {
        $account = $this->channelAccount();
        $configuration = $this->createProductsExportConfiguration($account);
        $this->seedChannelProducts($configuration, [['ready', 1]]);

        $countBefore = SyncRun::withoutWorkspaceScope()->count();

        Livewire::actingAs($this->actor)
            ->test(ManageAdobeProductsChannel::class, ['account' => $account->id])
            ->call('startReadinessCheck');

        $this->assertSame($countBefore + 1, SyncRun::withoutWorkspaceScope()->count());
        $this->assertDatabaseHas('sync_runs', [
            'sync_configuration_id' => $configuration->id,
            'mode' => SyncRunMode::Preview->value,
            'status' => SyncRunStatus::Queued->value,
        ]);
    }

    #[Test]
    public function active_preview_run_blocks_second_readiness_start(): void
    {
        $account = $this->channelAccount();
        $configuration = $this->createProductsExportConfiguration($account);
        $this->seedChannelProducts($configuration, [['ready', 1]]);

        SyncRun::withoutWorkspaceScope()->create([
            'id' => (string) Str::uuid(),
            'workspace_id' => $this->workspace->id,
            'sync_configuration_id' => $configuration->id,
            'configuration_revision' => $configuration->configuration_revision,
            'mode' => SyncRunMode::Preview,
            'semantic_operation' => SyncSemanticOperation::Export,
            'status' => SyncRunStatus::Queued,
            'initiated_by_user_id' => $this->actor->id,
            'configuration_snapshot' => [],
        ]);

        $countBefore = SyncRun::withoutWorkspaceScope()->count();

        Livewire::actingAs($this->actor)
            ->test(ManageAdobeProductsChannel::class, ['account' => $account->id])
            ->call('startReadinessCheck');

        $this->assertSame($countBefore, SyncRun::withoutWorkspaceScope()->count());
    }

    #[Test]
    public function transfer_disabled_reason_is_visible_and_preview_only_actor_is_forbidden(): void
    {
        $account = $this->channelAccount();
        $configuration = $this->createProductsExportConfiguration($account);
        $this->seedChannelProducts($configuration, [['ready', 1]]);

        Livewire::actingAs($this->actor)
            ->test(ManageAdobeProductsChannel::class, ['account' => $account->id])
            ->assertSee('data-testid="product-channel-transfer-disabled-reason"', false)
            ->assertSee(__('product_channels.workbench.transfer.disabled.not_checked'), false);

        $previewOnly = $this->createStaffUser(UserRole::Manager);
        $this->grantExactWorkspacePermissions($this->workspace, $previewOnly, [
            WorkspacePermissions::VIEW_CONNECTOR_ACCOUNTS,
            WorkspacePermissions::MANAGE_SYNC_CONFIGURATIONS,
            WorkspacePermissions::RUN_SYNC_PREVIEW,
        ]);

        Livewire::actingAs($previewOnly)
            ->test(ManageAdobeProductsChannel::class, ['account' => $account->id])
            ->assertDontSee('data-testid="product-channel-transfer-magento"', false);

        Livewire::actingAs($previewOnly)
            ->test(ManageAdobeProductsChannel::class, ['account' => $account->id])
            ->call('startMagentoTransfer')
            ->assertForbidden();
    }

    #[Test]
    public function wire_poll_is_present_only_while_preview_or_live_run_is_active(): void
    {
        $account = $this->channelAccount();
        $configuration = $this->createProductsExportConfiguration($account);
        $products = $this->seedChannelProducts($configuration, [['ready', 1]]);
        $this->createCompletedPreviewRun($configuration, $products);

        $idle = Livewire::actingAs($this->actor)
            ->test(ManageAdobeProductsChannel::class, ['account' => $account->id]);
        $this->assertStringNotContainsString('wire:poll', $idle->html());

        SyncRun::withoutWorkspaceScope()->create([
            'id' => (string) Str::uuid(),
            'workspace_id' => $this->workspace->id,
            'sync_configuration_id' => $configuration->id,
            'configuration_revision' => $configuration->configuration_revision,
            'mode' => SyncRunMode::Preview,
            'semantic_operation' => SyncSemanticOperation::Export,
            'status' => SyncRunStatus::Queued,
            'initiated_by_user_id' => $this->actor->id,
            'configuration_snapshot' => [],
        ]);

        $queued = Livewire::actingAs($this->actor)
            ->test(ManageAdobeProductsChannel::class, ['account' => $account->id]);
        $this->assertStringContainsString('wire:poll.3s="refreshChannelStateFromPoll"', $queued->html());
    }

    #[Test]
    public function table_render_query_count_is_stable_between_twenty_and_one_hundred_rows(): void
    {
        $account = $this->channelAccount();
        $configuration = $this->createProductsExportConfiguration($account);

        $twentyBuckets = array_map(static fn (): array => ['ready', 1], range(1, 20));
        $products = $this->seedChannelProducts($configuration, $twentyBuckets);
        $this->createCompletedPreviewRun($configuration, $products);

        $countForTwenty = $this->countQueriesForChannelRender($account);

        foreach (range(21, 100) as $index) {
            $product = $this->createProduct('WB-SCALE-'.$index);
            app(ProductChannelSelectionService::class)->add(
                $this->actor,
                $this->workspace,
                $configuration->id,
                [$product->id],
            );
        }

        $countForHundred = $this->countQueriesForChannelRender($account);

        $this->assertLessThanOrEqual(13, abs($countForTwenty - $countForHundred));
    }

    #[Test]
    public function workbench_locale_keys_match_and_trans_choice_forms_are_correct(): void
    {
        $prefixes = [
            'product_channels.workbench.readiness.',
            'product_channels.workbench.add_products.',
            'product_channels.workbench.transfer.',
            'product_channels.workbench.table.',
        ];

        $locales = [
            'uk' => json_decode((string) file_get_contents(lang_path('uk.json')), true, flags: JSON_THROW_ON_ERROR),
            'ru' => json_decode((string) file_get_contents(lang_path('ru.json')), true, flags: JSON_THROW_ON_ERROR),
            'en' => json_decode((string) file_get_contents(lang_path('en.json')), true, flags: JSON_THROW_ON_ERROR),
        ];

        $keys = array_values(array_filter(
            array_keys($locales['en']),
            static function (string $key) use ($prefixes): bool {
                foreach ($prefixes as $prefix) {
                    if (str_starts_with($key, $prefix)) {
                        return true;
                    }
                }

                return false;
            },
        ));
        sort($keys);

        foreach (['uk', 'ru'] as $locale) {
            $missing = array_values(array_diff($keys, array_keys($locales[$locale])));
            $this->assertSame([], $missing, "Missing {$locale} workbench keys: ".implode(', ', $missing));
        }

        foreach ([1, 2, 5, 11, 21, 22] as $count) {
            $this->assertNotSame(
                trans_choice('product_channels.workbench.readiness.configuration_attention.products', $count, ['count' => $count], 'uk'),
                'product_channels.workbench.readiness.configuration_attention.products',
            );
            $this->assertNotSame(
                trans_choice('product_channels.workbench.readiness.configuration_attention.products', $count, ['count' => $count], 'ru'),
                'product_channels.workbench.readiness.configuration_attention.products',
            );
        }

        $this->assertStringContainsString('21', trans_choice('product_channels.workbench.readiness.configuration_attention.products', 21, ['count' => 21], 'uk'));
        $this->assertStringContainsString('товарах', trans_choice('product_channels.workbench.readiness.configuration_attention.products', 2, ['count' => 2], 'ru'));
    }

    #[Test]
    public function start_magento_transfer_warns_when_workbench_no_longer_allows_transfer(): void
    {
        $account = $this->channelAccount();
        $configuration = $this->createProductsExportConfiguration($account);
        $products = $this->seedChannelProducts($configuration, [['ready', 1]]);
        $this->createCompletedPreviewRun($configuration, $products);
        $extra = $this->createProduct('WB-TRANSFER-BLOCKED');

        Livewire::actingAs($this->actor)
            ->test(ManageAdobeProductsChannel::class, ['account' => $account->id])
            ->callAction('addProducts', ['product_ids' => [$extra->id]])
            ->call('startMagentoTransfer')
            ->assertNotified(__('product_channels.workbench.transfer.notifications.blocked_stale'));
    }

    #[Test]
    public function transfer_blocked_notification_messages_differ_by_reason(): void
    {
        $component = Livewire::actingAs($this->actor)
            ->test(ManageAdobeProductsChannel::class, ['account' => $this->channelAccount()->id]);

        $page = $component->instance();

        $this->assertSame(
            __('product_channels.workbench.transfer.notifications.blocked_stale'),
            $page->transferBlockedNotificationMessage(ProductChannelTransferDisabledReason::Stale),
        );
        $this->assertSame(
            __('product_channels.workbench.transfer.notifications.blocked_active_run'),
            $page->transferBlockedNotificationMessage(ProductChannelTransferDisabledReason::ActiveRun),
        );
        $this->assertSame(
            __('product_channels.workbench.transfer.notifications.blocked'),
            $page->transferBlockedNotificationMessage(ProductChannelTransferDisabledReason::SetupBarrier),
        );
    }

    private function channelAccount(): ConnectorAccount
    {
        return $this->createConnectorAccount(overrides: [
            'auth_profile' => 'test_adobe_products_export_sync_support',
            'connection_status' => ConnectorAccountConnectionStatus::Connected,
        ]);
    }

    private function createProductsExportConfiguration(ConnectorAccount $account): SyncConfiguration
    {
        $configuration = app(SyncConfigurationService::class)->create($account, new CreateSyncConfigurationInput(
            dataDomain: SyncDataDomain::Products,
            externalContext: SyncExternalContext::default(),
            enabledOperations: [SyncSemanticOperation::Export],
            operationalState: SyncConfigurationOperationalState::Enabled,
        ));

        SyncConfiguration::withoutWorkspaceScope()
            ->where('id', $configuration->id)
            ->update([
                'connector_execution_configuration' => json_encode(['attribute_set_id' => 4], JSON_THROW_ON_ERROR),
            ]);

        return $configuration->refresh();
    }

    /**
     * @param  list<array{0: string, 1: int}>  $buckets
     * @return list<Product>
     */
    private function seedChannelProducts(SyncConfiguration $configuration, array $buckets): array
    {
        $products = [];

        foreach ($buckets as [$outcome, $count]) {
            for ($i = 0; $i < $count; $i++) {
                $product = $this->createProduct('WB-'.$outcome.'-'.Str::random(4));
                $product->pivot_outcome = $outcome;
                $products[] = $product;

                app(ProductChannelSelectionService::class)->add(
                    $this->actor,
                    $this->workspace,
                    $configuration->id,
                    [$product->id],
                );
            }
        }

        return $products;
    }

    private function createCompletedLiveRun(
        SyncConfiguration $configuration,
        ?string $configurationRevision = null,
    ): SyncRun {
        $configuration->refresh();

        return SyncRun::withoutWorkspaceScope()->create([
            'id' => (string) Str::uuid(),
            'workspace_id' => $this->workspace->id,
            'sync_configuration_id' => $configuration->id,
            'configuration_revision' => $configurationRevision ?? $configuration->configuration_revision,
            'mode' => SyncRunMode::Live,
            'semantic_operation' => SyncSemanticOperation::Export,
            'status' => SyncRunStatus::Completed,
            'initiated_by_user_id' => $this->actor->id,
            'configuration_snapshot' => [],
            'completed_at' => now()->subDays(3),
            'finished_at' => now()->subDays(3),
        ]);
    }

    /**
     * @param  list<Product>  $channelProducts
     */
    private function createCompletedPreviewRun(
        SyncConfiguration $configuration,
        array $channelProducts,
        ?Product $extraRunItemProduct = null,
    ): SyncRun {
        $configuration->refresh();

        $run = SyncRun::withoutWorkspaceScope()->create([
            'id' => (string) Str::uuid(),
            'workspace_id' => $this->workspace->id,
            'sync_configuration_id' => $configuration->id,
            'configuration_revision' => $configuration->configuration_revision,
            'mode' => SyncRunMode::Preview,
            'semantic_operation' => SyncSemanticOperation::Export,
            'status' => SyncRunStatus::Completed,
            'initiated_by_user_id' => $this->actor->id,
            'configuration_snapshot' => [],
            'completed_at' => now(),
            'finished_at' => now(),
        ]);

        foreach ($channelProducts as $product) {
            $outcome = match ($product->pivot_outcome ?? 'none') {
                'ready' => SyncPreviewOutcome::Ready,
                'warning' => SyncPreviewOutcome::Warning,
                'blocked' => SyncPreviewOutcome::Blocked,
                default => null,
            };

            if ($outcome === null) {
                continue;
            }

            SyncRunItem::withoutWorkspaceScope()->create([
                'id' => (string) Str::uuid(),
                'workspace_id' => $this->workspace->id,
                'sync_run_id' => $run->id,
                'product_id' => $product->id,
                'outcome' => $outcome,
                'findings' => [],
            ]);
        }

        if ($extraRunItemProduct !== null) {
            SyncRunItem::withoutWorkspaceScope()->create([
                'id' => (string) Str::uuid(),
                'workspace_id' => $this->workspace->id,
                'sync_run_id' => $run->id,
                'product_id' => $extraRunItemProduct->id,
                'outcome' => SyncPreviewOutcome::Blocked,
                'findings' => [],
            ]);
        }

        return $run;
    }

    private function countQueriesForChannelRender(ConnectorAccount $account): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();

        session()->put('tables.'.md5(ManageAdobeProductsChannel::class).'_per_page', 20);

        Livewire::actingAs($this->actor)
            ->test(ManageAdobeProductsChannel::class, ['account' => $account->id]);

        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }

    /** @param array<string, mixed> $attributes */
    private function createProduct(string $sku, array $attributes = []): Product
    {
        if (array_key_exists('brand', $attributes)) {
            $brand = (string) $attributes['brand'];
            unset($attributes['brand']);
            $attributes['brand_id'] = $this->brandFixture($this->workspace, $brand)->id;
        }

        return Product::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'onec_guid' => (string) Str::uuid(),
            'sku' => $sku,
            'name' => 'Product '.$sku,
            'is_active' => true,
            ...$attributes,
        ]);
    }
}
