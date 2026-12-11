<?php

namespace Tests\Feature\Sync;

use App\Enums\ConnectorAccountConnectionStatus;
use App\Enums\ConnectorStructureRefreshRunStatus;
use App\Enums\SyncDataDomain;
use App\Enums\UserRole;
use App\Filament\Pages\Sync\ManageAdobeStructure;
use App\Jobs\Connectors\AdobeMagentoStructureRefreshJob;
use App\Models\AdobeProductAttributeLineage;
use App\Models\AdobeProductAttributeSet;
use App\Models\AdobeProductAttributeSetMembership;
use App\Models\AdobeProductCategory;
use App\Models\Category;
use App\Models\ConnectorCategoryMapping;
use App\Models\ConnectorDiscoveryRun;
use App\Models\ConnectorSchemaSnapshot;
use App\Models\ConnectorSchemaSnapshotField;
use App\Models\ConnectorStructureRefreshRun;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Connectors\AdobeRemoteCatalogProjectionService;
use App\Services\Connectors\ConnectorDiscoverySourceResolver;
use App\Services\Connectors\RemoteCatalogScanService;
use App\Services\Sync\AdobeMagentoStructureAttributeSetReadService;
use App\Services\Sync\AdobeMagentoStructureReadService;
use App\Services\Sync\AdobeMagentoStructureRefreshDispatchService;
use App\Services\Sync\AdobeMagentoStructureRefreshReadService;
use App\Services\Sync\AdobeMagentoStructureRefreshService;
use App\Services\Sync\ConnectorCategoryMappingMutationService;
use App\Services\Sync\ConnectorCategoryMappingSnapshotService;
use App\Services\Sync\MagentoCategoryMappingSuggestionService;
use App\Services\Sync\MagentoCategoryNameMatchScorer;
use App\Support\Connectors\AdobePaaS\AdobePaaSRequestContext;
use App\Support\Connectors\AdobePaaS\EntityTrust\AdobeConnectorAccountTargetSnapshotResolver;
use App\Support\Connectors\AdobePaaS\RemoteCatalog\AdobeRemoteCatalogCategoryCatalogue;
use App\Support\Connectors\AdobePaaS\RemoteCatalog\AdobeRemoteCatalogCategoryCatalogueReader;
use App\Support\Connectors\RemoteCatalog\RemoteCatalogItemCandidate;
use App\Support\Connectors\RemoteCatalog\RemoteCatalogItemCategoryCandidate;
use App\Support\Connectors\Transport\ConnectorHttpResult;
use App\Support\Connectors\Transport\ConnectorHttpTransport;
use App\Support\Connectors\Transport\ConnectorOutboundRequest;
use App\Support\Connectors\Transport\ConnectorTransportLimits;
use App\Support\Workspace\WorkspacePermissions;
use Carbon\CarbonImmutable;
use Database\Seeders\ConnectorFoundationSeeder;
use Database\Seeders\WorkspaceRbacPermissionSeeder;
use Database\Seeders\WorkspaceSeeder;
use Filament\Facades\Filament;
use GuzzleHttp\Psr7\Request;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use ReflectionMethod;
use Tests\Concerns\CreatesConnectorAccountFixtures;
use Tests\Concerns\InteractsWithWorkspaceRbac;
use Tests\Support\Connectors\RecordingConnectorHttpTransport;
use Tests\TestCase;

final class MagentoStructurePageTest extends TestCase
{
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

        $this->workspace = $this->defaultWorkspace();
        $this->actor = $this->createStaffUser(UserRole::Admin);
        $this->grantExactWorkspacePermissions($this->workspace, $this->actor, [
            WorkspacePermissions::VIEW_CONNECTOR_ACCOUNTS,
            WorkspacePermissions::MANAGE_SYNC_CONFIGURATIONS,
            WorkspacePermissions::RUN_SYNC_PREVIEW,
        ]);

        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    #[Test]
    public function workspace_isolation_blocks_foreign_mapping_write(): void
    {
        $account = $this->createConnectorAccount($this->workspace, [
            'connection_status' => ConnectorAccountConnectionStatus::Connected,
        ]);
        $foreign = Workspace::query()->create(['name' => 'Foreign', 'is_default' => false]);
        $foreignCategory = Category::withoutWorkspaceScope()->create([
            'workspace_id' => $foreign->id,
            'name' => 'Foreign category',
        ]);
        $this->seedMagentoCategory($account, '9', 'Magento');

        $this->expectException(ValidationException::class);

        app(ConnectorCategoryMappingMutationService::class)->save(
            $this->actor,
            $this->workspace,
            $account,
            (int) $foreignCategory->id,
            '9',
            null,
        );
    }

