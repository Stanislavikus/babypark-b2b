<?php

namespace Tests\Feature\Sources\Odoo;

use App\Enums\SourceRecordIntakeState;
use App\Enums\SourceSyncCursorState;
use App\Jobs\Sources\OdooReadJob;
use App\Models\SourceRecord;
use App\Models\SourceSyncCursor;
use App\Services\Catalog\Preparation\ProductPreparationService;
use App\Services\Sources\Odoo\OdooAutoIntakeService;
use App\Services\Sources\Odoo\OdooBrandMappingService;
use App\Services\Sources\Odoo\OdooCategoryReader;
use App\Services\Sources\Odoo\OdooImportLagCheck;
use App\Services\Sources\Odoo\OdooProductReader;
use App\Services\Sources\Odoo\OdooReconciler;
use App\Services\Sources\Odoo\Write\OdooNameAutoReturn;
use App\Services\Sources\Records\SourceRecordInput;
use App\Services\Sources\Records\SourceRecordUpserter;
use Carbon\CarbonImmutable;
use Database\Seeders\WorkspaceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\InteractsWithOdooTestFixtures;
use Tests\TestCase;

final class OdooAmend1SupplementTest extends TestCase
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
    public function attribute_value_read_failure_fails_page(): void
    {
        $source = $this->odooSource(['page_size' => 10]);

        $this->odooTransport->pushJson(200, [[
            'id' => 301,
            'product_tmpl_id' => [201, 'F'],
            'write_date' => '2026-12-10 10:00:00',
            'create_date' => '2026-12-09 10:00:00',
            'active' => true,
            'name' => 'V',
            'default_code' => 'V-SKU',
            'barcode' => false,
            'list_price' => 1,
            'type' => 'product',
            'categ_id' => [1, 'C'],
            'weight' => 1,
            'volume' => 1,
            'uom_id' => [1, 'U'],
            'display_name' => 'V',
            'product_template_attribute_value_ids' => [9],
        ]]);
        $this->odooTransport->pushJson(200, [['id' => 201, 'product_variant_count' => 2]]);
        $this->odooTransport->pushJson(503, ['error' => 'down']);
        $this->odooTransport->pushJson(503, ['error' => 'down']);
        $this->odooTransport->pushJson(503, ['error' => 'down']);

        app(OdooProductReader::class)->run($source, OdooProductReader::SCOPE_VARIANT, false);

        $this->assertSame(0, SourceRecord::withoutWorkspaceScope()->where('data_source_id', $source->id)->count());
        $cursor = SourceSyncCursor::withoutWorkspaceScope()
            ->where('scope', OdooProductReader::SCOPE_VARIANT)
            ->where('data_source_id', $source->id)
            ->first();
        $this->assertSame(SourceSyncCursorState::Error, $cursor?->state);
    }

    #[Test]
    public function reconcile_creates_missing_variant_records_when_template_gets_second_variant(): void
    {
        $source = $this->odooSource();
        $upserter = app(SourceRecordUpserter::class);
        $upserter->upsert($source, SourceRecordInput::make(
            externalModel: 'product.template',
            externalId: '910',
            externalUid: null,
            parentExternalId: null,
            sku: 'SKU-910',
            barcode: null,
            active: true,
            updatedAt: CarbonImmutable::parse('2026-12-01 10:00:00'),
            significantFields: ['name' => 'Dual', 'variant_count' => 1],
            snapshot: ['name' => 'Dual', 'variant_count' => 1, 'create_date' => '2026-12-01 09:00:00'],
        ));

        $this->odooTransport->pushJson(200, [['id' => 910, 'write_date' => '2026-12-08 10:00:00', 'active' => true, 'product_variant_count' => 2]]);
        $this->odooTransport->pushJson(200, [[
            'id' => 910,
            'name' => 'Dual',
            'default_code' => 'SKU-910',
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
            'product_variant_count' => 2,
        ]]);
        $this->odooTransport->pushJson(200, [
            ['id' => 911, 'write_date' => '2026-12-08 10:00:00', 'active' => true, 'product_tmpl_id' => [910, 'Dual']],
            ['id' => 912, 'write_date' => '2026-12-08 10:00:00', 'active' => true, 'product_tmpl_id' => [910, 'Dual']],
        ]);
        $this->odooTransport->pushJson(200, [[
            'id' => 911,
            'name' => 'Dual / Blue',
            'default_code' => 'SKU-910-B',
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
            'product_tmpl_id' => [910, 'Dual'],
            'product_template_attribute_value_ids' => [],
        ], [
            'id' => 912,
            'name' => 'Dual / Red',
            'default_code' => 'SKU-910-R',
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
            'product_tmpl_id' => [910, 'Dual'],
            'product_template_attribute_value_ids' => [],
        ]]);

        app(OdooReconciler::class)->run($source, false);

        $template = SourceRecord::withoutWorkspaceScope()->where('external_id', '910')->firstOrFail();
        $this->assertSame(2, $template->source_snapshot['variant_count'] ?? null);
        $this->assertNull($template->sku);

        $this->assertSame(2, SourceRecord::withoutWorkspaceScope()
            ->where('external_model', 'product.product')
            ->whereIn('external_id', ['911', '912'])
            ->count());
    }

    #[Test]
    public function reconcile_creates_new_template_record_without_type_error(): void
    {
        $source = $this->odooSource();

        $this->odooTransport->pushJson(200, [['id' => 720, 'write_date' => '2026-12-09 10:00:00', 'active' => true, 'product_variant_count' => 1]]);
        $this->odooTransport->pushJson(200, [[
            'id' => 720,
            'name' => 'Brand new',
            'default_code' => 'SKU-720',
            'barcode' => false,
            'active' => true,
            'write_date' => '2026-12-09 10:00:00',
            'create_date' => '2026-12-08 09:00:00',
            'categ_id' => [1, 'C'],
            'weight' => 1,
            'volume' => 1,
            'uom_id' => [1, 'U'],
            'type' => 'product',
            'list_price' => 1,
            'product_variant_count' => 1,
        ]]);
        $this->odooTransport->pushJson(200, []);

        app(OdooReconciler::class)->run($source, false);

        $this->assertSame('Brand new', SourceRecord::withoutWorkspaceScope()->where('external_id', '720')->value('source_snapshot')['name'] ?? null);
    }

    #[Test]
    public function shrink_guard_blocks_when_more_than_30_percent_unseen(): void
    {
        $source = $this->odooSource(['reconcile_shrink_guard' => 30]);
        $upserter = app(SourceRecordUpserter::class);

        for ($id = 1; $id <= 25; $id++) {
            $upserter->upsert($source, SourceRecordInput::make(
                externalModel: 'product.template',
                externalId: (string) $id,
                externalUid: null,
                parentExternalId: null,
                sku: 'SKUT-'.$id,
                barcode: null,
                active: true,
                updatedAt: CarbonImmutable::parse('2026-12-01 10:00:00'),
                significantFields: ['name' => 'T'.$id, 'variant_count' => 1],
                snapshot: ['name' => 'T'.$id, 'variant_count' => 1, 'create_date' => '2026-12-01 09:00:00'],
            ));
        }

        $this->odooTransport->pushJson(200, [
            ['id' => 1, 'write_date' => '2026-12-01 10:00:00', 'active' => true, 'product_variant_count' => 1],
            ['id' => 2, 'write_date' => '2026-12-01 10:00:00', 'active' => true, 'product_variant_count' => 1],
        ]);
        $this->odooTransport->pushJson(200, []);
        $this->odooTransport->pushJson(200, []);

        $result = app(OdooReconciler::class)->run($source, false);

        $this->assertSame('reconcile_shrink_suspected', $result->errorCode);
    }

    #[Test]
    public function shrink_guard_not_applied_below_20_known_records(): void
    {
        $source = $this->odooSource();
        $upserter = app(SourceRecordUpserter::class);

        for ($id = 1; $id <= 10; $id++) {
            $upserter->upsert($source, SourceRecordInput::make(
                externalModel: 'product.template',
                externalId: (string) $id,
                externalUid: null,
                parentExternalId: null,
                sku: 'SKUX-'.$id,
                barcode: null,
                active: true,
                updatedAt: CarbonImmutable::parse('2026-12-01 10:00:00'),
                significantFields: ['name' => 'X'.$id, 'variant_count' => 1],
                snapshot: ['name' => 'X'.$id, 'variant_count' => 1, 'create_date' => '2026-12-01 09:00:00'],
            ));
        }

        $this->odooTransport->pushJson(200, []);
        $this->odooTransport->pushJson(200, []);
        $this->odooTransport->pushJson(200, []);

        $result = app(OdooReconciler::class)->run($source, false);

        $this->assertNull($result->errorCode);
        $this->assertSame(
            10,
            SourceRecord::withoutWorkspaceScope()
                ->where('data_source_id', $source->id)
                ->where('missing_streak', 1)
                ->count(),
        );
    }

    #[Test]
    public function acknowledge_shrink_allows_one_pass(): void
    {
        $source = $this->odooSource(['reconcile_shrink_guard' => 30]);
        $upserter = app(SourceRecordUpserter::class);
        $reconciler = app(OdooReconciler::class);

        for ($id = 1; $id <= 25; $id++) {
            $upserter->upsert($source, SourceRecordInput::make(
                externalModel: 'product.template',
                externalId: (string) $id,
                externalUid: null,
                parentExternalId: null,
                sku: 'SKUA-'.$id,
                barcode: null,
                active: true,
                updatedAt: CarbonImmutable::parse('2026-12-01 10:00:00'),
                significantFields: ['name' => 'A'.$id, 'variant_count' => 1],
                snapshot: ['name' => 'A'.$id, 'variant_count' => 1, 'create_date' => '2026-12-01 09:00:00'],
            ));
        }

        $this->odooTransport->pushJson(200, [['id' => 1, 'write_date' => '2026-12-01 10:00:00', 'active' => true, 'product_variant_count' => 1]]);
        $this->odooTransport->pushJson(200, []);
        $this->odooTransport->pushJson(200, []);
        $reconciler->run($source, false);

        $reconciler->acknowledgeShrink($source, OdooProductReader::SCOPE_TEMPLATE);

        $this->odooTransport->pushJson(200, [['id' => 1, 'write_date' => '2026-12-01 10:00:00', 'active' => true, 'product_variant_count' => 1]]);
        $this->odooTransport->pushJson(200, []);
        $this->odooTransport->pushJson(200, []);
        $result = $reconciler->run($source, false);

        $this->assertNull($result->errorCode);
    }

    #[Test]
    public function missing_streak_increments_only_on_complete_listing(): void
    {
        $source = $this->odooSource();
        $upserter = app(SourceRecordUpserter::class);
        $upserter->upsert($source, SourceRecordInput::make(
            externalModel: 'product.template',
            externalId: '999',
            externalUid: null,
            parentExternalId: null,
            sku: 'SKU-999',
            barcode: null,
            active: true,
            updatedAt: CarbonImmutable::parse('2026-12-01 10:00:00'),
            significantFields: ['name' => 'Lonely', 'variant_count' => 1],
            snapshot: ['name' => 'Lonely', 'variant_count' => 1, 'create_date' => '2026-12-01 09:00:00'],
        ));

        $this->odooTransport->pushJson(503, ['error' => 'down']);
        app(OdooReconciler::class)->run($source, false);

        $this->assertSame(0, SourceRecord::withoutWorkspaceScope()->where('external_id', '999')->value('missing_streak'));
    }

    #[Test]
    public function read_run_does_not_duplicate_records_when_same_page_read_twice(): void
    {
        $fixture = json_decode(file_get_contents(base_path('tests/Fixtures/Odoo/contract_v1/01_simple_template.json')), true, 512, JSON_THROW_ON_ERROR);
        $source = $this->odooSource();

        foreach (range(1, 2) as $_) {
            $this->odooTransport->pushJson(200, $fixture['response']);
            $this->odooTransport->pushJson(200, []);
            app(OdooProductReader::class)->run($source, OdooProductReader::SCOPE_TEMPLATE, false);
        }

        $this->assertSame(1, SourceRecord::withoutWorkspaceScope()->where('data_source_id', $source->id)->count());
    }

    #[Test]
    public function intake_since_all_mode_queues_all_new_records(): void
    {
        $source = $this->odooSource(['intake_since' => 'all']);
        $fixture = json_decode(file_get_contents(base_path('tests/Fixtures/Odoo/contract_v1/01_simple_template.json')), true, 512, JSON_THROW_ON_ERROR);

        $this->odooTransport->pushJson(200, $fixture['response']);
        $this->odooTransport->pushJson(200, []);

        app(OdooProductReader::class)->run($source, OdooProductReader::SCOPE_TEMPLATE, false);

        $record = SourceRecord::withoutWorkspaceScope()->where('external_id', '101')->firstOrFail();
        $this->assertSame(SourceRecordIntakeState::Queued, $record->intake_state);
    }

    #[Test]
    public function intake_since_iso_date_marks_older_create_date_as_baseline(): void
    {
        $source = $this->odooSource(['intake_since' => '2026-12-15T00:00:00+00:00']);
        $fixture = json_decode(file_get_contents(base_path('tests/Fixtures/Odoo/contract_v1/01_simple_template.json')), true, 512, JSON_THROW_ON_ERROR);

        $this->odooTransport->pushJson(200, $fixture['response']);
        $this->odooTransport->pushJson(200, []);

        app(OdooProductReader::class)->run($source, OdooProductReader::SCOPE_TEMPLATE, false);

        $record = SourceRecord::withoutWorkspaceScope()->where('external_id', '101')->firstOrFail();
        $this->assertSame(SourceRecordIntakeState::Baseline, $record->intake_state);
    }

    #[Test]
    public function odoo_read_job_skips_when_auth_failed(): void
    {
        $source = $this->odooSource();
        SourceSyncCursor::withoutWorkspaceScope()->create([
            'workspace_id' => $source->workspace_id,
            'data_source_id' => $source->id,
            'scope' => OdooProductReader::SCOPE_TEMPLATE,
            'state' => SourceSyncCursorState::AuthFailed,
            'cursor' => null,
            'locked_until' => null,
            'lock_token' => null,
            'last_error_code' => 'auth_failed',
            'last_error_message' => 'test',
        ]);

        (new OdooReadJob((string) $source->id))->handle(
            app(OdooProductReader::class),
            app(OdooCategoryReader::class),
            app(OdooAutoIntakeService::class),
            app(OdooBrandMappingService::class),
            app(ProductPreparationService::class),
            app(OdooImportLagCheck::class),
            app(OdooNameAutoReturn::class),
        );

        $this->assertSame([], $this->odooTransport->recorded);
    }

    #[Test]
    public function sources_odoo_read_dry_run_does_not_persist_or_advance_cursor(): void
    {
        $fixture = json_decode(file_get_contents(base_path('tests/Fixtures/Odoo/contract_v1/01_simple_template.json')), true, 512, JSON_THROW_ON_ERROR);
        $source = $this->odooSource();

        $this->odooTransport->pushJson(200, $fixture['response']);
        $this->odooTransport->pushJson(200, []);

        $this->artisan('sources:odoo-read', ['--source' => $source->id, '--dry-run' => true])->assertSuccessful();

        $this->assertSame(0, SourceRecord::withoutWorkspaceScope()->count());
        $this->assertNull(SourceSyncCursor::withoutWorkspaceScope()->where('data_source_id', $source->id)->value('cursor'));
    }

    #[Test]
    public function sources_odoo_reconcile_dry_run_does_not_persist_or_advance_reconcile_cursor(): void
    {
        $source = $this->odooSource();
        $upserter = app(SourceRecordUpserter::class);
        $upserter->upsert($source, SourceRecordInput::make(
            externalModel: 'product.template',
            externalId: '50',
            externalUid: null,
            parentExternalId: null,
            sku: 'SKU-50',
            barcode: null,
            active: true,
            updatedAt: CarbonImmutable::parse('2026-12-01 10:00:00'),
            significantFields: ['name' => 'Fifty', 'variant_count' => 1],
            snapshot: ['name' => 'Fifty', 'variant_count' => 1, 'create_date' => '2026-12-01 09:00:00'],
        ));

        $this->odooTransport->pushJson(200, [['id' => 50, 'write_date' => '2026-12-09 10:00:00', 'active' => true, 'product_variant_count' => 1]]);
        $this->odooTransport->pushJson(200, []);

        $this->artisan('sources:odoo-reconcile', ['--source' => $source->id, '--dry-run' => true])->assertSuccessful();

        $this->assertSame('Fifty', SourceRecord::withoutWorkspaceScope()->where('external_id', '50')->value('source_snapshot')['name']);
        $this->assertNull(SourceSyncCursor::withoutWorkspaceScope()->where('scope', 'product.template:reconcile')->value('cursor'));
    }
}
