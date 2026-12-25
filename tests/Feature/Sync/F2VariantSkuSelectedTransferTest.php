<?php

namespace Tests\Feature\Sync;

use App\Enums\AttributeDataType;
use App\Enums\ConnectorAccountConnectionStatus;
use App\Enums\DataSourceType;
use App\Enums\FieldObjectType;
use App\Enums\SyncConfigurationOperationalState;
use App\Enums\SyncDataDomain;
use App\Enums\SyncPreviewFindingCode;
use App\Enums\SyncPreviewOutcome;
use App\Enums\SyncRunMode;
use App\Enums\SyncRunStatus;
use App\Enums\SyncSemanticOperation;
use App\Enums\UserRole;
use App\Filament\Pages\Sync\ManageAdobeProductsChannel;
use App\Jobs\Connectors\SyncLiveRunJob;
use App\Models\ConnectorAccount;
use App\Models\DataSource;
use App\Models\ExternalRecordLink;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\SyncConfiguration;
use App\Models\SyncConfigurationProductSelection;
use App\Models\SyncRun;
use App\Models\SyncRunItem;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceUser;
use App\Services\Catalog\ProductVariantIdentityMutationService;
use App\Services\Sync\CreateSyncConfigurationInput;
use App\Services\Sync\FieldMappingMutationService;
use App\Services\Sync\ProductChannelSelectionService;
use App\Services\Sync\ProductChannelTransferEligibilityService;
use App\Services\Sync\SyncConfigurationService;
use App\Services\Sync\SyncLiveAdmissionService;
use App\Services\Sync\SyncPreviewConfigurationSnapshotBuilder;
use App\Support\Catalog\Exceptions\ProductVariantIdentityException;
use App\Support\Connectors\AdobePaaS\AdobeAttributeMetadata;
use App\Support\Connectors\AdobePaaS\AdobeProductExportExecutionMetadata;
use App\Support\Connectors\AdobePaaS\Semantic\AdobeProductExportSemanticPlanner;
use App\Support\Connectors\Transport\ConnectorHttpTransport;
use App\Support\Connectors\Transport\ConnectorTransportDeadline;
use App\Support\Connectors\Transport\Dns\DnsResolutionResult;
use App\Support\Connectors\Transport\Dns\DnsResolver;
use App\Support\Sync\ConnectorExecutionConfiguration;
use App\Support\Sync\Preview\MappedFieldValue;
use App\Support\Sync\Preview\Presentation\SyncPreviewFindingPresenter;
use App\Support\Sync\Preview\Presentation\SyncPreviewFindingReferenceResolver;
use App\Support\Sync\Preview\Presentation\SyncPreviewPresentationContext;
use App\Support\Sync\Preview\ProductExecutionAggregate;
use App\Support\Sync\Preview\ProductExecutionImageInput;
use App\Support\Sync\Preview\ProductExecutionImageStructuralState;
use App\Support\Sync\Preview\ProductVariantExecutionSlice;
use App\Support\Sync\SyncExternalContext;
use App\Support\Workspace\WorkspacePermissions;
use Database\Seeders\ConnectorFoundationSeeder;
use Database\Seeders\WorkspaceRbacPermissionSeeder;
use Database\Seeders\WorkspaceSeeder;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Str;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\ConfiguresSyncSupportProfiles;
use Tests\Concerns\CreatesConnectorAccountFixtures;
use Tests\Concerns\CreatesMerchantConfirmedExternalRecordLinks;
use Tests\Concerns\InteractsWithFieldMappingFixtures;
use Tests\Concerns\InteractsWithWorkspaceRbac;
use Tests\Support\Connectors\RecordingConnectorHttpTransport;
use Tests\Support\Sync\EntityTrust\EntityTrustAdobeTransportResponder;
use Tests\TestCase;