    #[Test]
    public function mapping_snapshot_revision_includes_attribute_set_id(): void
    {
        $account = $this->createConnectorAccount($this->workspace);
        $category = Category::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'name' => 'Local',
        ]);
        $set = $this->attributeSet($account, 4, 'Default');

        ConnectorCategoryMapping::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'connector_account_id' => $account->id,
            'category_id' => $category->id,
            'external_category_id' => '10',
            'adobe_product_attribute_set_id' => $set->id,
        ]);

        $service = app(ConnectorCategoryMappingSnapshotService::class);
        $withoutSet = $service->revisionFromPayload([[
            'category_id' => (int) $category->id,
            'external_category_id' => '10',
            'adobe_product_attribute_set_id' => null,
        ]]);
        $withSet = $service->revisionFromPayload([[
            'category_id' => (int) $category->id,
            'external_category_id' => '10',
            'adobe_product_attribute_set_id' => (string) $set->id,
        ]]);

        $this->assertNotSame($withoutSet, $withSet);
    }

    #[Test]
    public function accept_green_suggestions_is_atomic(): void
    {
        $account = $this->createConnectorAccount($this->workspace, [
            'connection_status' => ConnectorAccountConnectionStatus::Connected,
        ]);
        $masterA = Category::withoutWorkspaceScope()->create(['workspace_id' => $this->workspace->id, 'name' => 'Візочки']);
        $masterB = Category::withoutWorkspaceScope()->create(['workspace_id' => $this->workspace->id, 'name' => 'Shoes']);
        $this->seedMagentoCategory($account, '101', 'Візочки');
        $this->seedMagentoCategory($account, '102', 'Інше');

        Livewire::actingAs($this->actor)
            ->test(ManageAdobeStructure::class, ['account' => $account->id])
            ->call('acceptGreenSuggestions');

        $this->assertDatabaseHas('connector_category_mappings', [
            'workspace_id' => $this->workspace->id,
            'connector_account_id' => $account->id,
            'category_id' => $masterA->id,
            'external_category_id' => '101',
        ]);
        $this->assertDatabaseMissing('connector_category_mappings', [
            'category_id' => $masterB->id,
        ]);
    }

    #[Test]
    public function predominant_set_is_empty_on_tie(): void
    {
        $account = $this->createConnectorAccount($this->workspace);
        $service = app(MagentoCategoryMappingSuggestionService::class);

        $result = $service->predominantSetsByExternalCategory($account, null);

        $this->assertSame([], $result);
    }

    #[Test]
    public function manage_adobe_structure_mounts_with_populated_remote_catalog_snapshot(): void
    {
        $account = $this->createConnectorAccount($this->workspace, [
            'connection_status' => ConnectorAccountConnectionStatus::Connected,
        ]);
        $master = Category::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'name' => 'Візочки',
        ]);
        $this->seedMagentoCategory($account, '101', 'Візочки');
        $setMajority = $this->attributeSet($account, 4, 'Majority Set');
        $setMinority = $this->attributeSet($account, 5, 'Minority Set');
        $this->publishRemoteCatalogItems($account, [
            new RemoteCatalogItemCandidate('1', 'SKU-1', 'One', externalAttributeSetId: 4, categories: [
                new RemoteCatalogItemCategoryCandidate('101'),
            ]),
            new RemoteCatalogItemCandidate('2', 'SKU-2', 'Two', externalAttributeSetId: 4, categories: [
                new RemoteCatalogItemCategoryCandidate('101'),
            ]),
            new RemoteCatalogItemCandidate('3', 'SKU-3', 'Three', externalAttributeSetId: 5, categories: [
                new RemoteCatalogItemCategoryCandidate('101'),
            ]),
            new RemoteCatalogItemCandidate('4', 'SKU-4', 'Four', externalAttributeSetId: 4, categories: [
                new RemoteCatalogItemCategoryCandidate('102'),
            ]),
            new RemoteCatalogItemCandidate('5', 'SKU-5', 'Five', externalAttributeSetId: 5, categories: [
                new RemoteCatalogItemCategoryCandidate('102'),
            ]),
        ]);
        $snapshot = app(AdobeRemoteCatalogProjectionService::class)->currentSnapshot($account);
        $predominant = app(MagentoCategoryMappingSuggestionService::class)
            ->predominantSetsByExternalCategory($account, $snapshot);
        $this->assertArrayHasKey('set_id', $predominant['102']);
        $this->assertNull($predominant['102']['set_id']);
        $this->assertSame(0, $predominant['102']['count']);

        $this->actingAs($this->actor);
        Filament::setCurrentPanel('admin');
        Filament::setTenant($this->workspace);

        $component = Livewire::test(ManageAdobeStructure::class, ['account' => $account->id]);

        $suggestions = $component->get('categoriesModel')['suggestions'] ?? [];
        $this->assertArrayHasKey($master->id, $suggestions);
        $this->assertSame((string) $setMajority->id, $suggestions[$master->id]['adobe_product_attribute_set_id']);
        $this->assertSame(2, $suggestions[$master->id]['predominant_count'] ?? 0);
        $this->assertSame(3, $suggestions[$master->id]['predominant_total'] ?? 0);
    }

    #[Test]
    public function structure_refresh_diff_counts_rename_as_changed(): void
    {
        $service = (new ReflectionMethod(AdobeMagentoStructureRefreshService::class, '__construct'))
            ->getDeclaringClass()
            ->newInstanceWithoutConstructor();
        $method = new ReflectionMethod($service, 'diffBucket');
        $method->setAccessible(true);

        $before = [
            '1' => ['missing_since' => null, 'name' => 'Old name'],
        ];
        $after = [
            '1' => ['missing_since' => null, 'name' => 'New name'],
        ];

        $diff = $method->invoke($service, $before, $after);

        $this->assertSame(['new' => 0, 'missing' => 0, 'changed' => 1], $diff);

        $stable = $method->invoke($service, $after, $after);

        $this->assertSame(['new' => 0, 'missing' => 0, 'changed' => 0], $stable);
    }

    #[Test]
    public function stale_running_refresh_run_is_not_considered_active(): void
    {
        $account = $this->createConnectorAccount($this->workspace, [
            'connection_status' => ConnectorAccountConnectionStatus::Connected,
        ]);
        $reader = app(AdobeMagentoStructureRefreshReadService::class);

        ConnectorStructureRefreshRun::withoutWorkspaceScope()->create([
            'id' => (string) Str::uuid(),
            'workspace_id' => $this->workspace->id,
            'connector_account_id' => $account->id,
            'started_at' => CarbonImmutable::now()->subMinutes(30),
            'status' => ConnectorStructureRefreshRunStatus::Running,
        ]);

        $this->assertFalse($reader->isRunning($account));

        Queue::fake();
        app(AdobeMagentoStructureRefreshDispatchService::class)->dispatch(
            $this->actor,
            $this->workspace,
            (string) $account->id,
        );
        Queue::assertPushed(AdobeMagentoStructureRefreshJob::class);

        $stale = ConnectorStructureRefreshRun::withoutWorkspaceScope()
            ->where('connector_account_id', $account->id)
            ->orderBy('started_at')
            ->first();
        $this->assertSame(ConnectorStructureRefreshRunStatus::Failed, $stale?->status);
        $this->assertSame(
            AdobeMagentoStructureRefreshReadService::STALE_RUNNING_FAILURE_MESSAGE,
            $stale?->error_message,
        );

        ConnectorStructureRefreshRun::withoutWorkspaceScope()->create([
            'id' => (string) Str::uuid(),
            'workspace_id' => $this->workspace->id,
            'connector_account_id' => $account->id,
            'started_at' => CarbonImmutable::now()->subMinutes(5),
            'status' => ConnectorStructureRefreshRunStatus::Running,
        ]);

        $this->assertTrue($reader->isRunning($account));

        $this->expectException(AuthorizationException::class);
        app(AdobeMagentoStructureRefreshDispatchService::class)->dispatch(
            $this->actor,
            $this->workspace,
            (string) $account->id,
        );
    }

    #[Test]
    public function attribute_set_summaries_count_required_fields_from_account_schema_snapshot(): void
    {
        $account = $this->createConnectorAccount($this->workspace);
        [$set, $lineages] = $this->attributeSetWithSchemaFields($account, requiredFieldCount: 3, optionalFieldCount: 7);

        $summaries = app(AdobeMagentoStructureReadService::class)->attributeSetSummaries($account);

        $this->assertSame(3, $summaries[(string) $set->id]['required_count'] ?? 0);
        $this->assertSame(10, $summaries[(string) $set->id]['field_count'] ?? 0);
        $this->assertCount(10, $lineages);
    }

    #[Test]
    public function attribute_set_field_metadata_is_scoped_to_connector_account_schema_snapshot(): void
    {
        $accountA = $this->createConnectorAccount($this->workspace, ['name' => 'Adobe A']);
        $accountB = $this->createConnectorAccount($this->workspace, ['name' => 'Adobe B']);
        $setA = $this->attributeSet($accountA, 4, 'Default');
        $setB = $this->attributeSet($accountB, 4, 'Default');

        $this->schemaFieldForAccount($accountA, 'shared_attr', 'Label A', true, $setA);
        $this->schemaFieldForAccount($accountB, 'shared_attr', 'Label B', false, $setB);

        $detailA = app(AdobeMagentoStructureAttributeSetReadService::class)
            ->read($accountA, (string) $setA->id)['detail'];
        $attributesA = collect($detailA['groups'] ?? [])
            ->flatMap(static fn (array $group): array => $group['attributes'])
            ->keyBy('external_field_key');

        $this->assertSame('Label A', $attributesA->get('shared_attr')['label'] ?? null);
        $this->assertTrue($attributesA->get('shared_attr')['is_required'] ?? false);
    }

    #[Test]
    public function stale_banner_when_no_successful_refresh(): void
    {
        $account = $this->createConnectorAccount($this->workspace, [
            'connection_status' => ConnectorAccountConnectionStatus::Connected,
        ]);
        $this->seedMagentoCategory($account, '1', 'Root');

        $this->actingAs($this->actor);
        Filament::setCurrentPanel('admin');
        Filament::setTenant($this->workspace);

        Livewire::actingAs($this->actor)
            ->test(ManageAdobeStructure::class, ['account' => $account->id])
            ->assertSet('refreshModel.stale', true);
    }

    #[Test]
    public function schedule_lists_structure_refresh_coordinator(): void
    {
        Artisan::call('schedule:list');
        $output = Artisan::output();

        $this->assertStringContainsString('connectors:dispatch-adobe-magento-structure-refresh', $output);
    }

    #[Test]
    public function structure_refresh_records_failure_without_throwing(): void
    {
        $account = $this->createConnectorAccount($this->workspace);

        $this->app->instance(
            ConnectorHttpTransport::class,
            new RecordingConnectorHttpTransport(fn (): ConnectorHttpResult => $this->responseJson(['items' => [], 'total_count' => 0])),
        );
        $this->bindStructureRefreshDoubles(
            categoryReader: new class implements AdobeRemoteCatalogCategoryCatalogueReader
            {
                public function readCatalogue(AdobePaaSRequestContext $context): AdobeRemoteCatalogCategoryCatalogue
                {
                    throw new \RuntimeException('category read failed');
                }
            },
        );

        (new AdobeMagentoStructureRefreshJob(
            (string) $account->workspace_id,
            (string) $account->id,
            (string) Str::uuid(),
        ))->handle(app(AdobeMagentoStructureRefreshService::class));

        $run = ConnectorStructureRefreshRun::withoutWorkspaceScope()
            ->where('connector_account_id', $account->id)
            ->latest('started_at')
            ->first();

        $this->assertNotNull($run);
        $this->assertSame(ConnectorStructureRefreshRunStatus::Failed, $run->status);
        $this->assertStringContainsString('category read failed', (string) $run->error_message);
    }

    #[Test]
    public function name_scorer_threshold_is_point_eight_five(): void
    {
        $this->assertSame(0.85, app(MagentoCategoryNameMatchScorer::class)->greenThreshold());
    }

    #[Test]
    public function structure_refresh_job_uses_get_requests_only(): void
    {
        $account = $this->createConnectorAccount($this->workspace);
        $transport = new RecordingConnectorHttpTransport(function (ConnectorOutboundRequest $request, int $count): ConnectorHttpResult {
            if (strtoupper($request->request->getMethod()) !== 'GET') {
                throw new \RuntimeException('Non-GET request: '.$request->request->getMethod());
            }

            return $count === 1
                ? $this->responseJson(['items' => [], 'total_count' => 0])
                : $this->minimalAttributeStructureResponse((string) $request->request->getUri());
        });
        $this->app->instance(ConnectorHttpTransport::class, $transport);
        $this->app->instance(AdobeRemoteCatalogCategoryCatalogueReader::class, new class($transport) implements AdobeRemoteCatalogCategoryCatalogueReader
        {
            public function __construct(private RecordingConnectorHttpTransport $transport) {}

            public function readCatalogue(AdobePaaSRequestContext $context): AdobeRemoteCatalogCategoryCatalogue
            {
                $this->transport->send(new ConnectorOutboundRequest(
                    new Request('GET', 'https://example.com/rest/default/V1/categories/list'),
                    new ConnectorTransportLimits(10, 30, 1024),
                ));

                return new AdobeRemoteCatalogCategoryCatalogue(CarbonImmutable::now(), []);
            }
        });
        (new AdobeMagentoStructureRefreshJob(
            (string) $account->workspace_id,
            (string) $account->id,
            (string) Str::uuid(),
        ))->handle(app(AdobeMagentoStructureRefreshService::class));

        $this->assertGreaterThan(0, $transport->sendCount);
        foreach ($transport->recordedRequests as $recorded) {
            $this->assertSame('GET', strtoupper($recorded->request->getMethod()));
        }
    }

    private function bindStructureRefreshDoubles(
        ?AdobeRemoteCatalogCategoryCatalogueReader $categoryReader = null,
    ): void {
        $this->app->instance(
            AdobeRemoteCatalogCategoryCatalogueReader::class,
            $categoryReader ?? new class implements AdobeRemoteCatalogCategoryCatalogueReader
            {
                public function readCatalogue(AdobePaaSRequestContext $context): AdobeRemoteCatalogCategoryCatalogue
                {
                    return new AdobeRemoteCatalogCategoryCatalogue(CarbonImmutable::now(), [[
                        'external_category_id' => '2',
                        'parent_external_category_id' => '1',
                        'name' => 'Child',
                        'provider_path' => '1/2',
                        'breadcrumb' => 'Root / Child',
                        'level' => 2,
                        'position' => 1,
                        'is_active' => true,
                    ]]);
                }
            },
        );

    }

    private function seedMagentoCategory($account, string $externalId, string $name): AdobeProductCategory
    {
        return AdobeProductCategory::withoutWorkspaceScope()->create([
            'workspace_id' => $account->workspace_id,
            'connector_account_id' => $account->id,
            'external_category_id' => $externalId,
            'parent_external_category_id' => null,
            'name' => $name,
            'provider_path' => $name,
            'breadcrumb' => $name,
            'level' => 1,
            'position' => 1,
            'is_active' => true,
            'first_seen_at' => now(),
            'last_seen_at' => now(),
            'missing_since' => null,
        ]);
    }

    private function minimalAttributeStructureResponse(string $uri): ConnectorHttpResult
    {
        if (str_contains($uri, '/V1/products/attributes?')) {
            return $this->responseJson([
                'items' => [[
                    'attribute_id' => 100,
                    'attribute_code' => 'merchant_text',
                    'frontend_input' => 'text',
                    'scope' => 'global',
                    'is_required' => false,
                    'options' => [],
                ]],
                'total_count' => 1,
            ]);
        }

        if (str_contains($uri, '/attribute-sets/sets/list')) {
            return $this->responseJson([
                'items' => [['attribute_set_id' => 4, 'attribute_set_name' => 'Default', 'entity_type_id' => 4]],
                'total_count' => 1,
            ]);
        }

        if (str_contains($uri, '/attribute-sets/groups/list')) {
            return $this->responseJson(['items' => [], 'total_count' => 0]);
        }

        if (str_contains($uri, '/attribute-sets/4/attributes')) {
            return $this->responseJson([['attribute_id' => 100, 'attribute_code' => 'merchant_text']]);
        }

        return new ConnectorHttpResult(404, [], '{}');
    }

    private function responseJson(array $payload): ConnectorHttpResult
    {
        return new ConnectorHttpResult(
            200,
            ['content-type' => ['application/json']],
            json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        );
    }

    private function attributeSet($account, int $providerId, string $name): AdobeProductAttributeSet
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

    /**
     * @param  list<RemoteCatalogItemCandidate>  $items
     */
    private function publishRemoteCatalogItems($account, array $items): void
    {
        $scans = app(RemoteCatalogScanService::class);
        $scan = $scans->begin(
            $account,
            SyncDataDomain::Products,
            app(AdobeConnectorAccountTargetSnapshotResolver::class)->resolve($account)->toEnvelopeArray(),
            count($items),
        );
        $scans->append($scan, $items);
        $scans->publish($scan);
    }

    private function authoritativeSchemaSnapshot($account): ConnectorSchemaSnapshot
    {
        $source = app(ConnectorDiscoverySourceResolver::class)->resolve($account);
        $run = ConnectorDiscoveryRun::withoutWorkspaceScope()->create(
            ConnectorDiscoveryRun::factory()->succeeded()->make([
                'workspace_id' => $account->workspace_id,
                'connector_account_id' => $account->id,
                'connector_schema_source_id' => $source->id,
            ])->getAttributes(),
        );

        return ConnectorSchemaSnapshot::withoutWorkspaceScope()->create([
            'workspace_id' => $account->workspace_id,
            'connector_account_id' => $account->id,
            'connector_schema_source_id' => $source->id,
            'discovery_run_id' => $run->id,
            'previous_snapshot_id' => null,
            'schema_version' => $source->schema_version,
            'field_count' => 1,
            'canonical_hash' => hash('sha256', (string) Str::uuid()),
            'canonical_hash_version' => 'v2',
            'captured_at' => now(),
        ]);
    }

    private function schemaFieldForAccount(
        $account,
        string $fieldKey,
        string $label,
        bool $required,
        AdobeProductAttributeSet $set,
        ?ConnectorSchemaSnapshot $snapshot = null,
    ): AdobeProductAttributeLineage {
        $source = app(ConnectorDiscoverySourceResolver::class)->resolve($account);
        $snapshot ??= $this->authoritativeSchemaSnapshot($account);
        ConnectorSchemaSnapshotField::withoutWorkspaceScope()->create([
            'workspace_id' => $account->workspace_id,
            'snapshot_id' => $snapshot->id,
            'external_field_key' => $fieldKey,
            'external_label' => $label,
            'normalization_status' => 'normalized',
            'normalization_failure_reason' => null,
            'normalized_data_type' => 'text',
            'is_required' => $required,
            'is_multi_value' => false,
            'is_localizable' => false,
            'external_scope' => 'global',
            'normalized_payload' => [
                'provider_metadata' => [
                    'frontend_input' => 'text',
                    'scope' => 'global',
                    'is_user_defined' => true,
                ],
                'provider_metadata_version' => 'adobe.product_attribute.v1',
            ],
            'canonical_hash' => hash('sha256', $snapshot->id.':'.$fieldKey),
            'sort_order' => 1,
        ]);

        $lineage = AdobeProductAttributeLineage::withoutWorkspaceScope()->create([
            'workspace_id' => $account->workspace_id,
            'connector_account_id' => $account->id,
            'connector_schema_source_id' => $source->id,
            'provider_attribute_id' => abs(crc32($fieldKey)),
            'last_external_field_key' => $fieldKey,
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

        return $lineage;
    }

    /**
     * @return array{0: AdobeProductAttributeSet, 1: list<AdobeProductAttributeLineage>}
     */
    private function attributeSetWithSchemaFields(
        $account,
        int $requiredFieldCount,
        int $optionalFieldCount,
    ): array {
        $set = $this->attributeSet($account, 88, 'Counted Set');
        $snapshot = $this->authoritativeSchemaSnapshot($account);
        $lineages = [];

        for ($i = 0; $i < $requiredFieldCount; $i++) {
            $lineages[] = $this->schemaFieldForAccount($account, 'required_'.$i, 'Required '.$i, true, $set, $snapshot);
        }

        for ($i = 0; $i < $optionalFieldCount; $i++) {
            $lineages[] = $this->schemaFieldForAccount($account, 'optional_'.$i, 'Optional '.$i, false, $set, $snapshot);
        }

        return [$set, $lineages];
    }
}
