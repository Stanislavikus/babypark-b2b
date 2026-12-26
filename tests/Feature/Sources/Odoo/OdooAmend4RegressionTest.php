<?php

namespace Tests\Feature\Sources\Odoo;

use App\Models\DataSource;
use App\Models\SourceRecord;
use App\Services\Sources\Odoo\OdooProductReader;
use App\Services\Sources\Odoo\OdooReconciler;
use App\Services\Sources\Records\SourceRecordInput;
use App\Services\Sources\Records\SourceRecordUpserter;
use Carbon\CarbonImmutable;
use Database\Seeders\WorkspaceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\InteractsWithOdooTestFixtures;
use Tests\TestCase;

final class OdooAmend4RegressionTest extends TestCase
{
    use InteractsWithOdooTestFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(WorkspaceSeeder::class);
        $this->bindFakeOdooTransport();
    }

    /**
     * @return array<string, mixed>
     */
    private function templateListingRow(int $id, string $writeDate): array
    {
        return [
            'id' => $id,
            'write_date' => $writeDate,
            'active' => true,
            'product_variant_count' => 1,
        ];
    }

    private function seedTemplateRecord(
        SourceRecordUpserter $upserter,
        DataSource $source,
        string $externalId,
        string $sku,
        string $writeDate,
    ): void {
        $upserter->upsert($source, SourceRecordInput::make(
            externalModel: OdooProductReader::SCOPE_TEMPLATE,
            externalId: $externalId,
            externalUid: null,
            parentExternalId: null,
            sku: $sku,
            barcode: null,
            active: true,
            updatedAt: CarbonImmutable::parse($writeDate),
            significantFields: ['name' => 'T'.$externalId, 'variant_count' => 1],
            snapshot: ['name' => 'T'.$externalId, 'variant_count' => 1, 'create_date' => '2026-12-01 09:00:00'],
        ));
    }

    private function pushSuccessfulReconcileListing(int ...$templateIds): void
    {
        $rows = [];
        foreach ($templateIds as $id) {
            $rows[] = $this->templateListingRow($id, '2026-12-05 10:00:00');
        }

        $this->odooTransport->pushJson(200, $rows);
        $this->odooTransport->pushJson(200, []);
        $this->odooTransport->pushJson(200, []);
    }

    #[Test]
    public function successful_reconcile_restores_cleared_sku_duplicate_conflict_code(): void
    {
        $source = $this->odooSource(['page_size' => 10]);
        $upserter = app(SourceRecordUpserter::class);

        $this->seedTemplateRecord($upserter, $source, '701', 'DUP-SKU', '2026-12-05 10:00:00');
        $this->seedTemplateRecord($upserter, $source, '702', 'DUP-SKU', '2026-12-05 10:00:00');

        SourceRecord::withoutWorkspaceScope()
            ->where('external_id', '701')
            ->update(['conflict_code' => null]);

        $this->assertNull(
            SourceRecord::withoutWorkspaceScope()->where('external_id', '701')->value('conflict_code'),
        );
        $this->assertSame(
            'sku_duplicate',
            SourceRecord::withoutWorkspaceScope()->where('external_id', '702')->value('conflict_code'),
        );

        $this->pushSuccessfulReconcileListing(701, 702);

        $result = app(OdooReconciler::class)->run($source, false);

        $this->assertTrue($result->success);
        $this->assertSame(
            'sku_duplicate',
            SourceRecord::withoutWorkspaceScope()->where('external_id', '701')->value('conflict_code'),
        );
        $this->assertSame(
            'sku_duplicate',
            SourceRecord::withoutWorkspaceScope()->where('external_id', '702')->value('conflict_code'),
        );
    }

    #[Test]
    public function successful_reconcile_without_catalog_changes_preserves_record_updated_at(): void
    {
        $source = $this->odooSource(['page_size' => 10]);
        $upserter = app(SourceRecordUpserter::class);

        $this->seedTemplateRecord($upserter, $source, '801', 'SKU-801', '2026-12-05 10:00:00');
        $this->seedTemplateRecord($upserter, $source, '802', 'SKU-802', '2026-12-05 10:00:00');

        $before = SourceRecord::withoutWorkspaceScope()
            ->where('data_source_id', $source->id)
            ->orderBy('external_id')
            ->get(['external_id', 'updated_at'])
            ->keyBy('external_id');

        $this->pushSuccessfulReconcileListing(801, 802);

        $result = app(OdooReconciler::class)->run($source, false);
        $this->assertTrue($result->success);

        $after = SourceRecord::withoutWorkspaceScope()
            ->where('data_source_id', $source->id)
            ->orderBy('external_id')
            ->get(['external_id', 'updated_at'])
            ->keyBy('external_id');

        foreach (['801', '802'] as $externalId) {
            $this->assertTrue($before[$externalId]->updated_at->equalTo($after[$externalId]->updated_at));
        }
    }

    #[Test]
    public function failed_shrink_reconcile_does_not_reapply_conflict_codes(): void
    {
        $source = $this->odooSource(['page_size' => 10, 'reconcile_shrink_guard' => 30]);
        $upserter = app(SourceRecordUpserter::class);

        for ($id = 1; $id <= 25; $id++) {
            $this->seedTemplateRecord($upserter, $source, (string) $id, 'SK-'.$id, '2026-12-05 10:00:00');
        }

        SourceRecord::withoutWorkspaceScope()
            ->where('external_id', '1')
            ->update(['conflict_code' => null]);

        $this->odooTransport->pushJson(200, [
            $this->templateListingRow(1, '2026-12-05 10:00:00'),
            $this->templateListingRow(2, '2026-12-05 10:00:00'),
        ]);
        $this->odooTransport->pushJson(200, []);
        $this->odooTransport->pushJson(200, []);

        $result = app(OdooReconciler::class)->run($source, false);

        $this->assertSame('reconcile_shrink_suspected', $result->errorCode);
        $this->assertNull(
            SourceRecord::withoutWorkspaceScope()->where('external_id', '1')->value('conflict_code'),
        );
    }
}
