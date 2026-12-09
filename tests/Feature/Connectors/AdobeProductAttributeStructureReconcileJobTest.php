<?php

namespace Tests\Feature\Connectors;

use App\Enums\RemoteCatalogScanStatus;
use App\Enums\SyncDataDomain;
use App\Jobs\Connectors\AdobeProductAttributeStructureReconcileJob;
use App\Jobs\Connectors\AdobeRemoteCatalogScanJob;
use App\Models\AdobeProductAttributeSet;
use App\Models\AdobeProductCategoryCatalogueState;
use App\Models\RemoteCatalogScan;
use App\Models\Workspace;
use App\Services\Connectors\AdobeProductAttributeStructureReconciler;
use App\Support\Connectors\AdobePaaS\RemoteCatalog\AdobeRemoteCatalogReadException;
use App\Support\Connectors\AdobePaaS\RemoteCatalog\AdobeRemoteCatalogScanner;
use App\Support\Connectors\Transport\ConnectorHttpResult;
use App\Support\Connectors\Transport\ConnectorHttpTransport;
use App\Support\Connectors\Transport\ConnectorOutboundRequest;
use App\Support\Connectors\Transport\ConnectorTransportException;
use App\Support\Connectors\Transport\TransportFailureReason;
use Carbon\CarbonImmutable;
use Database\Seeders\ConnectorFoundationSeeder;
use Database\Seeders\WorkspaceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\CreatesConnectorAccountFixtures;
use Tests\Support\Connectors\RecordingConnectorHttpTransport;
use Tests\TestCase;

