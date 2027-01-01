<?php

namespace Tests\Feature\Sources\Odoo;

use App\Enums\SourceRecordState;
use App\Jobs\Sources\OdooReadJob;
use App\Models\SourceRecord;
use App\Models\SourceSyncCursor;
use App\Services\Sources\Odoo\OdooFieldAllowlist;
use App\Services\Sources\Odoo\OdooJson2Client;
use App\Services\Sources\Odoo\OdooProductReader;
use App\Services\Sources\Odoo\OdooReadScope;
use App\Services\Sources\Records\SourceRecordInput;
use App\Services\Sources\Records\SourceRecordReconciler;
use App\Services\Sources\Records\SourceRecordUpserter;
use Carbon\CarbonImmutable;
use Database\Seeders\WorkspaceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\InteractsWithOdooTestFixtures;
use Tests\TestCase;

final class OdooE1cReadScopeTest extends TestCase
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
    public function max_templates_stops_reads_without_continuation_and_marks_cursor(): void
    {
        Queue::fake();

        $source = $this->odooSource([
            'read_scope' => ['max_templates' => 2],
            'page_size' => 5,
            'max_pages_per_run' => 5,
        ]);

        $rows = [$this->templateRow(101), $this->templateRow(102), $this->templateRow(103)];
        $this->odooTransport->pushJson(200, $rows);

        app(OdooProductReader::class)->run($source, OdooProductReader::SCOPE_TEMPLATE, false);

        Queue::assertNotPushed(OdooReadJob::class);

        $cursor = SourceSyncCursor::withoutWorkspaceScope()
            ->where('data_source_id', $source->id)
            ->where('scope', OdooProductReader::SCOPE_TEMPLATE)
            ->first();

        $stored = SourceRecord::withoutWorkspaceScope()
            ->where('data_source_id', $source->id)
            ->where('external_model', OdooProductReader::SCOPE_TEMPLATE)
            ->count();

        $this->assertTrue(($cursor->cursor['read_scope_limit_reached'] ?? false) === true);
        $this->assertGreaterThanOrEqual(2, $stored);
        $this->assertLessThanOrEqual(7, $stored);
    }

    #[Test]
    public function records_outside_read_scope_odoo_ids_are_not_marked_missing(): void
    {
        $source = $this->odooSource([
            'read_scope' => ['odoo_ids' => [5]],
        ]);

        $upserter = app(SourceRecordUpserter::class);
        $upserter->upsert($source, SourceRecordInput::make(
            externalModel: OdooProductReader::SCOPE_TEMPLATE,
            externalId: '99',
            externalUid: null,
            parentExternalId: null,
            sku: 'OUT',
            barcode: null,
            active: true,
            updatedAt: CarbonImmutable::parse('2026-12-01 10:00:00'),
            significantFields: ['name' => 'Outside'],
            snapshot: ['name' => 'Outside', 'create_date' => '2026-12-01 09:00:00'],
        ));

        $readScope = OdooReadScope::fromDataSourceSettings(['read_scope' => ['odoo_ids' => [5]]], []);

        app(SourceRecordReconciler::class)->applyFullListing(
            $source,
            OdooProductReader::SCOPE_TEMPLATE,
            ['5'],
            true,
            1,
            fn (SourceRecord $record): bool => $readScope->isEligibleForMissingDetection($record),
        );

        $outside = SourceRecord::withoutWorkspaceScope()->where('external_id', '99')->firstOrFail();
        $this->assertSame(0, (int) $outside->missing_streak);
        $this->assertSame(SourceRecordState::Active, $outside->source_state);
    }

    #[Test]
    public function allowlist_permits_only_exact_origin_supplier_fields(): void
    {
        $allowlist = new OdooFieldAllowlist;

        $this->assertFalse($allowlist->isForbiddenFieldName('bp_origin_supplier_name'));
        $this->assertFalse($allowlist->isForbiddenFieldName('bp_origin_supplier_code'));
        $this->assertTrue($allowlist->isForbiddenFieldName('bp_origin_supplier_price'));
        $this->assertTrue($allowlist->isForbiddenFieldName('seller_ids'));

        $map = [
            'prep_state' => 'bp_prep_state',
            'origin_supplier_name' => 'bp_origin_supplier_name',
            'origin_supplier_code' => 'bp_origin_supplier_code',
            'origin_barcode' => 'bp_origin_barcode',
        ];

        $fields = $allowlist->allowedFieldsFor('product.template', $map);
        $this->assertContains('bp_origin_supplier_name', $fields);
        $this->assertContains('bp_origin_supplier_code', $fields);

        $account = $this->connectorAccountFor($this->odooSource([
            'field_map' => $map,
        ]));

        $this->expectException(\InvalidArgumentException::class);
        app(OdooJson2Client::class)->call(
            $account,
            'product.template',
            'search_read',
            ['domain' => [], 'fields' => ['bp_origin_supplier_price']],
            null,
            $map,
        );
    }

    #[Test]
    public function recorded_request_bodies_exclude_forbidden_except_two_supplier_origin_fields(): void
    {
        $map = [
            'origin_supplier_name' => 'bp_origin_supplier_name',
            'origin_supplier_code' => 'bp_origin_supplier_code',
        ];

        $source = $this->odooSource(['field_map' => $map]);
        $account = $this->connectorAccountFor($source);

        $this->odooTransport->pushJson(200, []);

        $fields = app(OdooFieldAllowlist::class)->allowedFieldsFor('product.template', $map);
        app(OdooJson2Client::class)->call($account, 'product.template', 'search_read', [
            'domain' => [],
            'fields' => $fields,
        ], null, $map);

        $joined = implode("\n", $this->odooTransport->allRequestBodies());
        $this->assertStringContainsString('bp_origin_supplier_name', $joined);
        $this->assertStringContainsString('bp_origin_supplier_code', $joined);
        $this->assertStringNotContainsString('seller', $joined);
        $this->assertStringNotContainsString('standard_price', $joined);
    }

    #[Test]
    public function sources_odoo_configure_merges_validates_and_show_hides_secrets(): void
    {
        $source = $this->odooSource([
            'field_map' => ['prep_state' => 'bp_prep_state'],
            'custom_key' => 'keep-me',
            'api_key' => 'secret-should-hide',
        ]);

        $this->artisan('sources:odoo-configure', [
            'data_source' => $source->id,
            '--read-scope' => json_encode(['only_with_prep_state' => true], JSON_THROW_ON_ERROR),
        ])->assertSuccessful();

        $source->refresh();
        $this->assertTrue(($source->settings['read_scope']['only_with_prep_state'] ?? false) === true);
        $this->assertSame('keep-me', $source->settings['custom_key']);

        $this->artisan('sources:odoo-configure', [
            'data_source' => $source->id,
            '--show' => true,
        ])
            ->expectsOutputToContain('keep-me')
            ->doesntExpectOutputToContain('secret-should-hide')
            ->assertSuccessful();
    }

    #[Test]
    public function new_queue_ukrainian_prep_and_supplier_column_labels(): void
    {
        $this->assertSame('Статус підготовки', __('odoo.queue.columns.prep_state'));
        $this->assertSame('Назва постачальника з прайсу', __('odoo.queue.columns.origin_supplier_name'));
        $this->assertSame('На підготовці', __('odoo.queue.prep_state.prep'));
        $this->assertSame('Готово', __('odoo.queue.prep_state.ready'));
    }

    /**
     * @return array<string, mixed>
     */
    private function templateRow(int $id): array
    {
        return [
            'id' => $id,
            'name' => 'T'.$id,
            'default_code' => 'SKU-'.$id,
            'barcode' => false,
            'active' => true,
            'write_date' => '2026-12-10 10:00:00',
            'create_date' => '2026-12-01 08:00:00',
            'categ_id' => [1, 'C'],
            'weight' => 1,
            'volume' => 1,
            'uom_id' => [1, 'U'],
            'type' => 'product',
            'list_price' => 1,
            'product_variant_count' => 1,
        ];
    }
}
