<?php

namespace Tests\Feature\Sources\Odoo;

use App\Enums\SourceSyncCursorState;
use App\Models\SourceRecord;
use App\Models\SourceSyncCursor;
use App\Services\Sources\Odoo\OdooFieldAllowlist;
use App\Services\Sources\Odoo\OdooJson2Client;
use App\Services\Sources\Odoo\OdooProductReader;
use App\Services\Sources\Odoo\OdooReconciler;
use App\Services\Sources\Odoo\OdooSourceHealth;
use App\Services\Sources\Odoo\OdooTemplateAttributeValueResolver;
use App\Services\Sources\Records\SourceRecordInput;
use App\Services\Sources\Records\SourceRecordUpserter;
use Carbon\CarbonImmutable;
use Database\Seeders\WorkspaceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\InteractsWithOdooTestFixtures;
use Tests\TestCase;

final class OdooAmend1RegressionTest extends TestCase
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
    public function variant_page_with_only_single_variant_templates_advances_cursor(): void
    {
        $source = $this->odooSource(['page_size' => 2, 'max_pages_per_run' => 5]);

        $page = [
            [
                'id' => 1,
                'product_tmpl_id' => [10, 'T10'],
                'write_date' => '2026-12-10 10:00:00',
                'create_date' => '2026-12-09 10:00:00',
                'active' => true,
                'name' => 'V1',
                'default_code' => 'SKU-1',
                'barcode' => false,
                'list_price' => 1,
                'type' => 'product',
                'categ_id' => [1, 'Cat'],
                'weight' => 1,
                'volume' => 1,
                'uom_id' => [1, 'U'],
                'display_name' => 'V1',
                'product_template_attribute_value_ids' => [],
            ],
            [
                'id' => 2,
                'product_tmpl_id' => [11, 'T11'],
                'write_date' => '2026-12-10 11:00:00',
                'create_date' => '2026-12-09 11:00:00',
                'active' => true,
                'name' => 'V2',
                'default_code' => 'SKU-2',
                'barcode' => false,
                'list_price' => 1,
                'type' => 'product',
                'categ_id' => [1, 'Cat'],
                'weight' => 1,
                'volume' => 1,
                'uom_id' => [1, 'U'],
                'display_name' => 'V2',
                'product_template_attribute_value_ids' => [],
            ],
        ];

        $this->odooTransport->pushJson(200, $page);
        $this->odooTransport->pushJson(200, [
            ['id' => 10, 'product_variant_count' => 1],
            ['id' => 11, 'product_variant_count' => 1],
        ]);

        app(OdooProductReader::class)->run($source, OdooProductReader::SCOPE_VARIANT, false);

        $cursor = SourceSyncCursor::withoutWorkspaceScope()
            ->where('data_source_id', $source->id)
            ->where('scope', OdooProductReader::SCOPE_VARIANT)
            ->firstOrFail();

        $this->assertSame('2026-12-10 11:00:00', $cursor->cursor['write_date'] ?? null);
        $this->assertSame(2, $cursor->cursor['id'] ?? null);
        $this->assertSame(0, SourceRecord::withoutWorkspaceScope()->where('data_source_id', $source->id)->where('external_model', 'product.product')->count());

        $this->odooTransport->recorded = [];
        $this->odooTransport->pushJson(200, []);

        app(OdooProductReader::class)->run($source, OdooProductReader::SCOPE_VARIANT, false);

        $this->assertCount(1, $this->odooTransport->recorded);
        $body = json_decode($this->odooTransport->recorded[0]['body'], true, 512, JSON_THROW_ON_ERROR);
        $domain = $body['domain'] ?? [];
        $this->assertNotSame([], $domain);
    }

    #[Test]
    public function template_count_read_failure_fails_page_and_creates_no_records(): void
    {
        $source = $this->odooSource(['page_size' => 10]);

        $this->odooTransport->pushJson(200, [[
            'id' => 99,
            'product_tmpl_id' => [10, 'T'],
            'write_date' => '2026-12-10 10:00:00',
            'create_date' => '2026-12-09 10:00:00',
            'active' => true,
            'name' => 'V',
            'default_code' => 'SKU',
            'barcode' => false,
            'list_price' => 1,
            'type' => 'product',
            'categ_id' => [1, 'C'],
            'weight' => 1,
            'volume' => 1,
            'uom_id' => [1, 'U'],
            'display_name' => 'V',
            'product_template_attribute_value_ids' => [],
        ]]);
        $this->odooTransport->pushJson(503, ['error' => 'down']);
        $this->odooTransport->pushJson(503, ['error' => 'down']);
        $this->odooTransport->pushJson(503, ['error' => 'down']);

        app(OdooProductReader::class)->run($source, OdooProductReader::SCOPE_VARIANT, false);

        $this->assertSame(0, SourceRecord::withoutWorkspaceScope()->where('data_source_id', $source->id)->count());
        $cursor = SourceSyncCursor::withoutWorkspaceScope()
            ->where('data_source_id', $source->id)
            ->where('scope', OdooProductReader::SCOPE_VARIANT)
            ->first();
        $this->assertNull($cursor?->cursor);
        $this->assertSame(SourceSyncCursorState::Error, $cursor?->state);
    }

    #[Test]
    public function client_rejects_search_read_and_read_without_fields(): void
    {
        $source = $this->odooSource();
        $account = $this->connectorAccountFor($source);

        $this->expectException(\InvalidArgumentException::class);
        app(OdooJson2Client::class)->call($account, 'product.template', 'search_read', ['domain' => []]);
    }

    #[Test]
    public function client_rejects_fields_on_search_and_search_count(): void
    {
        $source = $this->odooSource();
        $account = $this->connectorAccountFor($source);

        $this->expectException(\InvalidArgumentException::class);
        app(OdooJson2Client::class)->call($account, 'product.template', 'search_count', ['domain' => [], 'fields' => ['id']]);
    }

    #[Test]
    public function client_rejects_read_without_ids(): void
    {
        $source = $this->odooSource();
        $account = $this->connectorAccountFor($source);

        $this->expectException(\InvalidArgumentException::class);
        app(OdooJson2Client::class)->call($account, 'product.template', 'read', ['fields' => ['id']]);
    }

    #[Test]
    public function health_reports_key_expiry_warnings(): void
    {
        $source = $this->odooSource([
            'account_settings' => ['key_expires_at' => CarbonImmutable::now()->addDays(5)->toIso8601String()],
        ]);

        $report = app(OdooSourceHealth::class)->for($source->fresh());
        $this->assertContains('14', $report->keyWarnings);
        $this->assertContains('7', $report->keyWarnings);

        $source2 = $this->odooSource([
            'account_settings' => ['key_expires_at' => CarbonImmutable::now()->addDays(20)->toIso8601String()],
        ]);
        $this->assertSame([], app(OdooSourceHealth::class)->for($source2)->keyWarnings);

        $source3 = $this->odooSource([
            'account_settings' => ['key_expires_at' => CarbonImmutable::now()->subDay()->toIso8601String()],
        ]);
        $this->assertContains('expired', app(OdooSourceHealth::class)->for($source3)->keyWarnings);

        $source4 = $this->odooSource(['account_settings' => []]);
        $this->assertSame([], app(OdooSourceHealth::class)->for($source4)->keyWarnings);
    }

    #[Test]
    public function health_reports_account_missing(): void
    {
        $source = $this->odooSource();
        $settings = $source->settings;
        $settings['connector_account_id'] = '00000000-0000-0000-0000-000000000099';
        $source->settings = $settings;
        $source->save();

        $report = app(OdooSourceHealth::class)->for($source);
        $this->assertSame('account_missing', $report->accountStatus);
    }

    #[Test]
    public function variant_attributes_are_resolved_from_template_attribute_values(): void
    {
        $fixture = json_decode(file_get_contents(base_path('tests/Fixtures/Odoo/contract_v1/03_variant_rows.json')), true, 512, JSON_THROW_ON_ERROR);
        $source = $this->odooSource(['page_size' => 10]);

        $this->odooTransport->pushJson(200, $fixture['variant_search_read']);
        $this->odooTransport->pushJson(200, [['id' => 201, 'product_variant_count' => 2]]);
        $this->odooTransport->pushJson(200, $fixture['attribute_values_read']);

        app(OdooProductReader::class)->run($source, OdooProductReader::SCOPE_VARIANT, false);

        $record = SourceRecord::withoutWorkspaceScope()
            ->where('data_source_id', $source->id)
            ->where('external_id', '301')
            ->firstOrFail();

        $this->assertSame([['Colour', 'Red']], $record->source_snapshot['variant_attributes'] ?? null);
    }

    #[Test]
    public function allowlist_rejects_price_extra(): void
    {
        $allowlist = new OdooFieldAllowlist;
        $this->expectException(\InvalidArgumentException::class);
        $allowlist->assertFieldsAllowed(
            OdooTemplateAttributeValueResolver::MODEL,
            ['id', 'name', 'price_extra'],
            [],
        );
    }

    #[Test]
    public function read_run_reapplies_conflicts_once_per_run(): void
    {
        $source = $this->odooSource(['page_size' => 1, 'max_pages_per_run' => 3]);

        $template = static fn (int $id, string $write): array => [
            'id' => $id,
            'name' => 'T'.$id,
            'default_code' => 'SKU-'.$id,
            'barcode' => false,
            'active' => true,
            'write_date' => $write,
            'create_date' => $write,
            'categ_id' => [1, 'C'],
            'weight' => 1,
            'volume' => 1,
            'uom_id' => [1, 'U'],
            'type' => 'product',
            'list_price' => 10,
            'product_variant_count' => 1,
        ];

        $this->odooTransport->pushJson(200, [$template(1, '2026-12-01 10:00:00')]);
        $this->odooTransport->pushJson(200, [$template(2, '2026-12-01 11:00:00')]);
        $this->odooTransport->pushJson(200, [$template(3, '2026-12-01 12:00:00')]);
        $this->odooTransport->pushJson(200, []);

        DB::enableQueryLog();

        app(OdooProductReader::class)->run($source, OdooProductReader::SCOPE_TEMPLATE, false);

        $fullScans = 0;
        foreach (DB::getQueryLog() as $query) {
            $sql = strtolower($query['query']);
            if (
                str_contains($sql, 'source_records')
                && str_contains($sql, 'order by')
                && str_contains($sql, 'data_source_id')
                && ! str_contains($sql, 'external_id')
            ) {
                $fullScans++;
            }
        }

        $this->assertSame(1, $fullScans);
    }

    #[Test]
    public function reconcile_updates_changed_template_without_type_error(): void
    {
        $source = $this->odooSource();
        $upserter = app(SourceRecordUpserter::class);
        $upserter->upsert($source, SourceRecordInput::make(
            externalModel: 'product.template',
            externalId: '700',
            externalUid: null,
            parentExternalId: null,
            sku: 'SKU-700',
            barcode: null,
            active: true,
            updatedAt: CarbonImmutable::parse('2026-12-01 10:00:00'),
            significantFields: ['name' => 'Old', 'variant_count' => 1],
            snapshot: ['name' => 'Old', 'variant_count' => 1, 'create_date' => '2026-12-01 09:00:00'],
        ));

        $this->odooTransport->pushJson(200, [[
            'id' => 700,
            'write_date' => '2026-12-05 10:00:00',
            'active' => true,
            'product_variant_count' => 1,
        ]]);
        $this->odooTransport->pushJson(200, [[
            'id' => 700,
            'name' => 'New',
            'default_code' => 'SKU-700',
            'barcode' => false,
            'active' => true,
            'write_date' => '2026-12-05 10:00:00',
            'create_date' => '2026-12-01 09:00:00',
            'categ_id' => [1, 'C'],
            'weight' => 1,
            'volume' => 1,
            'uom_id' => [1, 'U'],
            'type' => 'product',
            'list_price' => 10,
            'product_variant_count' => 1,
        ]]);
        $this->odooTransport->pushJson(200, []);
        $this->odooTransport->pushJson(200, []);

        app(OdooReconciler::class)->run($source, false);

        $fresh = SourceRecord::withoutWorkspaceScope()->where('external_id', '700')->firstOrFail();
        $this->assertSame('New', $fresh->source_snapshot['name']);
    }

    #[Test]
    public function reconcile_does_not_create_variant_records_for_single_variant_templates(): void
    {
        $source = $this->odooSource(['page_size' => 50]);
        $upserter = app(SourceRecordUpserter::class);
        $upserter->upsert($source, SourceRecordInput::make(
            externalModel: 'product.template',
            externalId: '800',
            externalUid: null,
            parentExternalId: null,
            sku: 'ONLY-SKU',
            barcode: null,
            active: true,
            updatedAt: CarbonImmutable::parse('2026-12-01 10:00:00'),
            significantFields: ['name' => 'Simple', 'variant_count' => 1],
            snapshot: ['name' => 'Simple', 'variant_count' => 1, 'create_date' => '2026-12-01 09:00:00'],
        ));

        $this->odooTransport->pushJson(200, [['id' => 800, 'write_date' => '2026-12-01 10:00:00', 'active' => true, 'product_variant_count' => 1]]);
        $this->odooTransport->pushJson(200, []);
        $this->odooTransport->pushJson(200, [['id' => 801, 'write_date' => '2026-12-01 10:00:00', 'active' => true, 'product_tmpl_id' => [800, 'Simple']]]);
        $this->odooTransport->pushJson(200, []);

        app(OdooReconciler::class)->run($source, false);

        $this->assertSame(0, SourceRecord::withoutWorkspaceScope()
            ->where('data_source_id', $source->id)
            ->where('external_model', 'product.product')
            ->count());
        $this->assertNull(SourceRecord::withoutWorkspaceScope()->where('external_id', '800')->value('conflict_code'));
    }
}
