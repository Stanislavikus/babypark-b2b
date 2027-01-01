<?php

namespace Tests\Feature\Sources\Odoo;

use App\Enums\SourceRecordState;
use App\Jobs\Sources\OdooReadJob;
use App\Models\DataSource;
use App\Models\SourceRecord;
use App\Models\SourceSyncCursor;
use App\Services\Sources\Odoo\OdooProductReader;
use App\Services\Sources\Odoo\OdooReconciler;
use App\Services\Sources\Records\SourceRecordInput;
use App\Services\Sources\Records\SourceRecordUpserter;
use App\Support\Connectors\Transport\ConnectorHttpTransport;
use Carbon\CarbonImmutable;
use Database\Seeders\WorkspaceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\InteractsWithOdooTestFixtures;
use Tests\Support\KeysetPagingOdooTransport;
use Tests\Support\Odoo\StrictOdooDomain;
use Tests\TestCase;

final class OdooE1cStrictReadScopeTest extends TestCase
{
    use InteractsWithOdooTestFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(WorkspaceSeeder::class);
    }

    /**
     * @return array{templates: list<array<string, mixed>>, variants: list<array<string, mixed>>}
     */
    private function catalogFixture(): array
    {
        $templates = [];
        $variants = [];

        $prepStates = [
            1 => 'prep',
            2 => 'ready',
            3 => false,
            4 => 'prep',
            5 => false,
            6 => 'ready',
            7 => false,
            8 => 'prep',
            9 => 'ready',
            10 => false,
            11 => 'prep',
            12 => 'ready',
        ];

        foreach ($prepStates as $id => $prep) {
            $writeDate = in_array($id, [11, 12], true) ? '2026-12-10 10:00:00' : sprintf('2026-12-%02d 10:00:00', min(28, $id + 4));

            $templates[] = [
                'id' => $id,
                'name' => 'T'.$id,
                'default_code' => 'SKU-T'.$id,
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
                'product_variant_count' => 2,
                'bp_prep_state' => $prep,
            ];

            $variants[] = [
                'id' => 1000 + $id,
                'name' => 'V'.$id,
                'default_code' => 'SKU-V'.$id,
                'barcode' => false,
                'active' => true,
                'write_date' => $writeDate,
                'create_date' => '2026-12-01 08:00:00',
                'product_tmpl_id' => [$id, 'T'.$id],
                'product_template_attribute_value_ids' => [],
                'display_name' => 'V'.$id,
            ];
        }

        return ['templates' => $templates, 'variants' => $variants];
    }

    private function bindStrictTransport(array $catalog): KeysetPagingOdooTransport
    {
        $transport = new KeysetPagingOdooTransport([
            OdooProductReader::SCOPE_TEMPLATE => $catalog['templates'],
            OdooProductReader::SCOPE_VARIANT => $catalog['variants'],
            'product.category' => [],
        ]);
        $this->app->instance(ConnectorHttpTransport::class, $transport);

        return $transport;
    }

    /**
     * @param  array<string, mixed>  $readScope
     * @param  array<string, mixed>  $settings
     */
    private function scopedSource(array $readScope, array $settings = []): DataSource
    {
        return $this->odooSource(array_merge([
            'field_map' => ['prep_state' => 'bp_prep_state'],
            'read_scope' => $readScope,
            'page_size' => 4,
            'max_pages_per_run' => 10,
            'intake_since' => 'all',
        ], $settings));
    }

    #[Test]
    public function only_with_prep_state_reads_matching_templates_and_variants_only(): void
    {
        $catalog = $this->catalogFixture();
        $this->bindStrictTransport($catalog);
        $source = $this->scopedSource(['only_with_prep_state' => true]);

        app(OdooProductReader::class)->run($source, null, false);

        $templateIds = SourceRecord::withoutWorkspaceScope()
            ->where('data_source_id', $source->id)
            ->where('external_model', OdooProductReader::SCOPE_TEMPLATE)
            ->orderBy('external_id')
            ->pluck('external_id')
            ->map(fn (string $id): int => (int) $id)
            ->all();

        $this->assertEqualsCanonicalizing([1, 2, 4, 6, 8, 9, 11, 12], $templateIds);

        $variantParents = SourceRecord::withoutWorkspaceScope()
            ->where('data_source_id', $source->id)
            ->where('external_model', OdooProductReader::SCOPE_VARIANT)
            ->pluck('parent_external_id')
            ->map(fn (?string $id): int => (int) $id)
            ->unique()
            ->all();

        $this->assertEqualsCanonicalizing($templateIds, $variantParents);
    }

    #[Test]
    public function odoo_ids_reads_exact_templates_and_variants(): void
    {
        $catalog = $this->catalogFixture();
        $this->bindStrictTransport($catalog);
        $source = $this->scopedSource(['odoo_ids' => [2, 5, 9]]);

        app(OdooProductReader::class)->run($source, null, false);

        $templateIds = SourceRecord::withoutWorkspaceScope()
            ->where('data_source_id', $source->id)
            ->where('external_model', OdooProductReader::SCOPE_TEMPLATE)
            ->orderBy('external_id')
            ->pluck('external_id')
            ->map(fn (string $id): int => (int) $id)
            ->all();

        $this->assertEqualsCanonicalizing([2, 5, 9], $templateIds);

        $variantParents = SourceRecord::withoutWorkspaceScope()
            ->where('data_source_id', $source->id)
            ->where('external_model', OdooProductReader::SCOPE_VARIANT)
            ->pluck('parent_external_id')
            ->map(fn (?string $id): int => (int) $id)
            ->all();

        $this->assertEqualsCanonicalizing([2, 5, 9], $variantParents);
    }

    #[Test]
    public function prep_state_and_odoo_ids_apply_together(): void
    {
        $catalog = $this->catalogFixture();
        $this->bindStrictTransport($catalog);
        $source = $this->scopedSource([
            'only_with_prep_state' => true,
            'odoo_ids' => [1, 2, 3, 4, 5],
        ]);

        app(OdooProductReader::class)->run($source, null, false);

        $templateIds = SourceRecord::withoutWorkspaceScope()
            ->where('data_source_id', $source->id)
            ->where('external_model', OdooProductReader::SCOPE_TEMPLATE)
            ->orderBy('external_id')
            ->pluck('external_id')
            ->map(fn (string $id): int => (int) $id)
            ->all();

        $this->assertEqualsCanonicalizing([1, 2, 4], $templateIds);
    }

    #[Test]
    public function scoped_keyset_paging_reads_all_rows_without_gaps_or_duplicates(): void
    {
        Queue::fake();

        $catalog = $this->catalogFixture();
        $this->bindStrictTransport($catalog);
        $source = $this->scopedSource(['only_with_prep_state' => true], [
            'page_size' => 3,
            'max_pages_per_run' => 10,
        ]);

        $expected = [1, 2, 4, 6, 8, 9, 11, 12];
        $iterations = 0;
        $resume = true;

        while ($resume && $iterations < 15) {
            app(OdooProductReader::class)->run($source, OdooProductReader::SCOPE_TEMPLATE, false);
            $iterations++;
            $cursor = SourceSyncCursor::withoutWorkspaceScope()
                ->where('data_source_id', $source->id)
                ->where('scope', OdooProductReader::SCOPE_TEMPLATE)
                ->first();
            $resume = is_array($cursor?->cursor) && ($cursor->cursor['resume'] ?? false) === true;
        }

        $seen = SourceRecord::withoutWorkspaceScope()
            ->where('data_source_id', $source->id)
            ->where('external_model', OdooProductReader::SCOPE_TEMPLATE)
            ->pluck('external_id')
            ->map(fn (string $id): int => (int) $id)
            ->all();

        $this->assertEqualsCanonicalizing($expected, $seen);
        $this->assertFalse($resume, 'Cursor resume should be cleared after full scoped listing.');
    }

    #[Test]
    public function reconcile_with_scope_does_not_mark_out_of_scope_records_missing(): void
    {
        $catalog = $this->catalogFixture();
        $this->bindStrictTransport($catalog);
        $source = $this->scopedSource([
            'odoo_ids' => [1, 2, 3],
            'only_with_prep_state' => false,
        ], ['missing_threshold' => 2]);

        app(OdooProductReader::class)->run($source, OdooProductReader::SCOPE_TEMPLATE, false);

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
            significantFields: ['name' => 'Outside', 'prep_state' => 'prep'],
            snapshot: ['name' => 'Outside', 'prep_state' => 'prep', 'create_date' => '2026-12-01 09:00:00'],
        ));

        $catalog['templates'] = array_values(array_filter(
            $catalog['templates'],
            fn (array $row): bool => $row['id'] !== 3,
        ));
        $this->bindStrictTransport($catalog);

        for ($i = 0; $i < 3; $i++) {
            app(OdooReconciler::class)->run($source, false);
        }

        $outside = SourceRecord::withoutWorkspaceScope()->where('external_id', '99')->firstOrFail();
        $this->assertSame(0, (int) $outside->missing_streak);
        $this->assertSame(SourceRecordState::Active, $outside->source_state);

        $inside = SourceRecord::withoutWorkspaceScope()
            ->where('data_source_id', $source->id)
            ->where('external_id', '3')
            ->firstOrFail();

        $this->assertGreaterThanOrEqual(2, (int) $inside->missing_streak);
        $this->assertSame(SourceRecordState::Missing, $inside->source_state);
    }

    #[Test]
    public function max_templates_with_prep_scope_stops_on_strict_stub(): void
    {
        Queue::fake();

        $catalog = $this->catalogFixture();
        $this->bindStrictTransport($catalog);
        $source = $this->scopedSource(['only_with_prep_state' => true, 'max_templates' => 2], [
            'page_size' => 10,
        ]);

        app(OdooProductReader::class)->run($source, OdooProductReader::SCOPE_TEMPLATE, false);

        Queue::assertNotPushed(OdooReadJob::class);

        $cursor = SourceSyncCursor::withoutWorkspaceScope()
            ->where('data_source_id', $source->id)
            ->where('scope', OdooProductReader::SCOPE_TEMPLATE)
            ->first();

        $this->assertTrue(($cursor->cursor['read_scope_limit_reached'] ?? false) === true);
        $this->assertGreaterThanOrEqual(2, SourceRecord::withoutWorkspaceScope()->where('data_source_id', $source->id)->where('external_model', OdooProductReader::SCOPE_TEMPLATE)->count());
    }

    #[Test]
    public function invalid_nested_pagination_domain_from_legacy_builder_is_rejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        StrictOdooDomain::assertValid([
            '&',
            ['bp_prep_state', '!=', false],
            [['write_date', '>=', '2026-01-01 00:00:00']],
        ]);
    }
}