class AdobeProductAttributeStructureReconcileJobTest extends TestCase
{
    use CreatesConnectorAccountFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(WorkspaceSeeder::class);
        $this->seed(ConnectorFoundationSeeder::class);
    }

    #[Test]
    public function successful_remote_catalog_scan_dispatches_attribute_structure_job_once(): void
    {
        Bus::fake([AdobeProductAttributeStructureReconcileJob::class]);

        $account = $this->createConnectorAccount();
        $this->bindZeroProductRemoteCatalogTransport();

        (new AdobeRemoteCatalogScanJob(
            (string) $account->workspace_id,
            (string) $account->id,
            (string) Str::uuid(),
        ))->handle(app(AdobeRemoteCatalogScanner::class));

        Bus::assertDispatchedTimes(AdobeProductAttributeStructureReconcileJob::class, 1);
        Bus::assertDispatched(
            AdobeProductAttributeStructureReconcileJob::class,
            fn (AdobeProductAttributeStructureReconcileJob $job): bool => $job->workspaceId() === (string) $account->workspace_id
                && $job->connectorAccountId() === (string) $account->id,
        );
    }

    #[Test]
    public function failed_remote_catalog_scan_does_not_dispatch_attribute_structure_job(): void
    {
        Bus::fake([AdobeProductAttributeStructureReconcileJob::class]);

        $account = $this->createConnectorAccount();
        $transport = new RecordingConnectorHttpTransport(function (): ConnectorHttpResult {
            throw new ConnectorTransportException(TransportFailureReason::OtherTransportFailure);
        });
        $this->app->instance(ConnectorHttpTransport::class, $transport);

        try {
            (new AdobeRemoteCatalogScanJob(
                (string) $account->workspace_id,
                (string) $account->id,
                (string) Str::uuid(),
            ))->handle(app(AdobeRemoteCatalogScanner::class));
            $this->fail('Expected scan to throw.');
        } catch (AdobeRemoteCatalogReadException) {
        }

        Bus::assertNotDispatched(AdobeProductAttributeStructureReconcileJob::class);
    }

    #[Test]
    public function attribute_structure_job_failure_does_not_fail_or_alter_completed_remote_catalog_scan(): void
    {
        $account = $this->createConnectorAccount();
        $capturedAt = CarbonImmutable::parse('2026-09-20 10:00:00');

        DB::table('adobe_product_categories')->insert([
            'id' => (string) Str::uuid(),
            'workspace_id' => $account->workspace_id,
            'connector_account_id' => $account->id,
            'external_category_id' => '6',
            'name' => 'Strollers',
            'provider_path' => '6',
            'breadcrumb' => 'Strollers',
            'level' => 1,
            'position' => 1,
            'is_active' => true,
            'first_seen_at' => $capturedAt,
            'last_seen_at' => $capturedAt,
            'missing_since' => null,
            'created_at' => $capturedAt,
            'updated_at' => $capturedAt,
        ]);

        AdobeProductCategoryCatalogueState::withoutWorkspaceScope()->create([
            'workspace_id' => $account->workspace_id,
            'connector_account_id' => $account->id,
            'category_count' => 1,
            'target_context' => ['store_code' => 'default'],
            'last_successful_synced_at' => $capturedAt,
        ]);

        $scan = RemoteCatalogScan::withoutWorkspaceScope()->create([
            'id' => (string) Str::uuid(),
            'workspace_id' => $account->workspace_id,
            'connector_account_id' => $account->id,
            'data_domain' => SyncDataDomain::Products->value,
            'target_context' => ['store_code' => 'default'],
            'status' => RemoteCatalogScanStatus::Succeeded->value,
            'generation' => 1,
            'execution_token' => (string) Str::uuid(),
            'expected_item_count' => 2,
            'received_item_count' => 2,
            'started_at' => $capturedAt,
            'finished_at' => $capturedAt,
        ]);

        $transport = new RecordingConnectorHttpTransport(function (ConnectorOutboundRequest $request): ConnectorHttpResult {
            $uri = (string) $request->request->getUri();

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

            return new ConnectorHttpResult(500, [], '{}');
        });
        $this->app->instance(ConnectorHttpTransport::class, $transport);

        (new AdobeProductAttributeStructureReconcileJob(
            (string) $account->workspace_id,
            (string) $account->id,
        ))->handle(app(AdobeProductAttributeStructureReconciler::class));

        $this->assertSame(1, DB::table('adobe_product_categories')
            ->where('workspace_id', $account->workspace_id)
            ->where('connector_account_id', $account->id)
            ->count());
        $this->assertDatabaseHas('adobe_product_category_catalogue_states', [
            'connector_account_id' => $account->id,
            'category_count' => 1,
        ]);
        $this->assertDatabaseHas('remote_catalog_scans', [
            'id' => $scan->id,
            'status' => RemoteCatalogScanStatus::Succeeded->value,
        ]);
        $this->assertSame(0, AdobeProductAttributeSet::withoutWorkspaceScope()
            ->where('connector_account_id', $account->id)
            ->count());
    }

    #[Test]
    public function duplicate_dispatches_for_the_same_account_enqueue_only_one_job(): void
    {
        $account = $this->createConnectorAccount();

        AdobeProductAttributeStructureReconcileJob::dispatch(
            (string) $account->workspace_id,
            (string) $account->id,
        );
        AdobeProductAttributeStructureReconcileJob::dispatch(
            (string) $account->workspace_id,
            (string) $account->id,
        );

        $this->assertSame(1, DB::table('jobs')
            ->where('queue', 'connectors')
            ->where('payload', 'like', '%AdobeProductAttributeStructureReconcileJob%')
            ->count());
    }

    #[Test]
    public function attribute_structure_reconcile_does_not_run_while_overlap_lock_is_held(): void
    {
        $account = $this->createConnectorAccount();
        $attributeListCalls = 0;

        $transport = new RecordingConnectorHttpTransport(function (ConnectorOutboundRequest $request) use (&$attributeListCalls): ConnectorHttpResult {
            $uri = (string) $request->request->getUri();

            if (str_contains($uri, '/V1/products/attributes?')) {
                $attributeListCalls++;
            }

            return $this->minimalAttributeStructureResponse($uri);
        });
        $this->app->instance(ConnectorHttpTransport::class, $transport);

        $overlapKey = 'laravel-queue-overlap:'
            .AdobeProductAttributeStructureReconcileJob::class
            .':adobe-product-attribute-structure:'
            .(string) $account->workspace_id
            .':'
            .(string) $account->id;

        $lock = Cache::lock($overlapKey, 1100);
        $this->assertTrue($lock->get());

        AdobeProductAttributeStructureReconcileJob::dispatch(
            (string) $account->workspace_id,
            (string) $account->id,
        );

        $worker = app('queue.worker')->setCache(Cache::store());
        $options = new WorkerOptions(timeout: 900, sleep: 0, maxTries: 1);

        $worker->runNextJob('database_connectors', 'connectors', $options);

        $lock->release();

        $this->assertSame(0, $attributeListCalls);
        $this->assertDatabaseCount('failed_jobs', 0);
        $this->assertSame(0, DB::table('jobs')
            ->where('queue', 'connectors')
            ->where('payload', 'like', '%AdobeProductAttributeStructureReconcileJob%')
            ->count());
    }

    #[Test]
    public function attribute_structure_job_scopes_reconcile_to_the_job_workspace_only(): void
    {
        $workspaceA = Workspace::query()->firstOrFail();
        $workspaceB = Workspace::query()->create([
            'name' => 'Other Workspace',
            'slug' => 'other-workspace-'.Str::random(4),
        ]);
        $accountA = $this->createConnectorAccount($workspaceA);
        $accountB = $this->createConnectorAccount($workspaceB);

        $transport = new RecordingConnectorHttpTransport(function (ConnectorOutboundRequest $request): ConnectorHttpResult {
            return $this->minimalAttributeStructureResponse((string) $request->request->getUri());
        });
        $this->app->instance(ConnectorHttpTransport::class, $transport);

        (new AdobeProductAttributeStructureReconcileJob(
            (string) $accountA->workspace_id,
            (string) $accountA->id,
        ))->handle(app(AdobeProductAttributeStructureReconciler::class));

        $this->assertSame(1, AdobeProductAttributeSet::withoutWorkspaceScope()
            ->where('workspace_id', $workspaceA->id)
            ->where('connector_account_id', $accountA->id)
            ->count());
        $this->assertSame(0, AdobeProductAttributeSet::withoutWorkspaceScope()
            ->where('workspace_id', $workspaceB->id)
            ->where('connector_account_id', $accountB->id)
            ->count());
    }

    private function bindZeroProductRemoteCatalogTransport(): void
    {
        $transport = new RecordingConnectorHttpTransport(function (ConnectorOutboundRequest $request, int $count): ConnectorHttpResult {
            return match ($count) {
                1 => $this->responseJson([
                    'items' => [],
                    'total_count' => 0,
                ]),
                2 => $this->responseJson([
                    'items' => [
                        ['id' => 1, 'parent_id' => 0, 'name' => 'Root', 'is_active' => true, 'position' => 0, 'level' => 0, 'path' => '1'],
                    ],
                    'total_count' => 1,
                ]),
                default => throw new \RuntimeException('Unexpected remote catalogue request.'),
            };
        });
        $this->app->instance(ConnectorHttpTransport::class, $transport);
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
}