class F2VariantSkuSelectedTransferTest extends TestCase
{
    use ConfiguresSyncSupportProfiles;
    use CreatesConnectorAccountFixtures;
    use CreatesMerchantConfirmedExternalRecordLinks;
    use InteractsWithFieldMappingFixtures;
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
        $this->seedFieldDefinitions();
        $this->configureAdobeProductsExportSyncSupportProfile([
            [SyncDataDomain::Products, SyncSemanticOperation::Export],
            [SyncDataDomain::Products, SyncSemanticOperation::Export, SyncRunMode::Live],
        ]);
        if (PHP_OS_FAMILY !== 'Linux') {
            app()->instance(DnsResolver::class, new class implements DnsResolver
            {
                public function resolve(string $absoluteHostname, ConnectorTransportDeadline $deadline): DnsResolutionResult
                {
                    return new DnsResolutionResult(true, $absoluteHostname, [], $absoluteHostname, ['127.0.0.1'], null, false, false, false);
                }
            });
        }
        $this->workspace = $this->defaultWorkspace();
        $this->actor = $this->createStaffUser(UserRole::Admin);
        $this->grantExactWorkspacePermissions($this->workspace, $this->actor, [
            WorkspacePermissions::MANAGE_PRODUCTS,
            WorkspacePermissions::MANAGE_SYNC_CONFIGURATIONS,
            WorkspacePermissions::RUN_SYNC_PREVIEW,
            WorkspacePermissions::RUN_SYNC_LIVE,
            WorkspacePermissions::VIEW_CONNECTOR_ACCOUNTS,
        ]);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    #[Test]
    public function variant_identity_update_rejects_duplicate_sku_within_workspace(): void
    {
        $existing = $this->createProduct('B2BTEST-F2-COLLIDE');
        $product = $this->createProduct('B2BTEST-F2-PARENT');
        $variant = $this->createVariant($product, null);

        $this->expectException(ProductVariantIdentityException::class);
        app(ProductVariantIdentityMutationService::class)->update($this->actor, $this->workspace, $product, $variant, $existing->sku, null);
    }

    #[Test]
    public function variant_identity_update_persists_sku(): void
    {
        $product = $this->createProduct('B2BTEST-F2-PARENT-OK');
        $variant = $this->createVariant($product, null);
        $uniqueSku = 'B2BTEST-F2-VAR-OK';

        $updated = app(ProductVariantIdentityMutationService::class)->update($this->actor, $this->workspace, $product, $variant, $uniqueSku, null);
        $this->assertSame($uniqueSku, $updated->sku);
    }

    #[Test]
    public function variant_identity_allows_same_sku_in_another_workspace(): void
    {
        $otherWorkspace = Workspace::query()->create(['name' => 'F2 Other', 'is_default' => false]);
        $sharedSku = 'B2BTEST-F2-SHARED-SKU';

        Product::withoutWorkspaceScope()->create([
            'workspace_id' => $otherWorkspace->id,
            'sku' => $sharedSku,
            'name' => 'Other workspace product',
            'is_active' => true,
        ]);

        $product = $this->createProduct('B2BTEST-F2-LOCAL');
        $variant = $this->createVariant($product, null);

        $updated = app(ProductVariantIdentityMutationService::class)->update($this->actor, $this->workspace, $product, $variant, $sharedSku, null);
        $this->assertSame($sharedSku, $updated->sku);
    }

    #[Test]
    public function variant_identity_persists_gtin_on_barcode_ean(): void
    {
        $product = $this->createProduct('B2BTEST-F2-GTIN');
        $variant = $this->createVariant($product, 'B2BTEST-F2-GTIN-V');
        $gtin = '4820000000001';

        $updated = app(ProductVariantIdentityMutationService::class)->update($this->actor, $this->workspace, $product, $variant, 'B2BTEST-F2-GTIN-V', $gtin);
        $this->assertSame($gtin, $updated->barcode_ean);
    }

    #[Test]
    public function selected_transfer_admits_only_transferable_products_from_selection(): void
    {
        Bus::fake();
        $this->bindAdobeLiveTransport();

        $account = $this->channelAccount();
        $configuration = $this->prepareMappedLiveConfiguration($account);
        [$transferable, $trustBlocked, $notReady] = $this->seedFiveProductChannel($configuration);

        $preview = $this->createPreviewRunWithSnapshot($configuration, [
            [$transferable[0], SyncPreviewOutcome::Ready],
            [$transferable[1], SyncPreviewOutcome::Ready],
            [$trustBlocked, SyncPreviewOutcome::Ready],
            [$notReady, SyncPreviewOutcome::Blocked],
        ]);

        foreach ($transferable as $product) {
            $this->trustVariantLink($account, $product);
        }

        $selectedIds = [
            (string) $transferable[0]->id,
            (string) $transferable[1]->id,
            (string) $trustBlocked->id,
        ];

        $summary = app(ProductChannelTransferEligibilityService::class)->summarize(
            $this->actor,
            $this->workspace,
            $account,
            $configuration->id,
            $preview->id,
            $selectedIds,
        );

        $this->assertSame(3, $summary->selected);
        $this->assertCount(2, $summary->transferableProductIds);

        $configuration->refresh();
        SyncRun::withoutWorkspaceScope()
            ->where('id', $preview->id)
            ->update(['configuration_snapshot' => $this->fullSnapshot($configuration)]);

        $run = app(SyncLiveAdmissionService::class)->admit(
            $this->actor,
            $account,
            $configuration->id,
            $summary->transferableProductIds,
        );

        $target = $run->configuration_snapshot['execution_target'] ?? null;
        $this->assertIsArray($target);
        $this->assertSame('explicit_products', $target['mode']);
        $this->assertEqualsCanonicalizing(
            array_map(static fn ($id): string => (string) $id, $summary->transferableProductIds),
            array_map(static fn ($id): string => (string) $id, $target['product_ids'] ?? []),
        );
        Bus::assertDispatched(SyncLiveRunJob::class);
    }

