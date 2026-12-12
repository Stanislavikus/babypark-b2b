<?php

namespace Tests\Feature\Sync;

use App\Enums\AttributeDataType;
use App\Enums\AttributeScope;
use App\Enums\AttributeStatus;
use App\Enums\AttributeStorageType;
use App\Enums\FieldObjectType;
use App\Enums\SyncConfigurationOperationalState;
use App\Enums\SyncDataDomain;
use App\Enums\SyncLiveOutcome;
use App\Enums\SyncRunMode;
use App\Enums\SyncSemanticOperation;
use App\Enums\UserRole;
use App\Models\AdobeProductAttributeLineage;
use App\Models\AdobeProductAttributeSet;
use App\Models\AdobeProductAttributeSetMembership;
use App\Models\ConnectorAccount;
use App\Models\ExternalRecordLink;
use App\Models\FieldBinding;
use App\Models\FieldDefinition;
use App\Models\FieldMapping;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\SyncConfiguration;
use App\Models\SyncRun;
use App\Models\SyncRunItem;
use App\Models\VariantFieldValue;
use App\Services\Connectors\ConnectorDiscoverySourceResolver;
use App\Services\Sync\FieldMappingMutationService;
use App\Services\Sync\FieldOptionMappingMutationService;
use App\Support\Connectors\AdobePaaS\Receive\AdobeProductReceiveApplyException;
use App\Support\Connectors\AdobePaaS\Receive\AdobeProductReceiveApplyService;
use App\Support\Connectors\AdobePaaS\Receive\AdobeProductReceiveProposalService;
use App\Support\Connectors\Transport\ConnectorHttpResult;
use App\Support\Connectors\Transport\ConnectorHttpTransport;
use App\Support\Connectors\Transport\ConnectorOutboundRequest;
use App\Support\Sync\Exceptions\SyncLiveAdmissionException;
use App\Support\Workspace\WorkspacePermissions;
use Database\Seeders\ConnectorFoundationSeeder;
use Database\Seeders\FieldDefinitionSeeder;
use Database\Seeders\WorkspaceRbacPermissionSeeder;
use Database\Seeders\WorkspaceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\ConfiguresSyncSupportProfiles;
use Tests\Concerns\CreatesConnectorAccountFixtures;
use Tests\Concerns\CreatesMerchantConfirmedExternalRecordLinks;
use Tests\Concerns\InteractsWithFieldMappingFixtures;
use Tests\Support\Connectors\RecordingConnectorHttpTransport;
use Tests\TestCase;

