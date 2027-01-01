<?php

namespace Tests\Feature\Sources\Odoo;

use App\Jobs\Sources\OdooReconcileJob;
use App\Models\SourceRecord;
use App\Services\Sources\Odoo\OdooReconciler;
use App\Services\Sources\Records\SourceRecordInput;
use App\Services\Sources\Records\SourceRecordUpserter;
use Carbon\CarbonImmutable;
use Database\Seeders\WorkspaceSeeder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\InteractsWithOdooTestFixtures;
use Tests\TestCase;

final class OdooReconcileBatchTest extends TestCase
{
    use InteractsWithOdooTestFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(WorkspaceSeeder::class);
        $this->bindFakeOdooTransport();
    }

    #[Test]
    public function reconcile_hydrates_changed_records_in_batches(): void
    {
        $source = $this->odooSource();
        $upserter = app(SourceRecordUpserter::class);

        for ($id = 1; $id <= 250; $id++) {
            $upserter->upsert($source, SourceRecordInput::make(
                externalModel: 'product.template',
                externalId: (string) $id,
                externalUid: null,
                parentExternalId: null,
                sku: 'SKU-'.$id,
                barcode: null,
                active: true,
                updatedAt: CarbonImmutable::parse('2026-12-01 10:00:00'),
                significantFields: ['name' => 'T'.$id, 'variant_count' => 1],
                snapshot: ['name' => 'T'.$id, 'variant_count' => 1, 'create_date' => '2026-12-01 09:00:00'],
            ));
        }

        $listingRow = static fn (int $id): array => [
            'id' => $id,
            'write_date' => '2026-12-09 10:00:00',
            'active' => true,
            'product_variant_count' => 1,
        ];

        $rows = [];
        for ($id = 1; $id <= 250; $id++) {
            $rows[] = $listingRow($id);
        }

        $this->odooTransport->pushJson(200, $rows);
        $this->odooTransport->pushJson(200, []);

        for ($batch = 0; $batch < 3; $batch++) {
            $chunk = [];
            for ($id = 1 + ($batch * 100); $id <= min(250, 100 + ($batch * 100)); $id++) {
                $chunk[] = [
                    'id' => $id,
                    'name' => 'T'.$id.'-new',
                    'default_code' => 'SKU-'.$id,
                    'barcode' => false,
                    'active' => true,
                    'write_date' => '2026-12-09 10:00:00',
                    'create_date' => '2026-12-01 09:00:00',
                    'categ_id' => [1, 'C'],
                    'weight' => 1,
                    'volume' => 1,
                    'uom_id' => [1, 'U'],
                    'type' => 'product',
                    'list_price' => 1,
                    'product_variant_count' => 1,
                ];
            }
            $this->odooTransport->pushJson(200, $chunk);
        }

        $this->odooTransport->pushJson(200, []);
        $this->odooTransport->pushJson(200, []);

        app(OdooReconciler::class)->run($source, false);

        $readCalls = 0;
        foreach ($this->odooTransport->recorded as $row) {
            $body = json_decode($row['body'], true, 512, JSON_THROW_ON_ERROR);
            $path = $row['request']->getUri()->getPath();
            if (str_ends_with($path, '/product.template/read') && isset($body['ids']) && count($body['ids']) > 1) {
                $readCalls++;
            }
        }

        $this->assertSame(3, $readCalls);
        $this->assertSame('T1-new', SourceRecord::withoutWorkspaceScope()->where('external_id', '1')->value('source_snapshot')['name'] ?? null);
    }

    #[Test]
    public function listing_a_page_does_not_query_the_database_per_product(): void
    {
        $source = $this->odooSource();
        $upserter = app(SourceRecordUpserter::class);
        $rows = [];

        for ($id = 1; $id <= 300; $id++) {
            $upserter->upsert($source, SourceRecordInput::make(
                externalModel: 'product.template',
                externalId: (string) $id,
                externalUid: null,
                parentExternalId: null,
                sku: 'SKU-'.$id,
                barcode: null,
                active: true,
                updatedAt: CarbonImmutable::parse('2026-12-09 10:00:00'),
                significantFields: ['name' => 'T'.$id, 'variant_count' => 1],
                snapshot: ['name' => 'T'.$id, 'variant_count' => 1, 'create_date' => '2026-12-01 09:00:00'],
            ));
            $rows[] = ['id' => $id, 'write_date' => '2026-12-09 10:00:00', 'active' => true, 'product_variant_count' => 1];
        }

        $this->odooTransport->pushJson(200, $rows);
        $this->odooTransport->pushJson(200, []);

        $lookups = 0;
        DB::listen(function (QueryExecuted $query) use (&$lookups): void {
            if (str_starts_with($query->sql, 'select') && str_contains($query->sql, 'source_records') && str_contains($query->sql, 'external_id')) {
                $lookups++;
            }
        });

        $counters = app(OdooReconciler::class)->run($source, true);

        $this->assertTrue($counters->success);
        $this->assertSame(0, $counters->changed);
        $this->assertLessThanOrEqual(5, $lookups);
    }

    #[Test]
    public function the_nightly_job_has_time_for_a_large_catalogue(): void
    {
        $job = new OdooReconcileJob('source');

        $this->assertSame('database_connectors', $job->connection);
        $this->assertSame('connectors', $job->queue);
        $this->assertLessThan(config('queue.connections.database_connectors.retry_after'), $job->timeout);
    }
}
