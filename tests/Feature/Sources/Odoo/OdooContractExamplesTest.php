<?php

namespace Tests\Feature\Sources\Odoo;

use App\Enums\SourceRecordState;
use App\Enums\SourceSyncCursorState;
use App\Jobs\Sources\OdooReadJob;
use App\Models\Product;
use App\Models\SourceRecord;
use App\Models\SourceSyncCursor;
use App\Services\ProductStructure\BasicProductStructureReconciler;
use App\Services\ProductStructure\ProductStructureIdentity;
use App\Services\Sources\Odoo\OdooProductReader;
use App\Services\Sources\Odoo\OdooReconciler;
use Database\Seeders\WorkspaceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\InteractsWithOdooTestFixtures;
use Tests\TestCase;

final class OdooContractExamplesTest extends TestCase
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
    public function example_4_sku_change_keeps_source_sku_and_notes_remote_code(): void
    {
        $fixture = $this->loadFixture('04_sku_change.json');
        $source = $this->odooSource(['page_size' => 1, 'max_pages_per_run' => 5]);

        $this->odooTransport->pushJson(200, [$fixture['first']]);
        $this->odooTransport->pushJson(200, []);

        app(OdooProductReader::class)->run($source, OdooProductReader::SCOPE_TEMPLATE, false);

        $workspace = $source->fresh()->workspace;
        app(BasicProductStructureReconciler::class)->ensureWorkspace($workspace->id);
        $product = Product::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'product_type_id' => ProductStructureIdentity::basicProductTypeId($workspace->id),
            'onec_guid' => (string) Str::uuid(),
            'sku' => 'WIDGET-OLD',
            'name' => 'Platform widget',
            'data_source_id' => $source->id,
        ]);
        SourceRecord::withoutWorkspaceScope()->where('external_id', '401')->update(['product_id' => $product->id]);

        $this->odooTransport->pushJson(200, [$fixture['second']]);
        $this->odooTransport->pushJson(200, []);

        app(OdooProductReader::class)->run($source, OdooProductReader::SCOPE_TEMPLATE, false);

        $record = SourceRecord::withoutWorkspaceScope()->where('external_id', '401')->firstOrFail();
        $this->assertSame('WIDGET-OLD', $record->sku);
        $this->assertTrue((bool) ($record->source_snapshot['sku_remote_changed'] ?? false));
        $this->assertSame('WIDGET-NEW', $record->source_snapshot['odoo_default_code'] ?? null);
        $this->assertSame('WIDGET-NEW', $record->source_snapshot['odoo_default_code'] ?? null);
        $this->assertSame('WIDGET-OLD', $product->fresh()->sku);
    }

    #[Test]
    public function example_5_ean_duplicate_marks_both_records(): void
    {
        $fixture = $this->loadFixture('05_ean_duplicate.json');
        $source = $this->odooSource(['page_size' => 10]);

        $this->odooTransport->pushJson(200, $fixture['response']);
        $this->odooTransport->pushJson(200, []);

        app(OdooProductReader::class)->run($source, OdooProductReader::SCOPE_TEMPLATE, false);

        $this->assertSame('ean_duplicate', SourceRecord::withoutWorkspaceScope()->where('external_id', '501')->value('conflict_code'));
        $this->assertSame('ean_duplicate', SourceRecord::withoutWorkspaceScope()->where('external_id', '502')->value('conflict_code'));
    }

    #[Test]
    public function example_6_archive_and_restore_does_not_create_duplicate_row(): void
    {
        $fixture = $this->loadFixture('06_archive_restore.json');
        $source = $this->odooSource(['page_size' => 1, 'max_pages_per_run' => 5]);
        foreach (['first', 'archived', 'restored'] as $step) {
            $this->odooTransport->pushJson(200, [$fixture[$step]]);
        }
        $this->odooTransport->pushJson(200, []);

        app(OdooProductReader::class)->run($source, OdooProductReader::SCOPE_TEMPLATE, false);

        $this->assertSame(1, SourceRecord::withoutWorkspaceScope()->where('external_id', '601')->count());
        $record = SourceRecord::withoutWorkspaceScope()->where('external_id', '601')->firstOrFail();
        $this->assertSame(SourceRecordState::Active, $record->source_state);
        $this->assertSame('Restorable again', $record->source_snapshot['name']);
    }

    #[Test]
    public function example_7_three_nightly_reconciles_without_listing_marks_missing(): void
    {
        $fixture = $this->loadFixture('07_missing_three_reconciles.json');
        $source = $this->odooSource();

        $this->odooTransport->pushJson(200, [$fixture['seed']]);
        $this->odooTransport->pushJson(200, []);

        app(OdooProductReader::class)->run($source, OdooProductReader::SCOPE_TEMPLATE, false);

        for ($i = 0; $i < 3; $i++) {
            $this->odooTransport->pushJson(200, []);
            $this->odooTransport->pushJson(200, []);
            app(OdooReconciler::class)->run($source, false);
        }

        $record = SourceRecord::withoutWorkspaceScope()->where('external_id', '701')->firstOrFail();
        $this->assertSame(SourceRecordState::Missing, $record->source_state);
        $this->assertSame(3, $record->missing_streak);
    }

    #[Test]
    public function example_10_transient_503_retries_within_run_then_reads_records(): void
    {
        $fixture = $this->loadFixture('10_transient_503_recovery.json');
        $source = $this->odooSource();

        $this->odooTransport->pushJson(503, ['error' => 'down']);
        $this->odooTransport->pushJson(503, ['error' => 'down']);
        $this->odooTransport->pushJson(200, $fixture['response']);
        $this->odooTransport->pushJson(200, []);

        app(OdooProductReader::class)->run($source, OdooProductReader::SCOPE_TEMPLATE, false);

        $this->assertSame(1, SourceRecord::withoutWorkspaceScope()->where('external_id', '1001')->count());
    }

    #[Test]
    public function example_8_same_write_date_key_pagination_reads_all_five(): void
    {
        $fixture = json_decode(file_get_contents(base_path('tests/Fixtures/Odoo/contract_v1/08_same_write_date_page.json')), true, 512, JSON_THROW_ON_ERROR);
        $source = $this->odooSource(['page_size' => 3, 'max_pages_per_run' => 5]);

        $this->odooTransport->pushJson(200, array_slice($fixture['response'], 0, 3));
        $this->odooTransport->pushJson(200, array_slice($fixture['response'], 3, 2));
        $this->odooTransport->pushJson(200, []);

        app(OdooProductReader::class)->run($source, OdooProductReader::SCOPE_TEMPLATE, false);

        $this->assertSame(5, SourceRecord::withoutWorkspaceScope()->where('data_source_id', $source->id)->count());
    }

    #[Test]
    public function example_9_auth_401_sets_auth_failed_cursor(): void
    {
        $source = $this->odooSource();
        $this->odooTransport->pushJson(401, ['error' => 'auth']);

        app(OdooProductReader::class)->run($source, OdooProductReader::SCOPE_TEMPLATE, false);

        $cursor = SourceSyncCursor::withoutWorkspaceScope()
            ->where('data_source_id', $source->id)
            ->where('scope', OdooProductReader::SCOPE_TEMPLATE)
            ->firstOrFail();

        $this->assertSame(SourceSyncCursorState::AuthFailed, $cursor->state);

        $this->odooTransport->recorded = [];
        Queue::fake();

        $this->artisan('sources:odoo-read-due')->assertSuccessful();

        Queue::assertNotPushed(OdooReadJob::class);
    }

    #[Test]
    public function example_13_hash_exclude_seo_field_does_not_mark_changed(): void
    {
        $fixture = json_decode(file_get_contents(base_path('tests/Fixtures/Odoo/contract_v1/13_hash_exclude_seo.json')), true, 512, JSON_THROW_ON_ERROR);
        $source = $this->odooSource([
            'field_map' => ['seo_name_uk' => 'x_seo_uk'],
            'hash_exclude' => ['seo_name_uk', 'list_price'],
        ]);

        $this->odooTransport->pushJson(200, [$fixture['first']]);
        $this->odooTransport->pushJson(200, []);

        app(OdooProductReader::class)->run($source, OdooProductReader::SCOPE_TEMPLATE, false);

        $this->odooTransport->pushJson(200, [$fixture['second']]);
        $this->odooTransport->pushJson(200, []);

        app(OdooProductReader::class)->run($source, OdooProductReader::SCOPE_TEMPLATE, false);

        $record = SourceRecord::withoutWorkspaceScope()->where('external_id', '901')->firstOrFail();
        $this->assertSame('SEO-v1', $record->source_snapshot['seo_name_uk'] ?? null);
    }

    /**
     * @return array<string, mixed>
     */
    private function loadFixture(string $filename): array
    {
        return json_decode(
            file_get_contents(base_path('tests/Fixtures/Odoo/contract_v1/'.$filename)),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
    }
}