    #[Test]
    public function selected_transfer_skips_live_start_when_no_selected_products_are_transferable(): void
    {
        Bus::fake();

        $account = $this->channelAccount();
        $configuration = $this->createProductsExportConfiguration($account);
        $needsTrust = $this->createProductWithVariant('F2-NONE-XFER');
        $needsTrustVariant = ProductVariant::withoutWorkspaceScope()
            ->where('product_id', $needsTrust->id)
            ->firstOrFail();
        ExternalRecordLink::withoutWorkspaceScope()->create(
            $this->untrustedVariantLinkAttributes(
                $this->workspace,
                $account->id,
                $needsTrustVariant,
                (string) $needsTrustVariant->sku,
            ),
        );
        app(ProductChannelSelectionService::class)->add($this->actor, $this->workspace, $configuration->id, [$needsTrust->id]);
        $needsTrust->pivot_outcome = 'ready';
        $this->createCompletedPreviewRun($configuration, [$needsTrust]);

        $component = Livewire::actingAs($this->actor)
            ->test(ManageAdobeProductsChannel::class, ['account' => $account->id]);

        $component->set('selectedTableRecords', [(string) $needsTrust->id]);
        $component->call('startSelectedMagentoTransfer');

        $component->assertNotified(
            Notification::make()
                ->warning()
                ->title(__('product_channels.workbench.transfer.notifications.blocked'))
                ->body(__('product_channels.workbench.transfer.selected.none_transferable')),
        );

        Bus::assertNotDispatched(SyncLiveRunJob::class);
    }

    #[Test]
    public function subset_live_admission_leaves_other_channel_products_unselected_in_execution_target(): void
    {
        Bus::fake();
        $this->bindAdobeLiveTransport();

        $account = $this->channelAccount();
        $configuration = $this->prepareMappedLiveConfiguration($account);
        $products = $this->seedFiveProductChannelFlat($configuration);

        foreach ($products as $product) {
            $this->trustVariantLink($account, $product);
        }

        $preview = $this->createPreviewRunWithSnapshot($configuration, array_map(
            static fn (Product $product): array => [$product, SyncPreviewOutcome::Ready],
            $products,
        ));

        $configuration->refresh();
        SyncRun::withoutWorkspaceScope()
            ->where('id', $preview->id)
            ->update(['configuration_snapshot' => $this->fullSnapshot($configuration)]);

        $selectionCountBefore = SyncConfigurationProductSelection::withoutWorkspaceScope()
            ->where('sync_configuration_id', $configuration->id)
            ->count();

        $targetIds = [(string) $products[0]->id, (string) $products[2]->id];

        $run = app(SyncLiveAdmissionService::class)->admit($this->actor, $account, $configuration->id, $targetIds);

        $selectionCountAfter = SyncConfigurationProductSelection::withoutWorkspaceScope()
            ->where('sync_configuration_id', $configuration->id)
            ->count();

        $this->assertSame(5, $selectionCountBefore);
        $this->assertSame($selectionCountBefore, $selectionCountAfter);
        $this->assertEqualsCanonicalizing($targetIds, $run->configuration_snapshot['execution_target']['product_ids'] ?? []);
        $this->assertCount(5, SyncRunItem::withoutWorkspaceScope()->where('sync_run_id', $preview->id)->pluck('product_id')->all());
    }

