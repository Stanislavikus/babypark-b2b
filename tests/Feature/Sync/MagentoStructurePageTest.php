<?php

namespace Tests\Feature\Sync;

use App\Enums\ConnectorAccountConnectionStatus;
use App\Enums\ConnectorStructureRefreshRunStatus;
use App\Enums\UserRole;
use App\Filament\Pages\Sync\ManageAdobeStructure;
use App\Jobs\Connectors\AdobeMagentoStructureRefreshJob;
use App\Models\AdobeProductAttributeSet;
use App\Models\AdobeProductCategory;
use App\Models\Category;
use App\Models\ConnectorCategoryMapping;
use App\Models\ConnectorStructureRefreshRun;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Connectors\ConnectorDiscoverySourceResolver;
use App\Support\Connectors\AdobePaaS\RemoteCatalog\AdobeRemoteCatalogCategoryCatalogue;
use App\Support\Connectors\AdobePaaS\RemoteCatalog\AdobeRemoteCatalogCategoryCatalogueReader;
use Carbon\CarbonImmutable;
use App\Services\Sync\ConnectorCategoryMappingMutationService;
use App\Services\Sync\ConnectorCategoryMappingSnapshotService;
use App\Services\Sync\MagentoCategoryMappingSuggestionService;
use App\Services\Sync\MagentoCategoryNameMatchScorer;
use App\Support\Workspace\WorkspacePermissions;
use Database\Seeders\ConnectorFoundationSeeder;
use Database\Seeders\WorkspaceRbacPermissionSeeder;
use Database\Seeders\WorkspaceSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use App\Support\Connectors\Transport\ConnectorHttpResult;
use App\Support\Connectors\Transport\ConnectorHttpTransport;
use App\Support\Connectors\Transport\ConnectorOutboundRequest;
use App\Support\Connectors\Transport\ConnectorTransportLimits;
use GuzzleHttp\Psr7\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Support\Connectors\RecordingConnectorHttpTransport;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\CreatesConnectorAccountFixtures;
use Tests\Concerns\InteractsWithWorkspaceRbac;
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

        $this->expectException(\Illuminate\Validation\ValidationException::class);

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
                public function readCatalogue(\App\Support\Connectors\AdobePaaS\AdobePaaSRequestContext $context): AdobeRemoteCatalogCategoryCatalogue
                {
                    throw new \RuntimeException('category read failed');
                }
            },
        );

        (new AdobeMagentoStructureRefreshJob(
            (string) $account->workspace_id,
            (string) $account->id,
            (string) Str::uuid(),
        ))->handle(app(\App\Services\Sync\AdobeMagentoStructureRefreshService::class));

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

            public function readCatalogue(\App\Support\Connectors\AdobePaaS\AdobePaaSRequestContext $context): AdobeRemoteCatalogCategoryCatalogue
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
        ))->handle(app(\App\Services\Sync\AdobeMagentoStructureRefreshService::class));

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
                public function readCatalogue(\App\Support\Connectors\AdobePaaS\AdobePaaSRequestContext $context): AdobeRemoteCatalogCategoryCatalogue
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
}