class AdobeProductReceiveApplyServiceTest extends TestCase
{
    use ConfiguresSyncSupportProfiles;
    use CreatesConnectorAccountFixtures;
    use CreatesMerchantConfirmedExternalRecordLinks;
    use InteractsWithFieldMappingFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([
            WorkspaceSeeder::class,
            FieldDefinitionSeeder::class,
            ConnectorFoundationSeeder::class,
            WorkspaceRbacPermissionSeeder::class,
        ]);
        config(['cache.default' => 'file']);
        Cache::flush();
        $this->configureAdobePaaSSyncSupportProfile([
            [SyncDataDomain::Products, SyncSemanticOperation::Import, SyncRunMode::Live],
        ]);
    }

    #[Test]
    public function happy_path_applies_remote_name_and_completes_live_import_run(): void
    {
        $fixture = $this->fixture('Local Name', 'Remote Name');

        $run = app(AdobeProductReceiveApplyService::class)->apply(
            $fixture['actor'],
            $fixture['proposal']->flowId,
            $fixture['workspace']->id,
            $fixture['account']->id,
            $fixture['configuration']->id,
            FieldObjectType::Product,
            $fixture['product']->id,
        );

        $this->assertSame('Remote Name', $fixture['product']->fresh()->name);
        $this->assertSame('completed', $run->status->value);
        $this->assertSame(SyncSemanticOperation::Import, $run->semantic_operation);
        $this->assertSame(2, $fixture['transport']->sendCount);

        $item = SyncRunItem::withoutWorkspaceScope()
            ->where('sync_run_id', $run->id)
            ->sole();
        $this->assertSame(SyncLiveOutcome::Synchronized, $item->liveOutcome());
        $this->assertSame('receive_product_name_applied', $item->findings[0]['code']);
    }

    #[Test]
    public function stale_remote_name_completes_not_applied_without_local_mutation(): void
    {
        $fixture = $this->fixture('Local Name', 'Remote Name', 'Changed Remote Name');

        $run = app(AdobeProductReceiveApplyService::class)->apply(
            $fixture['actor'],
            $fixture['proposal']->flowId,
            $fixture['workspace']->id,
            $fixture['account']->id,
            $fixture['configuration']->id,
            FieldObjectType::Product,
            $fixture['product']->id,
        );

        $this->assertSame('Local Name', $fixture['product']->fresh()->name);
        $this->assertSame('completed', $run->status->value);
        $item = SyncRunItem::withoutWorkspaceScope()
            ->where('sync_run_id', $run->id)
            ->sole();
        $this->assertSame(SyncLiveOutcome::NotApplied, $item->liveOutcome());
        $this->assertSame('receive_apply_remote_value_changed', $item->findings[0]['code']);
        $this->assertSame(2, $fixture['transport']->sendCount);
    }

    #[Test]
    public function stale_local_name_after_proposal_completes_not_applied(): void
    {
        $fixture = $this->fixture('Local Name', 'Remote Name');
        $fixture['product']->update(['name' => 'Changed After Proposal']);

        $run = app(AdobeProductReceiveApplyService::class)->apply(
            $fixture['actor'],
            $fixture['proposal']->flowId,
            $fixture['workspace']->id,
            $fixture['account']->id,
            $fixture['configuration']->id,
            FieldObjectType::Product,
            $fixture['product']->id,
        );

        $this->assertSame('Changed After Proposal', $fixture['product']->fresh()->name);
        $item = SyncRunItem::withoutWorkspaceScope()->where('sync_run_id', $run->id)->sole();
        $this->assertSame(SyncLiveOutcome::NotApplied, $item->liveOutcome());
        $this->assertSame('receive_apply_local_value_changed', $item->findings[0]['code']);
    }

    #[Test]
    public function revoked_actor_fails_before_consume_and_same_flow_can_be_retried_after_regrant(): void
    {
        $fixture = $this->fixture('Local Name', 'Remote Name');
        $role = $fixture['membership']->roles()->sole();
        $this->revokeAllWorkspaceRoles($fixture['membership']);

        try {
            app(AdobeProductReceiveApplyService::class)->apply(
                $fixture['actor'], $fixture['proposal']->flowId,
                $fixture['workspace']->id, $fixture['account']->id,
                $fixture['configuration']->id, FieldObjectType::Product,
                $fixture['product']->id,
            );
            $this->fail('Expected authorization failure.');
        } catch (AdobeProductReceiveApplyException $exception) {
            $this->assertSame('receive_apply_not_authorized', $exception->reasonCode);
        }

        $this->assertSame(0, SyncRun::withoutWorkspaceScope()->count());
        $this->assertSame(1, $fixture['transport']->sendCount);
        $this->assignRoleToMembership($fixture['membership'], $role);

        $run = app(AdobeProductReceiveApplyService::class)->apply(
            $fixture['actor'], $fixture['proposal']->flowId,
            $fixture['workspace']->id, $fixture['account']->id,
            $fixture['configuration']->id, FieldObjectType::Product,
            $fixture['product']->id,
        );
        $this->assertSame('completed', $run->status->value);
        $this->assertSame('Remote Name', $fixture['product']->fresh()->name);
        $this->assertSame(2, $fixture['transport']->sendCount);
    }

    #[Test]
    public function changed_trusted_link_after_proposal_is_not_applied_before_second_http(): void
    {
        $fixture = $this->fixture('Local Name', 'Remote Name');
        ExternalRecordLink::withoutWorkspaceScope()
            ->whereKey($fixture['link']->id)
            ->update(['external_identifier' => 'CHANGED-SKU']);

        $run = app(AdobeProductReceiveApplyService::class)->apply(
            $fixture['actor'], $fixture['proposal']->flowId,
            $fixture['workspace']->id, $fixture['account']->id,
            $fixture['configuration']->id, FieldObjectType::Product,
            $fixture['product']->id,
        );

        $this->assertSame('Local Name', $fixture['product']->fresh()->name);
        $this->assertSame(1, $fixture['transport']->sendCount);
        $item = SyncRunItem::withoutWorkspaceScope()->where('sync_run_id', $run->id)->sole();
        $this->assertSame(SyncLiveOutcome::NotApplied, $item->liveOutcome());
        $this->assertSame('receive_apply_trusted_link_changed', $item->findings[0]['code']);
    }

    #[Test]
    public function configuration_change_during_fresh_remote_read_is_caught_before_local_mutation(): void
    {
        $configuration = null;
        $fixture = $this->fixture(
            'Local Name',
            'Remote Name',
            null,
            function () use (&$configuration): void {
                $configuration->configuration_revision = str_repeat('e', 64);
                $configuration->save();
            },
        );
        $configuration = $fixture['configuration'];

        $run = app(AdobeProductReceiveApplyService::class)->apply(
            $fixture['actor'], $fixture['proposal']->flowId,
            $fixture['workspace']->id, $fixture['account']->id,
            $fixture['configuration']->id, FieldObjectType::Product,
            $fixture['product']->id,
        );

        $this->assertSame('Local Name', $fixture['product']->fresh()->name);
        $item = SyncRunItem::withoutWorkspaceScope()->where('sync_run_id', $run->id)->sole();
        $this->assertSame(SyncLiveOutcome::NotApplied, $item->liveOutcome());
        $this->assertSame('receive_apply_configuration_changed', $item->findings[0]['code']);
    }

    #[Test]
    public function set_only_dynamic_mapping_applies_when_document_attribute_set_matches(): void
    {
        $fixture = $this->setOnlyDynamicSelectFixture(documentSetId: 10);

        $run = app(AdobeProductReceiveApplyService::class)->apply(
            $fixture['actor'],
            $fixture['proposal']->flowId,
            $fixture['workspace']->id,
            $fixture['account']->id,
            $fixture['configuration']->id,
            FieldObjectType::ProductVariant,
            $fixture['variant']->id,
        );

        $this->assertSame('completed', $run->status->value);
        $this->assertSame('internal_red', VariantFieldValue::withoutWorkspaceScope()
            ->where('variant_id', $fixture['variant']->id)
            ->where('field_binding_id', $fixture['binding']->id)
            ->sole()->value_text);
    }

    #[Test]
    public function support_false_consumes_flow_but_creates_no_run_or_remote_apply_read(): void
    {
        $fixture = $this->fixture('Local Name', 'Remote Name');
        $this->configureAdobePaaSSyncSupportProfile([]);

        $this->expectException(SyncLiveAdmissionException::class);

        try {
            app(AdobeProductReceiveApplyService::class)->apply(
                $fixture['actor'], $fixture['proposal']->flowId,
                $fixture['workspace']->id, $fixture['account']->id,
                $fixture['configuration']->id, FieldObjectType::Product,
                $fixture['product']->id,
            );
        } finally {
            $this->assertSame('Local Name', $fixture['product']->fresh()->name);
            $this->assertSame(0, SyncRun::withoutWorkspaceScope()->count());
            $this->assertSame(1, $fixture['transport']->sendCount);
        }
    }

    /** @return array<string, mixed> */
    private function fixture(
        string $localName,
        string $proposalRemoteName,
        ?string $applyRemoteName = null,
        ?callable $beforeApplyResponse = null,
    ): array {
        $workspace = $this->defaultWorkspace();
        $account = $this->createConnectorAccount($workspace);
        $configuration = SyncConfiguration::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'connector_account_id' => $account->id,
            'data_domain' => SyncDataDomain::Products,
            'external_context' => [],
            'enabled_operations' => [SyncSemanticOperation::Import->value],
            'operational_state' => SyncConfigurationOperationalState::Enabled,
            'configuration_revision' => hash('sha256', 'receive-apply-'.Str::uuid()),
        ]);
        $product = Product::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'onec_guid' => (string) Str::uuid(),
            'sku' => 'SKU-RECEIVE',
            'name' => $localName,
            'is_active' => true,
        ]);
        $this->publishAuthoritativeSnapshot($account, ['name']);
        app(FieldMappingMutationService::class)->confirm(
            $account,
            $configuration->id,
            $this->productBinding('name')->id,
            'name',
        );
        $configuration = $configuration->fresh();
        $actor = $this->createStaffUser(UserRole::Manager);
        $membership = $this->grantExactWorkspacePermissions(
            $workspace, $actor, [WorkspacePermissions::RUN_SYNC_LIVE],
        );
        $link = ExternalRecordLink::withoutWorkspaceScope()->create(
            $this->merchantConfirmedParentLinkAttributes(
                $workspace,
                $account->id,
                $product,
                'SKU-RECEIVE',
                '77',
                $membership,
            ),
        );
        $transport = $this->bindTransport(function (ConnectorOutboundRequest $request, int $count) use (
            $proposalRemoteName,
            $applyRemoteName,
            $beforeApplyResponse,
        ): ConnectorHttpResult {
            if ($count === 2 && $beforeApplyResponse !== null) {
                $beforeApplyResponse();
            }
            $name = $count === 1 ? $proposalRemoteName : ($applyRemoteName ?? $proposalRemoteName);

            return new ConnectorHttpResult(200, [], json_encode([
                'id' => 77,
                'sku' => 'SKU-RECEIVE',
                'type_id' => 'simple',
                'name' => $name,
            ], JSON_THROW_ON_ERROR));
        });

        $proposal = app(AdobeProductReceiveProposalService::class)->build(
            actorUserId: $actor->id,
            workspaceId: $workspace->id,
            connectorAccountId: $account->id,
            targetType: FieldObjectType::Product,
            targetId: $product->id,
        );

        return compact(
            'workspace',
            'account',
            'configuration',
            'product',
            'actor',
            'membership',
            'link',
            'transport',
            'proposal',
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function setOnlyDynamicSelectFixture(int $documentSetId = 10): array
    {
        $workspace = $this->defaultWorkspace();
        $account = $this->createConnectorAccount($workspace);
        $configuration = SyncConfiguration::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'connector_account_id' => $account->id,
            'data_domain' => SyncDataDomain::Products,
            'external_context' => [],
            'enabled_operations' => [SyncSemanticOperation::Import->value],
            'operational_state' => SyncConfigurationOperationalState::Enabled,
            'configuration_revision' => hash('sha256', 'set-only-apply-'.Str::uuid()),
        ]);
        $product = Product::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'onec_guid' => (string) Str::uuid(),
            'sku' => 'SET-ONLY-P',
            'name' => 'Set Only Apply',
            'is_active' => true,
        ]);
        $variant = ProductVariant::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'product_id' => $product->id,
            'onec_guid' => (string) Str::uuid(),
            'sku' => 'SET-ONLY-V',
            'is_active' => true,
        ]);
        $definition = FieldDefinition::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'code' => 'merchant_color_set_only',
            'data_type' => AttributeDataType::Select,
            'scope' => AttributeScope::WorkspaceCustom,
            'localized_labels' => ['uk' => 'Set Only Color'],
            'description' => null,
            'validation_rules' => ['options' => [
                ['code' => 'internal_red', 'labels' => ['uk' => 'Red']],
            ]],
            'is_localizable' => false,
            'is_multi_value' => false,
            'status' => AttributeStatus::Active,
        ]);
        $binding = FieldBinding::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'field_definition_id' => $definition->id,
            'object_type' => FieldObjectType::ProductVariant,
            'storage_type' => AttributeStorageType::Dynamic,
            'storage_path' => null,
            'field_group' => 'characteristics',
            'is_required' => false,
            'is_filterable' => false,
            'is_sortable' => false,
            'visibility_settings' => ['admin' => true, 'b2b' => true, 'channels' => []],
            'sort_order' => 100,
            'status' => AttributeStatus::Active,
        ]);
        $set = $this->attributeSet($account, 10, 'Set Only');
        $this->attributeSetMembership($account, $set, 'merchant_color_set_only');
        $this->publishAuthoritativeSnapshot($account, ['name', 'merchant_color_set_only']);
        app(FieldMappingMutationService::class)->confirm(
            $account,
            $configuration->id,
            $this->productBinding('name')->id,
            'name',
        );
        app(FieldMappingMutationService::class)->confirm(
            $account,
            $configuration->id,
            $binding->id,
            'merchant_color_set_only',
            $set->id,
        );
        $mapping = FieldMapping::withoutWorkspaceScope()
            ->where('sync_configuration_id', $configuration->id)
            ->where('field_binding_id', $binding->id)
            ->sole();
        app(FieldOptionMappingMutationService::class)->replaceAuthoritativeSet(
            $account,
            $configuration->id,
            $mapping->id,
            [['internal_option_key' => 'internal_red', 'external_option_value' => '902']],
        );
        $configuration = $configuration->fresh();

        $actor = $this->createStaffUser(UserRole::Manager);
        $membership = $this->grantExactWorkspacePermissions(
            $workspace,
            $actor,
            [WorkspacePermissions::RUN_SYNC_LIVE],
        );
        ExternalRecordLink::withoutWorkspaceScope()->create(
            $this->merchantConfirmedVariantLinkAttributes(
                $workspace,
                $account->id,
                $variant,
                'SET-ONLY-V',
                '88',
                $membership,
            ),
        );

        $this->bindTransport(function (ConnectorOutboundRequest $request, int $count) use ($documentSetId): ConnectorHttpResult {
            return new ConnectorHttpResult(200, [], json_encode([
                'id' => 88,
                'sku' => 'SET-ONLY-V',
                'type_id' => 'simple',
                'attribute_set_id' => $documentSetId,
                'name' => 'Set Only Apply',
                'custom_attributes' => [
                    ['attribute_code' => 'merchant_color_set_only', 'value' => '902'],
                ],
            ], JSON_THROW_ON_ERROR));
        });

        $proposal = app(AdobeProductReceiveProposalService::class)->build(
            actorUserId: $actor->id,
            workspaceId: $workspace->id,
            connectorAccountId: $account->id,
            targetType: FieldObjectType::ProductVariant,
            targetId: $variant->id,
        );

        return compact('workspace', 'account', 'configuration', 'variant', 'binding', 'actor', 'proposal');
    }

    private function attributeSet(ConnectorAccount $account, int $providerId, string $name): AdobeProductAttributeSet
    {
        $source = app(ConnectorDiscoverySourceResolver::class)->resolve($account);

        return AdobeProductAttributeSet::withoutWorkspaceScope()->create([
            'workspace_id' => $account->workspace_id,
            'connector_account_id' => $account->id,
            'connector_schema_source_id' => $source->id,
            'provider_attribute_set_id' => $providerId,
            'name' => $name,
            'first_seen_at' => now(),
            'last_seen_at' => now(),
        ]);
    }

    private function attributeSetMembership(
        ConnectorAccount $account,
        AdobeProductAttributeSet $set,
        string $externalKey,
    ): void {
        $source = app(ConnectorDiscoverySourceResolver::class)->resolve($account);
        $lineage = AdobeProductAttributeLineage::withoutWorkspaceScope()->create([
            'workspace_id' => $account->workspace_id,
            'connector_account_id' => $account->id,
            'connector_schema_source_id' => $source->id,
            'provider_attribute_id' => abs(crc32($externalKey)),
            'last_external_field_key' => $externalKey,
            'first_seen_at' => now(),
            'last_seen_at' => now(),
            'missing_since' => null,
        ]);
        AdobeProductAttributeSetMembership::withoutWorkspaceScope()->create([
            'workspace_id' => $account->workspace_id,
            'connector_account_id' => $account->id,
            'connector_schema_source_id' => $source->id,
            'adobe_product_attribute_set_id' => $set->id,
            'adobe_product_attribute_lineage_id' => $lineage->id,
            'first_seen_at' => now(),
            'last_seen_at' => now(),
            'missing_since' => null,
        ]);
    }

    private function bindTransport(callable $responder): RecordingConnectorHttpTransport
    {
        $transport = new RecordingConnectorHttpTransport(
            \Closure::fromCallable($responder),
        );
        $this->app->instance(ConnectorHttpTransport::class, $transport);

        return $transport;
    }
}