    #[Test]
    public function readiness_ready_awaiting_trust_is_counted_separately_from_ready(): void
    {
        $account = $this->channelAccount();
        $configuration = $this->createProductsExportConfiguration($account);

        $trustedReady = $this->createProductWithVariant('F2-TRUST-READY');
        $this->trustVariantLink($account, $trustedReady);
        $needsTrust = $this->createProductWithVariant('F2-NEEDS-TRUST');
        $needsTrustVariant = ProductVariant::withoutWorkspaceScope()
            ->where('product_id', $needsTrust->id)
            ->firstOrFail();
        ExternalRecordLink::withoutWorkspaceScope()->create(
            $this->untrustedVariantLinkAttributes(
                $this->workspace,
                $account->id,
                $needsTrustVariant,
                (string) $needsTrustVariant->sku,
            ),
        );

        foreach ([$trustedReady, $needsTrust] as $product) {
            app(ProductChannelSelectionService::class)->add($this->actor, $this->workspace, $configuration->id, [$product->id]);
        }

        $preview = $this->createCompletedPreviewRun($configuration, [
            tap($trustedReady, static fn (Product $p) => $p->pivot_outcome = 'ready'),
            tap($needsTrust, static fn (Product $p) => $p->pivot_outcome = 'ready'),
        ]);

        $productIds = [(string) $trustedReady->id, (string) $needsTrust->id];
        $summary = app(ProductChannelTransferEligibilityService::class)->summarize(
            $this->actor,
            $this->workspace,
            $account,
            $configuration->id,
            $preview->id,
            $productIds,
        );

        $this->assertSame(1, $summary->transferable);
        $this->assertSame(1, $summary->skippedNeedsTrust);
        $this->assertSame(0, $summary->skippedNotReady);

        $readyOnlySummary = app(ProductChannelTransferEligibilityService::class)->summarize(
            $this->actor,
            $this->workspace,
            $account,
            $configuration->id,
            $preview->id,
            [(string) $needsTrust->id],
        );

        $this->assertSame(0, $readyOnlySummary->transferable);
        $this->assertSame(1, $readyOnlySummary->skippedNeedsTrust);
    }

    #[Test]
    public function b1_new_product_without_links_is_transferable_in_preview(): void
    {
        $account = $this->channelAccount();
        $configuration = $this->createProductsExportConfiguration($account);
        $product = $this->createProductWithVariant('B1-NEW-NO-LINK');
        app(ProductChannelSelectionService::class)->add($this->actor, $this->workspace, $configuration->id, [$product->id]);
        $product->pivot_outcome = 'ready';
        $preview = $this->createCompletedPreviewRun($configuration, [$product]);

        $summary = app(ProductChannelTransferEligibilityService::class)->summarize(
            $this->actor,
            $this->workspace,
            $account,
            $configuration->id,
            $preview->id,
            [(string) $product->id],
        );

        $this->assertSame(1, $summary->transferable);
        $this->assertSame(0, $summary->skippedNeedsTrust);
    }

    #[Test]
    public function b1_inactive_new_product_counts_as_skipped_inactive_not_trust(): void
    {
        $account = $this->channelAccount();
        $configuration = $this->createProductsExportConfiguration($account);
        $product = $this->createProductWithVariant('B1-NEW-INACTIVE');
        Product::withoutWorkspaceScope()->whereKey($product->id)->update(['is_active' => false]);
        app(ProductChannelSelectionService::class)->add($this->actor, $this->workspace, $configuration->id, [$product->id]);
        $product->pivot_outcome = 'ready';
        $preview = $this->createCompletedPreviewRun($configuration, [$product]);

        $summary = app(ProductChannelTransferEligibilityService::class)->summarize(
            $this->actor,
            $this->workspace,
            $account,
            $configuration->id,
            $preview->id,
            [(string) $product->id],
        );

        $this->assertSame(1, $summary->transferable);
        $this->assertSame(1, $summary->skippedInactive);
        $this->assertSame(0, $summary->skippedNeedsTrust);
    }

