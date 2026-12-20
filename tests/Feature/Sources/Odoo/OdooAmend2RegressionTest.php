<?php

namespace Tests\Feature\Sources\Odoo;

use App\Enums\SourceRecordState;
use App\Enums\SourceSyncCursorState;
use App\Models\SourceRecord;
use App\Models\SourceSyncCursor;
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

final class OdooAmend2RegressionTest extends TestCase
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
    public function unlinked_record_sku_follows_odoo_and_duplicate_conflict_clears(): void
    {
        $source = $this->odooSource(['page_size' => 10]);

        $row = static fn (int $id, string $sku): array => [
            'id' => $id,
            'name' => 'Item '.$id,
            'default_code' => $sku,
            'barcode' => false,
            'active' => true,
            'write_date' => '2026-12-05 10:00:00',
            'create_date' => '2026-12-01 08:00:00',
            'categ_id' => [1, 'C'],
            'weight' => 1,
            'volume' => 1,
            'uom_id' => [1, 'U'],
            'type' => 'product',
            'list_price' => 1,
            'product_variant_count' => 1,
        ];

        $this->odooTransport->pushJson(200, [$row(601, 'DUP-A'), $row(602, 'DUP-A')]);

        app(OdooProductReader::class)->run($source, OdooProductReader::SCOPE_TEMPLATE, false);

        $this->assertSame('sku_duplicate', SourceRecord::withoutWorkspaceScope()->where('external_id', '601')->value('conflict_code'));
        $this->assertSame('sku_duplicate', SourceRecord::withoutWorkspaceScope()->where('external_id', '602')->value('conflict_code'));

        $second602 = $row(602, 'UNIQUE-B');
        $second602['write_date'] = '2026-12-06 10:00:00';

        $this->odooTransport->pushJson(200, [$row(601, 'DUP-A'), $second602]);

        app(OdooProductReader::class)->run($source, OdooProductReader::SCOPE_TEMPLATE, false);

        $second = SourceRecord::withoutWorkspaceScope()->where('external_id', '602')->firstOrFail();
        $this->assertSame('UNIQUE-B', $second->sku);
        $this->assertNull($second->conflict_code);
        $this->assertNull(SourceRecord::withoutWorkspaceScope()->where('external_id', '601')->value('conflict_code'));
    }

    #[Test]
    public function unlinked_record_gets_no_sku_remote_changed_flag(): void
    {
        $source = $this->odooSource();
        $upserter = app(SourceRecordUpserter::class);
        $upserter->upsert($source, SourceRecordInput::make(
            externalModel: 'product.template',
            externalId: '620',
            externalUid: null,
            parentExternalId: null,
            sku: 'OLD-SKU',
            barcode: null,
            active: true,
            updatedAt: CarbonImmutable::parse('2026-12-01 10:00:00'),
            significantFields: ['name' => 'Unlinked', 'odoo_default_code' => 'OLD-SKU', 'variant_count' => 1],
            snapshot: ['name' => 'Unlinked', 'odoo_default_code' => 'OLD-SKU', 'variant_count' => 1, 'create_date' => '2026-12-01 09:00:00'],
        ));

        $this->odooTransport->pushJson(200, [[
            'id' => 620,
            'name' => 'Unlinked',
            'default_code' => 'NEW-SKU',
            'barcode' => false,
            'active' => true,
            'write_date' => '2026-12-08 10:00:00',
            'create_date' => '2026-12-01 09:00:00',
            'categ_id' => [1, 'C'],
            'weight' => 1,
            'volume' => 1,
            'uom_id' => [1, 'U'],
            'type' => 'product',
            'list_price' => 1,
            'product_variant_count' => 1,
        ]]);
        $this->odooTransport->pushJson(200, []);

        app(OdooProductReader::class)->run($source, OdooProductReader::SCOPE_TEMPLATE, false);

        $record = SourceRecord::withoutWorkspaceScope()->where('external_id', '620')->firstOrFail();
        $this->assertSame('NEW-SKU', $record->sku);
        $this->assertArrayNotHasKey('sku_remote_changed', $record->source_snapshot ?? []);
    }

    #[Test]
    public function failed_template_pass_skips_variant_reconcile_and_keeps_missing_streak(): void
    {
        $source = $this->odooSource();
        $upserter = app(SourceRecordUpserter::class);

        $upserter->upsert($source, SourceRecordInput::make(
            externalModel: 'product.template',
            externalId: '920',
            externalUid: null,
            parentExternalId: null,
            sku: null,
            barcode: null,
            active: true,
            updatedAt: CarbonImmutable::parse('2026-12-01 10:00:00'),
            significantFields: ['name' => 'Family', 'variant_count' => 2],
            snapshot: ['name' => 'Family', 'variant_count' => 2, 'create_date' => '2026-12-01 09:00:00'],
        ));

        foreach (['921', '922'] as $externalId) {
            $upserter->upsert($source, SourceRecordInput::make(
                externalModel: 'product.product',
                externalId: $externalId,
                externalUid: null,
                parentExternalId: '920',
                sku: 'V-'.$externalId,
                barcode: null,
                active: true,
                updatedAt: CarbonImmutable::parse('2026-12-01 10:00:00'),
                significantFields: ['name' => 'Variant '.$externalId],
                snapshot: ['name' => 'Variant '.$externalId, 'create_date' => '2026-12-01 09:00:00'],
            ));
        }

        $this->odooTransport->pushJson(503, ['error' => 'down']);
        $this->odooTransport->pushJson(503, ['error' => 'down']);
        $this->odooTransport->pushJson(503, ['error' => 'down']);

        $result = app(OdooReconciler::class)->run($source, false);

        $this->assertFalse($result->success);
        $this->assertSame('transient', $result->errorCode);

        foreach (['921', '922'] as $externalId) {
            $row = SourceRecord::withoutWorkspaceScope()->where('external_id', $externalId)->firstOrFail();
            $this->assertSame(SourceRecordState::Active, $row->source_state);
            $this->assertSame(0, $row->missing_streak);
        }

        foreach ($this->odooTransport->recorded as $call) {
            $this->assertStringNotContainsString('/product.product/', $call['request']->getUri()->getPath());
        }
    }

    #[Test]
    public function variant_with_unknown_template_is_seen_but_not_created(): void
    {
        $source = $this->odooSource();

        $this->odooTransport->pushJson(200, []);
        $this->odooTransport->pushJson(200, [['id' => 888, 'write_date' => '2026-12-08 10:00:00', 'active' => true, 'product_tmpl_id' => [999, 'Unknown']]]);
        $this->odooTransport->pushJson(200, []);

        app(OdooReconciler::class)->run($source, false);

        $this->assertSame(0, SourceRecord::withoutWorkspaceScope()->where('external_id', '888')->count());
    }

    #[Test]
    public function reconcile_hydrate_failure_is_recorded_not_thrown(): void
    {
        $source = $this->odooSource();
        $upserter = app(SourceRecordUpserter::class);
        $upserter->upsert($source, SourceRecordInput::make(
            externalModel: 'product.template',
            externalId: '750',
            externalUid: null,
            parentExternalId: null,
            sku: 'SKU-750',
            barcode: null,
            active: true,
            updatedAt: CarbonImmutable::parse('2026-12-01 10:00:00'),
            significantFields: ['name' => 'Hydrate me', 'variant_count' => 1],
            snapshot: ['name' => 'Hydrate me', 'variant_count' => 1, 'create_date' => '2026-12-01 09:00:00'],
        ));

        $this->odooTransport->pushJson(200, [['id' => 750, 'write_date' => '2026-12-09 10:00:00', 'active' => true, 'product_variant_count' => 1]]);
        $this->odooTransport->pushJson(503, ['error' => 'down']);
        $this->odooTransport->pushJson(503, ['error' => 'down']);
        $this->odooTransport->pushJson(503, ['error' => 'down']);

        $result = app(OdooReconciler::class)->run($source, false);

        $this->assertFalse($result->success);
        $this->assertSame('transient', $result->errorCode);

        $cursor = SourceSyncCursor::withoutWorkspaceScope()
            ->where('data_source_id', $source->id)
            ->where('scope', 'product.template:reconcile')
            ->firstOrFail();

        $this->assertSame(SourceSyncCursorState::Error, $cursor->state);
        $this->assertNull($cursor->lock_token);
        $this->assertSame(0, SourceRecord::withoutWorkspaceScope()->where('external_id', '750')->value('missing_streak'));
    }

    #[Test]
    public function reconcile_hydrate_protocol_error_is_recorded(): void
    {
        $source = $this->odooSource();
        $upserter = app(SourceRecordUpserter::class);
        $upserter->upsert($source, SourceRecordInput::make(
            externalModel: 'product.template',
            externalId: '760',
            externalUid: null,
            parentExternalId: null,
            sku: 'SKU-760',
            barcode: null,
            active: true,
            updatedAt: CarbonImmutable::parse('2026-12-01 10:00:00'),
            significantFields: ['name' => 'Broken', 'variant_count' => 1],
            snapshot: ['name' => 'Broken', 'variant_count' => 1, 'create_date' => '2026-12-01 09:00:00'],
        ));

        $this->odooTransport->pushJson(200, [['id' => 760, 'write_date' => '2026-12-09 10:00:00', 'active' => true, 'product_variant_count' => 1]]);
        $this->odooTransport->pushJson(200, [[
            'id' => 760,
            'name' => 'Broken',
            'default_code' => 'SKU-760',
            'barcode' => false,
            'active' => true,
            'write_date' => 'not-a-date',
            'create_date' => '2026-12-01 09:00:00',
            'categ_id' => [1, 'C'],
            'weight' => 1,
            'volume' => 1,
            'uom_id' => [1, 'U'],
            'type' => 'product',
            'list_price' => 1,
            'product_variant_count' => 1,
        ]]);
        $this->odooTransport->pushJson(200, []);

        $result = app(OdooReconciler::class)->run($source, false);

        $this->assertFalse($result->success);
        $this->assertSame('protocol', $result->errorCode);
    }
}
