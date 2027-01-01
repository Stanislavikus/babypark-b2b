<?php

namespace Tests\Feature\Sources\Odoo;

use App\Enums\SourceRecordState;
use App\Enums\SourceSyncCursorState;
use App\Models\DataSource;
use App\Models\SourceRecord;
use App\Models\SourceSyncCursor;
use App\Services\Sources\Odoo\OdooProductReader;
use App\Services\Sources\Odoo\OdooSyncFailureHandler;
use App\Services\Sources\Records\SourceRecordConflictDetector;
use App\Services\Sources\Records\SourceRecordHasher;
use App\Services\Sources\Records\SourceRecordInput;
use App\Services\Sources\Records\SourceRecordReconciler;
use App\Services\Sources\Records\SourceRecordUpserter;
use Carbon\CarbonImmutable;
use Database\Seeders\WorkspaceSeeder;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\InteractsWithOdooTestFixtures;
use Tests\Support\ThrowOnFirstCallSourceRecordUpserter;
use Tests\TestCase;

final class OdooAmend3RegressionTest extends TestCase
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
    private function templateRow(int $id, string $writeDate, string $createDate = '2026-12-01 08:00:00'): array
    {
        return [
            'id' => $id,
            'name' => 'T'.$id,
            'default_code' => 'SKU-'.$id,
            'barcode' => false,
            'active' => true,
            'write_date' => $writeDate,
            'create_date' => $createDate,
            'categ_id' => [1, 'C'],
            'weight' => 1,
            'volume' => 1,
            'uom_id' => [1, 'U'],
            'type' => 'product',
            'list_price' => 1,
            'product_variant_count' => 1,
        ];
    }

    private function seedCursor(
        DataSource $source,
        string $scope,
        array $cursor,
    ): SourceSyncCursor {
        return SourceSyncCursor::withoutWorkspaceScope()->create([
            'workspace_id' => $source->workspace_id,
            'data_source_id' => $source->id,
            'scope' => $scope,
            'state' => SourceSyncCursorState::Idle,
            'cursor' => $cursor,
            'lock_token' => null,
            'locked_until' => null,
        ]);
    }

    #[Test]
    public function empty_template_page_preserves_stored_cursor_and_clears_lock(): void
    {
        $source = $this->odooSource(['page_size' => 5, 'max_pages_per_run' => 1]);
        $stored = ['write_date' => '2026-12-08 12:00:00', 'id' => 42];
        $row = $this->seedCursor($source, OdooProductReader::SCOPE_TEMPLATE, $stored);
        $beforeSuccess = $row->last_success_at;

        $this->odooTransport->pushJson(200, []);

        app(OdooProductReader::class)->run($source, OdooProductReader::SCOPE_TEMPLATE, false);

        $row = $row->fresh();
        $this->assertEquals([...$stored, 'resume' => false], $row->cursor);
        $this->assertSame(SourceSyncCursorState::Idle, $row->state);
        $this->assertNull($row->lock_token);
        $this->assertTrue($row->last_success_at !== null && $row->last_success_at->gt($beforeSuccess ?? CarbonImmutable::parse('2000-01-01')));
    }

    #[Test]
    public function empty_variant_page_preserves_stored_cursor_and_clears_lock(): void
    {
        $source = $this->odooSource(['page_size' => 5, 'max_pages_per_run' => 1]);
        $stored = ['write_date' => '2026-12-08 13:00:00', 'id' => 7];
        $row = $this->seedCursor($source, OdooProductReader::SCOPE_VARIANT, $stored);

        $this->odooTransport->pushJson(200, []);

        app(OdooProductReader::class)->run($source, OdooProductReader::SCOPE_VARIANT, false);

        $row = $row->fresh();
        $this->assertEquals([...$stored, 'resume' => false], $row->cursor);
        $this->assertNull($row->lock_token);
        $this->assertSame(SourceSyncCursorState::Idle, $row->state);
    }

    #[Test]
    public function full_template_page_then_empty_page_keeps_cursor_on_last_row_of_first_page(): void
    {
        $source = $this->odooSource(['page_size' => 2, 'max_pages_per_run' => 5, 'overlap_seconds' => 3600]);

        $this->odooTransport->pushJson(200, [
            $this->templateRow(1, '2026-12-10 10:00:00'),
            $this->templateRow(2, '2026-12-10 11:00:00'),
        ]);
        $this->odooTransport->pushJson(200, []);

        app(OdooProductReader::class)->run($source, OdooProductReader::SCOPE_TEMPLATE, false);

        $cursor = SourceSyncCursor::withoutWorkspaceScope()
            ->where('data_source_id', $source->id)
            ->where('scope', OdooProductReader::SCOPE_TEMPLATE)
            ->firstOrFail();

        $this->assertSame('2026-12-10 11:00:00', $cursor->cursor['write_date'] ?? null);
        $this->assertSame(2, $cursor->cursor['id'] ?? null);
    }

    #[Test]
    public function next_template_run_after_empty_tail_uses_overlap_domain_not_full_catalog(): void
    {
        $source = $this->odooSource(['page_size' => 2, 'max_pages_per_run' => 5, 'overlap_seconds' => 3600]);

        $this->odooTransport->pushJson(200, [
            $this->templateRow(1, '2026-12-10 10:00:00'),
            $this->templateRow(2, '2026-12-10 11:00:00'),
        ]);
        $this->odooTransport->pushJson(200, []);

        app(OdooProductReader::class)->run($source, OdooProductReader::SCOPE_TEMPLATE, false);

        $this->odooTransport->recorded = [];
        $this->odooTransport->pushJson(200, []);

        app(OdooProductReader::class)->run($source, OdooProductReader::SCOPE_TEMPLATE, false);

        $this->assertCount(1, $this->odooTransport->recorded);
        $body = json_decode($this->odooTransport->recorded[0]['body'], true, 512, JSON_THROW_ON_ERROR);
        $domain = $body['domain'] ?? [];
        $this->assertNotSame([], $domain);
        $this->assertStringContainsString('write_date', json_encode($domain, JSON_THROW_ON_ERROR));
    }

    #[Test]
    public function idle_template_run_does_not_reapply_conflicts(): void
    {
        $source = $this->odooSource(['page_size' => 5, 'max_pages_per_run' => 1]);
        $upserter = app(SourceRecordUpserter::class);
        $upserter->upsert($source, SourceRecordInput::make(
            externalModel: OdooProductReader::SCOPE_TEMPLATE,
            externalId: '77',
            externalUid: null,
            parentExternalId: null,
            sku: 'SKU-77',
            barcode: null,
            active: true,
            updatedAt: CarbonImmutable::parse('2026-12-01 10:00:00'),
            significantFields: ['name' => 'Stale', 'variant_count' => 1],
            snapshot: ['name' => 'Stale', 'variant_count' => 1, 'create_date' => '2026-12-01 09:00:00'],
        ));

        SourceRecord::withoutWorkspaceScope()
            ->where('external_id', '77')
            ->update(['conflict_code' => 'sku_missing']);

        $this->odooTransport->pushJson(200, []);

        app(OdooProductReader::class)->run($source, OdooProductReader::SCOPE_TEMPLATE, false);

        $this->assertSame(
            'sku_missing',
            SourceRecord::withoutWorkspaceScope()->where('external_id', '77')->value('conflict_code'),
        );
    }

    #[Test]
    public function sync_failure_handler_recognizes_deadlock_1213(): void
    {
        $handler = app(OdooSyncFailureHandler::class);

        $deadlock = $this->queryExceptionWithErrorInfo(
            'update source_records set sku = ? where id = ?',
            ['SKU', 1],
            ['40001', 1213, 'Deadlock found when trying to get lock'],
            1213,
        );

        $this->assertTrue($handler->isDatabaseLockFailure($deadlock));
    }

    #[Test]
    public function sync_failure_handler_recognizes_lock_wait_timeout_1205(): void
    {
        $handler = app(OdooSyncFailureHandler::class);

        $timeout = $this->queryExceptionWithErrorInfo(
            'update source_records set sku = ? where id = ?',
            ['SKU', 1],
            ['HY000', 1205, 'Lock wait timeout exceeded'],
            1205,
        );

        $this->assertTrue($handler->isDatabaseLockFailure($timeout));
    }

    #[Test]
    public function sync_failure_handler_does_not_treat_unique_violation_with_odoo_id_in_sql_as_lock(): void
    {
        $handler = app(OdooSyncFailureHandler::class);

        $duplicate = $this->queryExceptionWithErrorInfo(
            'insert into `source_records` (`external_id`, `data_source_id`) values (1213, ?)',
            ['ds-1'],
            ['23000', 1062, "Duplicate entry '1213-ds' for key"],
            23000,
        );

        $this->assertFalse($handler->isDatabaseLockFailure($duplicate));
    }

    #[Test]
    public function unique_violation_during_read_propagates_not_transient(): void
    {
        $source = $this->odooSource(['page_size' => 10, 'max_pages_per_run' => 1]);
        $this->seedCursor($source, OdooProductReader::SCOPE_TEMPLATE, ['write_date' => '2026-12-01 00:00:00', 'id' => 1]);

        $duplicate = $this->queryExceptionWithErrorInfo(
            'insert into `source_records` (`external_id`) values (1213)',
            [1213],
            ['23000', 1062, "Duplicate entry '1213'"],
            23000,
        );

        $this->app->instance(SourceRecordUpserter::class, new ThrowOnFirstCallSourceRecordUpserter(
            $duplicate,
            app(SourceRecordHasher::class),
            app(SourceRecordConflictDetector::class),
        ));

        $this->odooTransport->pushJson(200, [$this->templateRow(50, '2026-12-10 10:00:00')]);

        $this->expectException(QueryException::class);

        app(OdooProductReader::class)->run($source, OdooProductReader::SCOPE_TEMPLATE, false);
    }

    /**
     * @param  array<int, mixed>  $errorInfo
     */
    private function queryExceptionWithErrorInfo(
        string $sql,
        array $bindings,
        array $errorInfo,
        int $pdoCode,
    ): QueryException {
        $exception = new QueryException(
            'mysql',
            $sql,
            $bindings,
            new \PDOException('driver failure', $pdoCode),
        );
        $exception->errorInfo = $errorInfo;

        return $exception;
    }

    #[Test]
    public function database_deadlock_during_upsert_marks_cursor_transient_and_allows_retry(): void
    {
        $source = $this->odooSource(['page_size' => 10, 'max_pages_per_run' => 1]);
        $this->seedCursor($source, OdooProductReader::SCOPE_TEMPLATE, ['write_date' => '2026-12-01 00:00:00', 'id' => 1]);

        $deadlock = new QueryException(
            'sqlite',
            'select 1',
            [],
            new \PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock', 40001),
        );

        $this->app->instance(SourceRecordUpserter::class, new ThrowOnFirstCallSourceRecordUpserter(
            $deadlock,
            app(SourceRecordHasher::class),
            app(SourceRecordConflictDetector::class),
        ));

        $this->odooTransport->pushJson(200, [$this->templateRow(50, '2026-12-10 10:00:00')]);

        $result = app(OdooProductReader::class)->run($source, OdooProductReader::SCOPE_TEMPLATE, false);

        $this->assertFalse($result->success);
        $this->assertSame('transient', $result->errorCode);

        $cursor = SourceSyncCursor::withoutWorkspaceScope()
            ->where('data_source_id', $source->id)
            ->where('scope', OdooProductReader::SCOPE_TEMPLATE)
            ->firstOrFail();

        $this->assertNull($cursor->lock_token);
        $this->assertSame(SourceSyncCursorState::Error, $cursor->state);

        $this->odooTransport->recorded = [];
        $this->odooTransport->pushJson(200, []);

        $this->app->forgetInstance(SourceRecordUpserter::class);
        $this->app->forgetInstance(OdooProductReader::class);
        $retry = app(OdooProductReader::class)->run($source, OdooProductReader::SCOPE_TEMPLATE, false);
        $this->assertTrue($retry->success);
    }

    #[Test]
    public function apply_full_listing_uses_two_transactions_for_201_records(): void
    {
        $source = $this->odooSource();
        $upserter = app(SourceRecordUpserter::class);

        for ($id = 1; $id <= 201; $id++) {
            $upserter->upsert($source, SourceRecordInput::make(
                externalModel: OdooProductReader::SCOPE_TEMPLATE,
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

        $transactionCount = 0;
        Event::listen(TransactionBeginning::class, function () use (&$transactionCount): void {
            $transactionCount++;
        });

        app(SourceRecordReconciler::class)->applyFullListing(
            $source,
            OdooProductReader::SCOPE_TEMPLATE,
            ['1', '2'],
            true,
            3,
        );

        Event::forget(TransactionBeginning::class);

        $this->assertSame(2, $transactionCount);
    }

    #[Test]
    public function apply_full_listing_batching_preserves_missing_streak_logic(): void
    {
        $source = $this->odooSource();
        $upserter = app(SourceRecordUpserter::class);

        foreach ([1 => 0, 2 => 2, 3 => 2, 4 => 0] as $externalId => $missingStreak) {
            $upserter->upsert($source, SourceRecordInput::make(
                externalModel: OdooProductReader::SCOPE_TEMPLATE,
                externalId: (string) $externalId,
                externalUid: null,
                parentExternalId: null,
                sku: 'SKU-'.$externalId,
                barcode: null,
                active: true,
                updatedAt: CarbonImmutable::parse('2026-12-01 10:00:00'),
                significantFields: ['name' => 'T'.$externalId, 'variant_count' => 1],
                snapshot: ['name' => 'T'.$externalId, 'variant_count' => 1, 'create_date' => '2026-12-01 09:00:00'],
            ));

            if ($missingStreak > 0) {
                SourceRecord::withoutWorkspaceScope()
                    ->where('external_id', (string) $externalId)
                    ->update(['missing_streak' => $missingStreak]);
            }
        }

        app(SourceRecordReconciler::class)->applyFullListing(
            $source,
            OdooProductReader::SCOPE_TEMPLATE,
            ['1'],
            true,
            3,
        );

        $rows = SourceRecord::withoutWorkspaceScope()
            ->where('data_source_id', $source->id)
            ->where('external_model', OdooProductReader::SCOPE_TEMPLATE)
            ->orderBy('external_id')
            ->get()
            ->keyBy('external_id');

        $this->assertSame(0, (int) $rows['1']->missing_streak);
        $this->assertSame(3, (int) $rows['2']->missing_streak);
        $this->assertSame(SourceRecordState::Missing, $rows['2']->source_state);
        $this->assertSame(3, (int) $rows['3']->missing_streak);
        $this->assertSame(SourceRecordState::Missing, $rows['3']->source_state);
        $this->assertSame(1, (int) $rows['4']->missing_streak);
    }
}
