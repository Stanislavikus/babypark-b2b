<?php

namespace Tests\Feature\Sources\Odoo;

use App\Enums\SourceSyncCursorState;
use App\Jobs\Sources\OdooReadJob;
use App\Models\SourceRecord;
use App\Models\SourceSyncCursor;
use App\Services\Sources\Odoo\OdooCategoryReader;
use App\Services\Sources\Odoo\OdooFieldAllowlist;
use App\Services\Sources\Odoo\OdooProductReader;
use App\Services\Sources\Odoo\OdooTemplateAttributeValueResolver;
use App\Support\Connectors\Transport\ConnectorHttpTransport;
use Database\Seeders\WorkspaceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\InteractsWithOdooTestFixtures;
use Tests\Support\KeysetPagingOdooTransport;
use Tests\TestCase;

final class OdooAmend5RegressionTest extends TestCase
{
    use InteractsWithOdooTestFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(WorkspaceSeeder::class);
    }

    /**
     * @return array<string, mixed>
     */
    private function templateCatalogRow(int $id, string $writeDate): array
    {
        return [
            'id' => $id,
            'name' => 'T'.$id,
            'default_code' => 'SKU-'.$id,
            'barcode' => false,
            'active' => true,
            'write_date' => $writeDate,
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

    /**
     * @return list<array<string, mixed>>
     */
    private function tenRecordCatalogWithSharedWriteDate(): array
    {
        $rows = [];
        for ($id = 1; $id <= 7; $id++) {
            $rows[] = $this->templateCatalogRow($id, '2026-12-10 10:00:00');
        }
        for ($id = 8; $id <= 10; $id++) {
            $rows[] = $this->templateCatalogRow($id, '2026-12-10 11:00:00');
        }

        return $rows;
    }

    private function bindPagingTransport(KeysetPagingOdooTransport $transport): void
    {
        $this->odooTransport = $transport;
        $this->app->instance(ConnectorHttpTransport::class, $transport);
    }

    #[Test]
    public function same_write_date_chain_reads_all_records_without_looping(): void
    {
        Queue::fake();

        $transport = new KeysetPagingOdooTransport([
            OdooProductReader::SCOPE_TEMPLATE => $this->tenRecordCatalogWithSharedWriteDate(),
            OdooProductReader::SCOPE_VARIANT => [],
        ]);
        $this->bindPagingTransport($transport);

        $source = $this->odooSource([
            'page_size' => 2,
            'max_pages_per_run' => 2,
            'overlap_seconds' => 3600,
        ]);

        $iterations = 0;
        $resume = true;
        while ($resume && $iterations < 20) {
            app(OdooProductReader::class)->run($source, OdooProductReader::SCOPE_TEMPLATE, false);
            $iterations++;
            $cursorPayload = SourceSyncCursor::withoutWorkspaceScope()
                ->where('data_source_id', $source->id)
                ->where('scope', OdooProductReader::SCOPE_TEMPLATE)
                ->value('cursor');
            $resume = is_array($cursorPayload) && ($cursorPayload['resume'] ?? false) === true;
        }

        $this->assertLessThan(20, $iterations, 'Read chain exceeded safety iteration limit (likely infinite re-read).');

        $externalIds = SourceRecord::withoutWorkspaceScope()
            ->where('data_source_id', $source->id)
            ->where('external_model', OdooProductReader::SCOPE_TEMPLATE)
            ->pluck('external_id')
            ->all();

        $this->assertCount(10, $externalIds);
        $this->assertCount(10, array_unique($externalIds));

        $cursor = SourceSyncCursor::withoutWorkspaceScope()
            ->where('data_source_id', $source->id)
            ->where('scope', OdooProductReader::SCOPE_TEMPLATE)
            ->firstOrFail()
            ->cursor;

        $this->assertFalse($cursor['resume'] ?? true);
    }

    #[Test]
    public function after_mid_chain_odoo_failure_next_run_uses_exact_cursor_not_overlap(): void
    {
        $transport = new KeysetPagingOdooTransport([
            OdooProductReader::SCOPE_TEMPLATE => $this->tenRecordCatalogWithSharedWriteDate(),
            OdooProductReader::SCOPE_VARIANT => [],
        ]);
        $transport->failSearchReadForModelOnAttempt(OdooProductReader::SCOPE_TEMPLATE, 2, once: true);
        $this->bindPagingTransport($transport);

        $source = $this->odooSource([
            'page_size' => 2,
            'max_pages_per_run' => 5,
            'overlap_seconds' => 3600,
        ]);

        $firstRun = app(OdooProductReader::class)->run($source, OdooProductReader::SCOPE_TEMPLATE, false);
        $this->assertFalse($firstRun->success);

        $transport->recorded = [];
        app(OdooProductReader::class)->run($source, OdooProductReader::SCOPE_TEMPLATE, false);

        $this->assertNotEmpty($transport->recorded);
        $body = json_decode($transport->recorded[0]['body'], true, 512, JSON_THROW_ON_ERROR);
        $domain = $body['domain'] ?? [];
        $this->assertNotSame([], $domain);
        $this->assertSame('|', $domain[0] ?? null);
    }

    #[Test]
    public function completed_chain_next_run_uses_overlap_window(): void
    {
        $transport = new KeysetPagingOdooTransport([
            OdooProductReader::SCOPE_TEMPLATE => $this->tenRecordCatalogWithSharedWriteDate(),
            OdooProductReader::SCOPE_VARIANT => [],
        ]);
        $this->bindPagingTransport($transport);

        $source = $this->odooSource([
            'page_size' => 2,
            'max_pages_per_run' => 20,
            'overlap_seconds' => 3600,
        ]);

        app(OdooProductReader::class)->run($source, OdooProductReader::SCOPE_TEMPLATE, false);

        $cursor = SourceSyncCursor::withoutWorkspaceScope()
            ->where('data_source_id', $source->id)
            ->where('scope', OdooProductReader::SCOPE_TEMPLATE)
            ->firstOrFail();
        $this->assertFalse($cursor->cursor['resume'] ?? true);

        $transport->recorded = [];
        app(OdooProductReader::class)->run($source, OdooProductReader::SCOPE_TEMPLATE, false);

        $body = json_decode($transport->recorded[0]['body'], true, 512, JSON_THROW_ON_ERROR);
        $clause = ($body['domain'] ?? [])[0] ?? [];
        $this->assertCount(3, $clause);
        $this->assertSame('write_date', $clause[0] ?? null);
        $this->assertSame('>=', $clause[1] ?? null);
    }

    #[Test]
    public function empty_page_with_resume_true_preserves_key_and_clears_resume(): void
    {
        $this->bindFakeOdooTransport();
        $source = $this->odooSource(['page_size' => 5, 'max_pages_per_run' => 1]);
        SourceSyncCursor::withoutWorkspaceScope()->create([
            'workspace_id' => $source->workspace_id,
            'data_source_id' => $source->id,
            'scope' => OdooProductReader::SCOPE_TEMPLATE,
            'state' => SourceSyncCursorState::Idle,
            'cursor' => [
                'write_date' => '2026-12-08 12:00:00',
                'id' => 42,
                'resume' => true,
            ],
        ]);

        $this->odooTransport->pushJson(200, []);
        app(OdooProductReader::class)->run($source, OdooProductReader::SCOPE_TEMPLATE, false);

        $row = SourceSyncCursor::withoutWorkspaceScope()
            ->where('data_source_id', $source->id)
            ->where('scope', OdooProductReader::SCOPE_TEMPLATE)
            ->firstOrFail();

        $this->assertEquals([
            'write_date' => '2026-12-08 12:00:00',
            'id' => 42,
            'resume' => false,
        ], $row->cursor);
    }

    #[Test]
    public function page_without_extractable_cursor_key_does_not_schedule_continuation(): void
    {
        $this->bindFakeOdooTransport();
        Queue::fake();

        $source = $this->odooSource(['page_size' => 1, 'max_pages_per_run' => 1]);
        $this->odooTransport->pushJson(200, [
            ['id' => 1, 'name' => 'Broken'],
        ]);

        app(OdooProductReader::class)->run($source, OdooProductReader::SCOPE_TEMPLATE, false);

        Queue::assertNothingPushed();
    }

    #[Test]
    public function legacy_cursor_without_resume_uses_overlap_not_exact_key(): void
    {
        $transport = new KeysetPagingOdooTransport([
            OdooProductReader::SCOPE_TEMPLATE => [$this->templateCatalogRow(99, '2026-12-10 12:00:00')],
            OdooProductReader::SCOPE_VARIANT => [],
        ]);
        $this->bindPagingTransport($transport);

        $source = $this->odooSource(['page_size' => 5, 'overlap_seconds' => 3600]);
        SourceSyncCursor::withoutWorkspaceScope()->create([
            'workspace_id' => $source->workspace_id,
            'data_source_id' => $source->id,
            'scope' => OdooProductReader::SCOPE_TEMPLATE,
            'state' => SourceSyncCursorState::Idle,
            'cursor' => [
                'write_date' => '2026-12-10 10:00:00',
                'id' => 5,
            ],
        ]);

        app(OdooProductReader::class)->run($source, OdooProductReader::SCOPE_TEMPLATE, false);

        $body = json_decode($transport->recorded[0]['body'], true, 512, JSON_THROW_ON_ERROR);
        $clause = ($body['domain'] ?? [])[0] ?? [];
        $this->assertSame('write_date', $clause[0] ?? null);
        $this->assertSame('>=', $clause[1] ?? null);
    }

    #[Test]
    public function continuation_job_dispatched_only_for_template_when_template_has_more_pages(): void
    {
        Queue::fake();

        $templateRows = [];
        for ($id = 1; $id <= 6; $id++) {
            $templateRows[] = $this->templateCatalogRow($id, '2026-12-10 10:00:00');
        }

        $transport = new KeysetPagingOdooTransport([
            OdooProductReader::SCOPE_TEMPLATE => $templateRows,
            OdooProductReader::SCOPE_VARIANT => [
                ['id' => 501, 'write_date' => '2026-12-10 10:00:00', 'active' => true, 'product_tmpl_id' => [1, 'T1']],
            ],
        ]);
        $this->bindPagingTransport($transport);

        $source = $this->odooSource(['page_size' => 2, 'max_pages_per_run' => 2]);
        app(OdooProductReader::class)->run($source, null, false);

        Queue::assertPushed(OdooReadJob::class, 1);
        $job = Queue::pushed(OdooReadJob::class)[0];
        $this->assertSame(OdooProductReader::SCOPE_TEMPLATE, $job->continuationScope());
        $this->assertTrue($job->skipsCategoryRead());
    }

    #[Test]
    public function continuation_jobs_dispatched_for_both_models_when_both_hit_page_limit(): void
    {
        Queue::fake();

        $templateRows = [];
        $variantRows = [];
        for ($id = 1; $id <= 6; $id++) {
            $templateRows[] = $this->templateCatalogRow($id, '2026-12-10 10:00:00');
            $variantRows[] = [
                'id' => 500 + $id,
                'write_date' => '2026-12-10 10:00:00',
                'active' => true,
                'product_tmpl_id' => [$id, 'T'.$id],
            ];
        }

        $transport = new KeysetPagingOdooTransport([
            OdooProductReader::SCOPE_TEMPLATE => $templateRows,
            OdooProductReader::SCOPE_VARIANT => $variantRows,
        ]);
        $this->bindPagingTransport($transport);

        $source = $this->odooSource(['page_size' => 2, 'max_pages_per_run' => 2]);
        app(OdooProductReader::class)->run($source, null, false);

        $scopes = [];
        Queue::assertPushed(OdooReadJob::class, function (OdooReadJob $job) use (&$scopes): bool {
            $scopes[] = $job->continuationScope();

            return true;
        });
        $this->assertEqualsCanonicalizing(
            [OdooProductReader::SCOPE_TEMPLATE, OdooProductReader::SCOPE_VARIANT],
            $scopes,
        );
    }

    #[Test]
    public function no_continuation_jobs_when_both_models_finish_in_run(): void
    {
        Queue::fake();

        $transport = new KeysetPagingOdooTransport([
            OdooProductReader::SCOPE_TEMPLATE => [$this->templateCatalogRow(1, '2026-12-10 10:00:00')],
            OdooProductReader::SCOPE_VARIANT => [
                ['id' => 501, 'write_date' => '2026-12-10 10:00:00', 'active' => true, 'product_tmpl_id' => [1, 'T1']],
            ],
        ]);
        $this->bindPagingTransport($transport);

        $source = $this->odooSource(['page_size' => 10, 'max_pages_per_run' => 5]);
        app(OdooProductReader::class)->run($source, null, false);

        Queue::assertNothingPushed();
    }

    #[Test]
    public function template_continuation_dispatched_when_variant_scope_fails(): void
    {
        Queue::fake();

        $templateRows = [];
        for ($id = 1; $id <= 6; $id++) {
            $templateRows[] = $this->templateCatalogRow($id, '2026-12-10 10:00:00');
        }

        $transport = new KeysetPagingOdooTransport([
            OdooProductReader::SCOPE_TEMPLATE => $templateRows,
            OdooProductReader::SCOPE_VARIANT => [
                ['id' => 501, 'write_date' => '2026-12-10 10:00:00', 'active' => true, 'product_tmpl_id' => [1, 'T1']],
            ],
        ]);
        $transport->failSearchReadForModelOnAttempt(OdooProductReader::SCOPE_VARIANT, 1, once: true);
        $this->bindPagingTransport($transport);

        $source = $this->odooSource(['page_size' => 2, 'max_pages_per_run' => 2]);
        app(OdooProductReader::class)->run($source, null, false);

        Queue::assertPushed(OdooReadJob::class, 1);
        $this->assertSame(
            OdooProductReader::SCOPE_TEMPLATE,
            Queue::pushed(OdooReadJob::class)[0]->continuationScope(),
        );
    }

    #[Test]
    public function field_map_display_fields_omitted_for_category_model(): void
    {
        $allowlist = app(OdooFieldAllowlist::class);
        $fields = $allowlist->allowedFieldsFor('product.category', ['brand' => 'x_brand']);

        $this->assertNotContains('x_brand', $fields);
    }

    #[Test]
    public function field_map_display_fields_omitted_for_template_attribute_value_model(): void
    {
        $allowlist = app(OdooFieldAllowlist::class);
        $fields = $allowlist->allowedFieldsFor(
            OdooTemplateAttributeValueResolver::MODEL,
            ['brand' => 'x_brand'],
        );

        $this->assertNotContains('x_brand', $fields);
    }

    #[Test]
    public function field_map_display_fields_present_for_product_models(): void
    {
        $allowlist = app(OdooFieldAllowlist::class);
        $map = ['brand' => 'x_brand'];

        $this->assertContains('x_brand', $allowlist->allowedFieldsFor(OdooProductReader::SCOPE_TEMPLATE, $map));
        $this->assertContains('x_brand', $allowlist->allowedFieldsFor(OdooProductReader::SCOPE_VARIANT, $map));
    }

    #[Test]
    public function assert_fields_allowed_rejects_mapped_field_on_category(): void
    {
        $allowlist = app(OdooFieldAllowlist::class);

        $this->expectException(InvalidArgumentException::class);
        $allowlist->assertFieldsAllowed('product.category', ['x_brand'], ['brand' => 'x_brand']);
    }

    #[Test]
    public function category_read_request_excludes_mapped_brand_field(): void
    {
        $transport = new KeysetPagingOdooTransport([
            'product.category' => [
                ['id' => 1, 'name' => 'Cat', 'parent_id' => false, 'complete_name' => 'Cat', 'write_date' => '2026-12-01 10:00:00'],
            ],
        ]);
        $this->bindPagingTransport($transport);

        $source = $this->odooSource(['field_map' => ['brand' => 'x_brand']]);
        app(OdooCategoryReader::class)->run($source, false);

        $this->assertNotEmpty($transport->recorded);
        $body = json_decode($transport->recorded[0]['body'], true, 512, JSON_THROW_ON_ERROR);
        $fields = $body['fields'] ?? [];
        $this->assertNotContains('x_brand', $fields);
    }
}
