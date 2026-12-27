<?php

namespace Tests\Feature\Sources\Odoo;

use App\Enums\SourceRecordState;
use App\Models\DataSource;
use App\Models\SourceRecord;
use App\Services\Sources\Odoo\OdooProductReader;
use App\Services\Sources\Odoo\OdooReconciler;
use App\Services\Sources\Records\SourceRecordInput;
use App\Services\Sources\Records\SourceRecordUpserter;
use App\Support\Connectors\Transport\ConnectorHttpTransport;
use Carbon\CarbonImmutable;
use Database\Seeders\WorkspaceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\InteractsWithOdooTestFixtures;
use Tests\Support\KeysetPagingOdooTransport;
use Tests\TestCase;

final class OdooE1cAmend2ReconcileTest extends TestCase
{
    use InteractsWithOdooTestFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(WorkspaceSeeder::class);
    }

    /**
     * @param  array<string, list<array<string, mixed>>>  $catalog
     */
    private function bindCatalog(array $catalog): KeysetPagingOdooTransport
    {
        $catalog['product.category'] = [];

        $transport = new KeysetPagingOdooTransport($catalog);
        $this->app->instance(ConnectorHttpTransport::class, $transport);

        return $transport;
    }

    private function prepCatalogSlice(int $from, int $to): array
    {
        $templates = [];
        $variants = [];

        for ($id = $from; $id <= $to; $id++) {
            $templates[] = [
                'id' => $id,
                'name' => 'T'.$id,
                'default_code' => 'SKU-T'.$id,
                'barcode' => false,
                'active' => true,
                'write_date' => sprintf('2026-12-%02d 10:00:00', min(28, ($id % 28) + 1)),
                'create_date' => '2026-12-01 08:00:00',
                'categ_id' => [1, 'C'],
                'weight' => 1,
                'volume' => 1,
                'uom_id' => [1, 'U'],
                'type' => 'product',
                'list_price' => 1,
                'product_variant_count' => 1,
                'bp_prep_state' => 'prep',
            ];

            $variants[] = [
                'id' => 1000 + $id,
                'name' => 'V'.$id,
                'default_code' => 'SKU-V'.$id,
                'barcode' => false,
                'active' => true,
                'write_date' => sprintf('2026-12-%02d 10:00:00', min(28, ($id % 28) + 1)),
                'create_date' => '2026-12-01 08:00:00',
                'product_tmpl_id' => [$id, 'T'.$id],
                'product_template_attribute_value_ids' => [],
                'display_name' => 'V'.$id,
            ];
        }

        return [
            OdooProductReader::SCOPE_TEMPLATE => $templates,
            OdooProductReader::SCOPE_VARIANT => $variants,
        ];
    }

    private function upsertTemplate(DataSource $source, int $id, array $extraSnapshot = []): void
    {
        app(SourceRecordUpserter::class)->upsert($source, SourceRecordInput::make(
            externalModel: OdooProductReader::SCOPE_TEMPLATE,
            externalId: (string) $id,
            externalUid: null,
            parentExternalId: null,
            sku: 'SKU-T'.$id,
            barcode: null,
            active: true,
            updatedAt: CarbonImmutable::parse('2026-12-01 10:00:00'),
            significantFields: array_merge(['name' => 'T'.$id, 'prep_state' => 'prep'], $extraSnapshot),
            snapshot: array_merge([
                'name' => 'T'.$id,
                'prep_state' => 'prep',
                'variant_count' => 1,
                'create_date' => '2026-12-01 09:00:00',
            ], $extraSnapshot),
        ));
    }

    #[Test]
    public function reconcile_respects_max_templates_for_new_hydrates_but_updates_known(): void
    {
        $catalog = $this->prepCatalogSlice(1, 12);
        $this->bindCatalog($catalog);

        $source = $this->odooSource([
            'field_map' => ['prep_state' => 'bp_prep_state'],
            'read_scope' => [
                'only_with_prep_state' => true,
                'max_templates' => 4,
            ],
            'intake_since' => 'all',
        ]);

        $this->upsertTemplate($source, 1);
        $this->upsertTemplate($source, 2);

        app(OdooReconciler::class)->run($source, false);

        $count = SourceRecord::withoutWorkspaceScope()
            ->where('data_source_id', $source->id)
            ->where('external_model', OdooProductReader::SCOPE_TEMPLATE)
            ->count();

        $this->assertSame(4, $count);

        foreach ($catalog[OdooProductReader::SCOPE_TEMPLATE] as &$templateRow) {
            if ($templateRow['id'] === 2) {
                $templateRow['product_variant_count'] = 3;
            }
        }
        unset($templateRow);
        $this->bindCatalog($catalog);

        app(OdooReconciler::class)->run($source, false);

        $this->assertSame(4, SourceRecord::withoutWorkspaceScope()
            ->where('data_source_id', $source->id)
            ->where('external_model', OdooProductReader::SCOPE_TEMPLATE)
            ->count());

        $updated = SourceRecord::withoutWorkspaceScope()
            ->where('data_source_id', $source->id)
            ->where('external_id', '2')
            ->firstOrFail();

        $this->assertSame(3, (int) ($updated->source_snapshot['variant_count'] ?? 0));
    }

    #[Test]
    public function a_full_limit_holds_back_only_old_products(): void
    {
        $catalog = $this->prepCatalogSlice(1, 6);
        foreach ([4, 5, 6] as $new) {
            $catalog[OdooProductReader::SCOPE_TEMPLATE][$new - 1]['create_date'] = '2026-12-10 08:00:00';
            $catalog[OdooProductReader::SCOPE_TEMPLATE][$new - 1]['write_date'] = '2026-12-20 08:00:00';
        }
        $catalog[OdooProductReader::SCOPE_TEMPLATE][0]['name'] = 'Changed in Odoo';
        $catalog[OdooProductReader::SCOPE_TEMPLATE][0]['write_date'] = '2026-12-21 08:00:00';
        $this->bindCatalog($catalog);
        $settings = [
            'field_map' => ['prep_state' => 'bp_prep_state'],
            'read_scope' => ['only_with_prep_state' => true, 'max_templates' => 1],
            'intake_since' => '2026-12-05T00:00:00+00:00',
            'page_size' => 2,
        ];

        $scheduled = $this->odooSource($settings);
        $this->upsertTemplate($scheduled, 1);
        app(OdooProductReader::class)->run($scheduled, OdooProductReader::SCOPE_TEMPLATE, false);

        $this->assertSame([1, 4, 5, 6], $this->taken($scheduled));
        $this->assertSame('Changed in Odoo', SourceRecord::withoutWorkspaceScope()->where('external_id', '1')->firstOrFail()->source_snapshot['name']);

        SourceRecord::withoutWorkspaceScope()->where('data_source_id', $scheduled->id)->where('external_id', '!=', '1')->delete();
        app(OdooReconciler::class)->run($scheduled, false);

        $this->assertSame([1, 4, 5, 6], $this->taken($scheduled));
    }

    /** @return list<int> */
    private function taken(DataSource $source): array
    {
        return SourceRecord::withoutWorkspaceScope()
            ->where('data_source_id', $source->id)
            ->where('external_model', OdooProductReader::SCOPE_TEMPLATE)
            ->pluck('external_id')->map(fn (string $id): int => (int) $id)->sort()->values()->all();
    }

    #[Test]
    public function shrink_guard_ignores_ineligible_records_when_read_scope_restricted(): void
    {
        $catalog = $this->prepCatalogSlice(1, 3);
        $transport = $this->bindCatalog($catalog);

        $source = $this->odooSource([
            'field_map' => ['prep_state' => 'bp_prep_state'],
            'read_scope' => ['odoo_ids' => [1, 2, 3]],
            'intake_since' => 'all',
        ]);

        $upserter = app(SourceRecordUpserter::class);
        for ($id = 1; $id <= 3; $id++) {
            $this->upsertTemplate($source, $id);
        }

        for ($id = 100; $id <= 199; $id++) {
            $upserter->upsert($source, SourceRecordInput::make(
                externalModel: OdooProductReader::SCOPE_TEMPLATE,
                externalId: (string) $id,
                externalUid: null,
                parentExternalId: null,
                sku: 'LEG-'.$id,
                barcode: null,
                active: true,
                updatedAt: CarbonImmutable::parse('2026-12-01 10:00:00'),
                significantFields: ['name' => 'Legacy '.$id],
                snapshot: ['name' => 'Legacy '.$id, 'create_date' => '2026-12-01 09:00:00'],
            ));
        }

        $result = app(OdooReconciler::class)->run($source, false);

        $this->assertTrue($result->success);
        $this->assertNotSame('reconcile_shrink_suspected', $result->errorCode);
    }

    #[Test]
    public function shrink_guard_still_triggers_for_real_shrink_inside_restricted_scope(): void
    {
        $catalog = $this->prepCatalogSlice(1, 5);
        $this->bindCatalog($catalog);

        $source = $this->odooSource([
            'field_map' => ['prep_state' => 'bp_prep_state'],
            'read_scope' => ['only_with_prep_state' => true],
            'intake_since' => 'all',
            'reconcile_shrink_guard' => 30,
        ]);

        for ($id = 1; $id <= 30; $id++) {
            $this->upsertTemplate($source, $id);
        }

        $result = app(OdooReconciler::class)->run($source, false);

        $this->assertFalse($result->success);
        $this->assertSame('reconcile_shrink_suspected', $result->errorCode);
    }

    #[Test]
    public function shrink_guard_without_restrictions_uses_full_local_active_count(): void
    {
        $this->bindCatalog([
            OdooProductReader::SCOPE_TEMPLATE => [],
            OdooProductReader::SCOPE_VARIANT => [],
        ]);

        $source = $this->odooSource(['intake_since' => 'all']);

        for ($id = 1; $id <= 25; $id++) {
            $this->upsertTemplate($source, $id);
        }

        $result = app(OdooReconciler::class)->run($source, false);

        $this->assertFalse($result->success);
        $this->assertSame('reconcile_shrink_suspected', $result->errorCode);
    }

    #[Test]
    public function prep_cleared_in_odoo_does_not_mark_template_missing(): void
    {
        $catalog = $this->prepCatalogSlice(1, 12);
        $this->bindCatalog($catalog);

        $source = $this->odooSource([
            'field_map' => ['prep_state' => 'bp_prep_state'],
            'read_scope' => ['only_with_prep_state' => true],
            'missing_threshold' => 3,
            'intake_since' => 'all',
        ]);

        app(OdooProductReader::class)->run($source, OdooProductReader::SCOPE_TEMPLATE, false);

        foreach ($catalog[OdooProductReader::SCOPE_TEMPLATE] as &$row) {
            if ($row['id'] === 4) {
                $row['bp_prep_state'] = false;
            }
        }
        unset($row);

        $transport = $this->bindCatalog($catalog);

        for ($i = 0; $i < 4; $i++) {
            app(OdooReconciler::class)->run($source, false);
        }

        $record = SourceRecord::withoutWorkspaceScope()
            ->where('data_source_id', $source->id)
            ->where('external_id', '4')
            ->firstOrFail();

        $this->assertSame(SourceRecordState::Active, $record->source_state);
        $this->assertSame(0, (int) $record->missing_streak);

        $this->assertTrue($this->transportHasExistenceProbe($transport));
    }

    #[Test]
    public function removed_from_odoo_catalog_becomes_missing_after_threshold(): void
    {
        $catalog = $this->prepCatalogSlice(1, 12);
        $this->bindCatalog($catalog);

        $source = $this->odooSource([
            'field_map' => ['prep_state' => 'bp_prep_state'],
            'read_scope' => ['only_with_prep_state' => true],
            'missing_threshold' => 2,
            'intake_since' => 'all',
        ]);

        app(OdooProductReader::class)->run($source, OdooProductReader::SCOPE_TEMPLATE, false);

        $catalog[OdooProductReader::SCOPE_TEMPLATE] = array_values(array_filter(
            $catalog[OdooProductReader::SCOPE_TEMPLATE],
            fn (array $row): bool => $row['id'] !== 4,
        ));
        $this->bindCatalog($catalog);

        for ($i = 0; $i < 3; $i++) {
            app(OdooReconciler::class)->run($source, false);
        }

        $record = SourceRecord::withoutWorkspaceScope()
            ->where('data_source_id', $source->id)
            ->where('external_id', '4')
            ->firstOrFail();

        $this->assertSame(SourceRecordState::Missing, $record->source_state);
        $this->assertGreaterThanOrEqual(2, (int) $record->missing_streak);
    }

    #[Test]
    public function unrestricted_scope_does_not_send_existence_probe_search_read(): void
    {
        $catalog = $this->prepCatalogSlice(1, 3);
        $transport = $this->bindCatalog($catalog);

        $source = $this->odooSource(['intake_since' => 'all']);

        $this->upsertTemplate($source, 1);

        app(OdooReconciler::class)->run($source, false);

        $this->assertFalse($this->transportHasExistenceProbe($transport));
    }

    #[Test]
    public function prep_cleared_on_parent_does_not_mark_variant_missing(): void
    {
        $catalog = $this->prepCatalogSlice(1, 12);
        foreach ($catalog[OdooProductReader::SCOPE_TEMPLATE] as &$templateRow) {
            $templateRow['product_variant_count'] = 2;
        }
        unset($templateRow);

        $this->bindCatalog($catalog);

        $source = $this->odooSource([
            'field_map' => ['prep_state' => 'bp_prep_state'],
            'read_scope' => ['only_with_prep_state' => true],
            'missing_threshold' => 3,
            'intake_since' => 'all',
        ]);

        app(OdooProductReader::class)->run($source, null, false);

        foreach ($catalog[OdooProductReader::SCOPE_TEMPLATE] as &$row) {
            if ($row['id'] === 4) {
                $row['bp_prep_state'] = false;
            }
        }
        unset($row);

        $this->bindCatalog($catalog);

        for ($i = 0; $i < 4; $i++) {
            app(OdooReconciler::class)->run($source, false);
        }

        $variant = SourceRecord::withoutWorkspaceScope()
            ->where('data_source_id', $source->id)
            ->where('external_model', OdooProductReader::SCOPE_VARIANT)
            ->where('external_id', '1004')
            ->firstOrFail();

        $this->assertSame(SourceRecordState::Active, $variant->source_state);
        $this->assertSame(0, (int) $variant->missing_streak);
    }

    private function transportHasExistenceProbe(KeysetPagingOdooTransport $transport): bool
    {
        foreach ($transport->recorded as $row) {
            $payload = json_decode($row['body'], true);

            if (! is_array($payload)) {
                continue;
            }

            $fields = $payload['fields'] ?? null;
            $domain = $payload['domain'] ?? null;

            if ($fields !== ['id'] || ! is_array($domain)) {
                continue;
            }

            foreach ($domain as $token) {
                if (! is_array($token) || count($token) !== 3) {
                    continue;
                }

                if ($token[0] === 'id' && $token[1] === 'in' && is_array($token[2]) && in_array(4, $token[2], true)) {
                    return true;
                }
            }
        }

        return false;
    }
}