    #[Test]
    public function odoo_sourced_inactive_product_is_excluded_from_magento_disable_count(): void
    {
        $account = $this->channelAccount();
        $configuration = $this->createProductsExportConfiguration($account);
        $product = $this->createProductWithVariant('B1-ODOO-INACTIVE');
        $odooSource = DataSource::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'code' => 'odoo-e1b-test',
            'type' => DataSourceType::Odoo,
            'name' => 'Odoo',
            'is_active' => true,
            'settings' => [],
        ]);
        Product::withoutWorkspaceScope()->whereKey($product->id)->update([
            'is_active' => false,
            'data_source_id' => $odooSource->id,
        ]);
        app(ProductChannelSelectionService::class)->add($this->actor, $this->workspace, $configuration->id, [$product->id]);
        $product->pivot_outcome = 'ready';
        $preview = $this->createCompletedPreviewRun($configuration, [$product]);

        $summary = app(ProductChannelTransferEligibilityService::class)->summarize(
            $this->actor,
            $this->workspace,
            $account,
            $configuration->id,
            $preview->id,
            [(string) $product->id],
        );

        $this->assertSame(1, $summary->transferable);
        $this->assertSame(0, $summary->skippedInactive);
    }

    #[Test]
    public function b1_channel_selected_transfer_starts_live_for_new_product_without_link(): void
    {
        Bus::fake();

        $account = $this->channelAccount();
        $configuration = $this->prepareMappedLiveConfiguration($account);
        $product = $this->createProductWithVariant('B1-CHANNEL-SEL');
        app(ProductChannelSelectionService::class)->add($this->actor, $this->workspace, $configuration->id, [$product->id]);

        $preview = $this->createPreviewRunWithSnapshot($configuration, [
            [$product, SyncPreviewOutcome::Ready],
        ]);

        Livewire::actingAs($this->actor)
            ->test(ManageAdobeProductsChannel::class, ['account' => $account->id])
            ->set('configurationId', $configuration->id)
            ->set('readinessDisplayedRunId', $preview->id)
            ->set('selectedTableRecords', [(string) $product->id])
            ->call('startSelectedMagentoTransfer');

        Bus::assertDispatched(SyncLiveRunJob::class);
    }

    #[Test]
    public function channel_row_shows_confirm_entity_trust_action_when_link_is_pending(): void
    {
        $account = $this->channelAccount();
        $configuration = $this->createProductsExportConfiguration($account);
        $product = $this->createProductWithVariant('F2-CONFIRM-LINK');
        $variant = ProductVariant::withoutWorkspaceScope()->where('product_id', $product->id)->firstOrFail();
        ExternalRecordLink::withoutWorkspaceScope()->create(
            $this->untrustedVariantLinkAttributes($this->workspace, $account->id, $variant, (string) $variant->sku),
        );
        app(ProductChannelSelectionService::class)->add($this->actor, $this->workspace, $configuration->id, [$product->id]);
        $product->pivot_outcome = 'ready';
        $this->createCompletedPreviewRun($configuration, [$product]);

        Livewire::actingAs($this->actor)
            ->test(ManageAdobeProductsChannel::class, ['account' => $account->id])
            ->assertTableActionVisible('confirmEntityTrustLink', $product);
    }

    #[Test]
    public function blocked_transfer_notification_includes_stale_reason_body(): void
    {
        $account = $this->channelAccount();
        $configuration = $this->createProductsExportConfiguration($account);
        $products = $this->seedChannelProducts($configuration, [['ready', 1]]);
        $this->createCompletedPreviewRun($configuration, $products);
        $extra = $this->createProduct('F2-STALE-BLOCK');

        $page = Livewire::actingAs($this->actor)
            ->test(ManageAdobeProductsChannel::class, ['account' => $account->id]);
        // Added by somebody else while the page is open.
        app(ProductChannelSelectionService::class)->add($this->actor, $this->workspace, $configuration->id, [$extra->id]);

        $page
            ->call('startMagentoTransfer')
            ->assertNotified(
                Notification::make()
                    ->warning()
                    ->title(__('product_channels.workbench.transfer.notifications.blocked_stale'))
                    ->body(__('product_channels.workbench.transfer.disabled.stale')),
            );
    }

    #[Test]
    public function default_set_requires_stroller_color_blocks_when_required_value_missing(): void
    {
        $planner = new AdobeProductExportSemanticPlanner;
        $aggregate = $this->strollerColorAggregate(null);
        $snapshot = $this->strollerColorSnapshot(attributeSetId: 9);
        $metadata = $this->strollerColorMetadata(required: true, attributeSetId: 9);

        $result = $planner->evaluate($aggregate, $snapshot, $metadata);

        $this->assertTrue($result->hasBlockingFindings());
        $this->assertTrue($result->hasFindingCode('default_set_requires_stroller_color'));
    }

    #[Test]
    public function default_set_requires_stroller_color_allows_mapped_value(): void
    {
        $planner = new AdobeProductExportSemanticPlanner;
        $aggregate = $this->strollerColorAggregate('red');
        $snapshot = $this->strollerColorSnapshot(attributeSetId: 9);
        $metadata = $this->strollerColorMetadata(required: true, attributeSetId: 9);

        $result = $planner->evaluate($aggregate, $snapshot, $metadata);

        $this->assertFalse($result->hasFindingCode('default_set_requires_stroller_color'));
    }

    #[Test]
    public function default_set_requires_stroller_color_not_emitted_when_attribute_not_required(): void
    {
        $planner = new AdobeProductExportSemanticPlanner;
        $aggregate = $this->strollerColorAggregate(null);
        $snapshot = $this->strollerColorSnapshot(attributeSetId: 4);
        $metadata = $this->strollerColorMetadata(required: false, attributeSetId: 4);

        $result = $planner->evaluate($aggregate, $snapshot, $metadata);

        $this->assertFalse($result->hasFindingCode('default_set_requires_stroller_color'));
    }

    #[Test]
    public function default_set_requires_stroller_color_presentation_resolves_to_product_card(): void
    {
        $account = $this->channelAccount();
        $configuration = app(SyncConfigurationService::class)->create($account, new CreateSyncConfigurationInput(
            SyncDataDomain::Products,
            SyncExternalContext::default(),
            [SyncSemanticOperation::Export],
            SyncConfigurationOperationalState::Enabled,
        ));
        $product = $this->createProduct('F2-STROLLER-PRESENT');
        $productId = (string) $product->id;

        $context = new SyncPreviewPresentationContext(
            actor: $this->actor,
            workspace: $this->workspace,
            accountId: $account->id,
            configuration: $configuration,
            configurationSnapshot: [],
            bindingsById: [],
            historicalMappingsByBindingId: [],
            currentMappingsByBindingId: [],
            variantsById: [],
            canManageSetup: true,
            canViewMappings: true,
            canManageMappings: true,
            historicalAttributeSetId: null,
            currentAttributeSetId: null,
        );

        $finding = [
            'code' => SyncPreviewFindingCode::DefaultSetRequiresStrollerColor->value,
            'subject' => $productId,
        ];

        $reference = app(SyncPreviewFindingReferenceResolver::class)->resolve($finding);
        $this->assertSame($productId, $reference->productId);

        $presentation = app(SyncPreviewFindingPresenter::class)->present($finding, $context, $productId);
        $this->assertNotEmpty($presentation->destinations);
        $this->assertSame($context->productViewUrl($productId), $presentation->destinations[0]->actionUrl);
    }

    private function bindAdobeLiveTransport(): RecordingConnectorHttpTransport
    {
        return $this->bindEntityTrustTransport();
    }

    private function bindEntityTrustTransport(): RecordingConnectorHttpTransport
    {
        $responder = new EntityTrustAdobeTransportResponder;
        $transport = new RecordingConnectorHttpTransport(
            fn ($request, $count) => $responder($request, $count),
        );
        $this->app->instance(ConnectorHttpTransport::class, $transport);

        return $transport;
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
            SyncDataDomain::Products,
            SyncExternalContext::default(),
            [SyncSemanticOperation::Export],
            SyncConfigurationOperationalState::Enabled,
        ));
        SyncConfiguration::withoutWorkspaceScope()->where('id', $configuration->id)->update([
            'connector_execution_configuration' => json_encode(['attribute_set_id' => 4], JSON_THROW_ON_ERROR),
        ]);

        return $configuration->refresh();
    }

    private function prepareMappedLiveConfiguration(ConnectorAccount $account): SyncConfiguration
    {
        $configuration = app(SyncConfigurationService::class)->create($account, new CreateSyncConfigurationInput(
            SyncDataDomain::Products,
            SyncExternalContext::default(),
            [SyncSemanticOperation::Export],
            SyncConfigurationOperationalState::Enabled,
        ));

        $configuration = app(SyncConfigurationService::class)->updateConnectorExecutionConfiguration(
            $account,
            $configuration->id,
            ConnectorExecutionConfiguration::fromPayload(['attribute_set_id' => 4]),
        );

        $this->publishAuthoritativeSnapshot($account, ['name', 'sku', 'status']);

        foreach ([
            [$this->productBinding('name'), 'name'],
            [$this->productVariantBinding('sku'), 'sku'],
            [$this->productBinding('status'), 'status'],
        ] as [$binding, $external]) {
            app(FieldMappingMutationService::class)->confirm(
                $account,
                $configuration->id,
                $binding->id,
                $external,
            );
        }

        return $configuration->refresh();
    }

    /**
     * @param  list<array{0: Product, 1: SyncPreviewOutcome}>  $rows
     */
    private function createPreviewRunWithSnapshot(SyncConfiguration $configuration, array $rows): SyncRun
    {
        $configuration->refresh();
        $snapshot = $this->fullSnapshot($configuration);

        $run = SyncRun::withoutWorkspaceScope()->create([
            'id' => (string) Str::uuid(),
            'workspace_id' => $this->workspace->id,
            'sync_configuration_id' => $configuration->id,
            'configuration_revision' => $configuration->configuration_revision,
            'mode' => SyncRunMode::Preview,
            'semantic_operation' => SyncSemanticOperation::Export,
            'status' => SyncRunStatus::Completed,
            'initiated_by_user_id' => $this->actor->id,
            'configuration_snapshot' => $snapshot,
            'completed_at' => now(),
            'finished_at' => now(),
        ]);

        foreach ($rows as [$product, $outcome]) {
            SyncRunItem::withoutWorkspaceScope()->create([
                'id' => (string) Str::uuid(),
                'workspace_id' => $this->workspace->id,
                'sync_run_id' => $run->id,
                'product_id' => $product->id,
                'outcome' => $outcome->value,
                'findings' => [],
            ]);
        }

        return $run;
    }

    /**
     * @return array<string, mixed>
     */
    private function fullSnapshot(SyncConfiguration $configuration): array
    {
        return app(SyncPreviewConfigurationSnapshotBuilder::class)
            ->build($configuration, SyncSemanticOperation::Export);
    }

    /**
     * @return array{0: list<Product>, 1: Product, 2: Product}
     */
    private function seedFiveProductChannel(SyncConfiguration $configuration): array
    {
        $transferable = [];
        for ($i = 0; $i < 2; $i++) {
            $product = $this->createProductWithVariant('F2-T'.$i);
            app(ProductChannelSelectionService::class)->add($this->actor, $this->workspace, $configuration->id, [$product->id]);
            $transferable[] = $product;
        }

        $trustBlocked = $this->createProductWithVariant('F2-TRUST-BLOCK');
        $trustBlockedVariant = ProductVariant::withoutWorkspaceScope()
            ->where('product_id', $trustBlocked->id)
            ->firstOrFail();
        ExternalRecordLink::withoutWorkspaceScope()->create(
            $this->untrustedVariantLinkAttributes(
                $this->workspace,
                $configuration->connector_account_id,
                $trustBlockedVariant,
                (string) $trustBlockedVariant->sku,
            ),
        );
        app(ProductChannelSelectionService::class)->add($this->actor, $this->workspace, $configuration->id, [$trustBlocked->id]);

        $notReady = $this->createProductWithVariant('F2-NOT-READY');
        app(ProductChannelSelectionService::class)->add($this->actor, $this->workspace, $configuration->id, [$notReady->id]);

        for ($i = 0; $i < 2; $i++) {
            $extra = $this->createProductWithVariant('F2-EXTRA-'.$i);
            app(ProductChannelSelectionService::class)->add($this->actor, $this->workspace, $configuration->id, [$extra->id]);
        }

        return [$transferable, $trustBlocked, $notReady];
    }

    /**
     * @return list<Product>
     */
    private function seedFiveProductChannelFlat(SyncConfiguration $configuration): array
    {
        $products = [];
        for ($i = 0; $i < 5; $i++) {
            $product = $this->createProductWithVariant('F2-FLAT-'.$i);
            app(ProductChannelSelectionService::class)->add($this->actor, $this->workspace, $configuration->id, [$product->id]);
            $products[] = $product;
        }

        return $products;
    }

    private function trustVariantLink(ConnectorAccount $account, Product $product): void
    {
        $variant = ProductVariant::withoutWorkspaceScope()
            ->where('product_id', $product->id)
            ->where('is_active', true)
            ->firstOrFail();
        $membership = WorkspaceUser::query()
            ->where('workspace_id', $this->workspace->id)
            ->where('user_id', $this->actor->id)
            ->firstOrFail();

        ExternalRecordLink::withoutWorkspaceScope()->create(
            $this->merchantConfirmedVariantLinkAttributes(
                $this->workspace,
                $account->id,
                $variant,
                (string) ($variant->sku ?? 'SKU-'.$variant->id),
                '100',
                $membership,
            ),
        );
    }

    private function createProductWithVariant(string $sku): Product
    {
        $product = $this->createProduct($sku);

        $this->createVariant($product, $sku.'-V');

        return $product;
    }

    private function createVariant(Product $product, ?string $sku): ProductVariant
    {
        return ProductVariant::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'product_id' => $product->id,
            'sku' => $sku,
            'is_active' => true,
        ]);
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
                $product = $this->createProduct('F2-'.$outcome.'-'.Str::random(4));
                $product->pivot_outcome = $outcome;
                $products[] = $product;
                app(ProductChannelSelectionService::class)->add($this->actor, $this->workspace, $configuration->id, [$product->id]);
            }
        }

        return $products;
    }

    /**
     * @param  list<Product>  $channelProducts
     */
    private function createCompletedPreviewRun(SyncConfiguration $configuration, array $channelProducts): SyncRun
    {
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

        return $run;
    }

    private function createProduct(string $sku, array $attributes = []): Product
    {
        return Product::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'onec_guid' => null,
            'sku' => $sku,
            'name' => 'Product '.$sku,
            'is_active' => true,
            ...$attributes,
        ]);
    }

    private function strollerColorAggregate(?string $color): ProductExecutionAggregate
    {
        $variantValues = [
            'binding-sku' => $this->mappedValue('binding-sku', 'sku', FieldObjectType::ProductVariant, AttributeDataType::Text, 'SKU-1'),
        ];

        if ($color !== null) {
            $variantValues['binding-color'] = $this->mappedValue(
                'binding-color',
                'color',
                FieldObjectType::ProductVariant,
                AttributeDataType::Select,
                $color,
            );
        }

        return new ProductExecutionAggregate(
            productId: 'product-1',
            productValues: [
                'binding-name' => $this->mappedValue('binding-name', 'name', FieldObjectType::Product, AttributeDataType::Text, 'Stroller Product'),
                'binding-status' => $this->mappedValue('binding-status', 'status', FieldObjectType::Product, AttributeDataType::Boolean, true),
            ],
            variants: [
                new ProductVariantExecutionSlice(
                    variantId: 'variant-1',
                    values: $variantValues,
                    resolvedPrice: null,
                    priceResolutionStatus: 'resolved',
                ),
            ],
            sellableVariantCount: 1,
            imageInput: new ProductExecutionImageInput(ProductExecutionImageStructuralState::Valid, []),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function strollerColorSnapshot(int $attributeSetId): array
    {
        $snapshot = [
            'field_mappings' => [
                ['field_binding_id' => 'binding-name', 'external_field_key' => 'name'],
                ['field_binding_id' => 'binding-sku', 'external_field_key' => 'sku'],
                ['field_binding_id' => 'binding-status', 'external_field_key' => 'status'],
                ['field_binding_id' => 'binding-color', 'external_field_key' => 'c_strollers_color'],
            ],
            'adobe_product_classifications' => [[
                'product_id' => 'product-1',
                'category_source' => 'product_override',
                'external_category_ids' => ['7'],
                'attribute_set_source' => 'product_override',
                'provider_attribute_set_id' => $attributeSetId,
                'has_trusted_remote_subject' => false,
                'blockers' => [],
                'advisories' => [],
            ]],
        ];

        return $snapshot;
    }

    private function strollerColorMetadata(bool $required, int $attributeSetId): AdobeProductExportExecutionMetadata
    {
        $strollerColor = new AdobeAttributeMetadata(
            201,
            'c_strollers_color',
            'select',
            'global',
            ['5492' => 'Red'],
            isRequired: $required,
        );

        $baseAttributes = [
            'name' => new AdobeAttributeMetadata(1, 'name', 'text', 'global', []),
            'sku' => new AdobeAttributeMetadata(2, 'sku', 'text', 'global', []),
            'status' => new AdobeAttributeMetadata(3, 'status', 'boolean', 'global', []),
            'c_strollers_color' => $strollerColor,
        ];

        return new AdobeProductExportExecutionMetadata(
            selectedAttributeSetId: $attributeSetId,
            attributeSets: [['attribute_set_id' => $attributeSetId, 'attribute_set_name' => 'Set '.$attributeSetId]],
            attributes: $baseAttributes,
            attributesByAttributeSetId: [$attributeSetId => $baseAttributes],
        );
    }

    private function mappedValue(
        string $bindingId,
        string $internalCode,
        FieldObjectType $objectType,
        AttributeDataType $dataType,
        mixed $value,
    ): MappedFieldValue {
        return new MappedFieldValue(
            fieldBindingId: $bindingId,
            internalCode: $internalCode,
            objectType: $objectType,
            dataType: $dataType,
            isRequired: false,
            isMultiValue: false,
            value: $value,
        );
    }
}
