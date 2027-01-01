<?php

namespace Tests\Feature\Sources\Records;

use App\Enums\DataSourceType;
use App\Enums\SourceRecordState;
use App\Models\DataSource;
use App\Models\Product;
use App\Models\SourceRecord;
use App\Models\Workspace;
use App\Services\ProductStructure\BasicProductStructureReconciler;
use App\Services\ProductStructure\ProductStructureIdentity;
use App\Services\Sources\Records\SourceRecordConflictDetector;
use App\Services\Sources\Records\SourceRecordInput;
use App\Services\Sources\Records\SourceRecordUpserter;
use Database\Seeders\WorkspaceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\InteractsWithWorkspaceRbac;
use Tests\TestCase;

class SourceRecordConflictDetectorTest extends TestCase
{
    use InteractsWithWorkspaceRbac;
    use RefreshDatabase;

    private SourceRecordUpserter $upserter;

    private SourceRecordConflictDetector $detector;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(WorkspaceSeeder::class);
        app(BasicProductStructureReconciler::class)->ensureWorkspace($this->defaultWorkspace()->id);
        $this->upserter = app(SourceRecordUpserter::class);
        $this->detector = app(SourceRecordConflictDetector::class);
    }

    #[Test]
    public function sku_missing_conflict_is_detected_and_cleared(): void
    {
        $source = $this->source();
        $result = $this->upserter->upsert($source, $this->input('product.template', '1', sku: null));

        $this->assertSame('sku_missing', $result->record->conflict_code);

        $cleared = $this->upserter->upsert($source, $this->input('product.template', '1', sku: 'UNIQUE-1'));

        $this->assertNull($cleared->record->conflict_code);
    }

    #[Test]
    public function sku_duplicate_marks_both_active_records(): void
    {
        $source = $this->source();

        $first = $this->upserter->upsert($source, $this->input('product.template', '2', sku: 'DUP-SKU'));
        $second = $this->upserter->upsert($source, $this->input('product.template', '3', sku: 'DUP-SKU'));

        $this->assertSame('sku_duplicate', $first->record->fresh()->conflict_code);
        $this->assertSame('sku_duplicate', $second->record->conflict_code);
    }

    #[Test]
    public function ean_duplicate_marks_both_records_when_sku_unique(): void
    {
        $source = $this->source();

        $first = $this->upserter->upsert($source, $this->input('product.template', '4', sku: 'SKU-4', barcode: '590123'));
        $second = $this->upserter->upsert($source, $this->input('product.template', '5', sku: 'SKU-5', barcode: '590123'));

        $this->assertSame('ean_duplicate', $first->record->fresh()->conflict_code);
        $this->assertSame('ean_duplicate', $second->record->conflict_code);
    }

    #[Test]
    public function sku_exists_in_platform_when_unlinked_product_matches_case_insensitive(): void
    {
        $workspace = $this->defaultWorkspace();
        $source = $this->source($workspace);

        Product::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'product_type_id' => ProductStructureIdentity::basicProductTypeId($workspace->id),
            'onec_guid' => (string) Str::uuid(),
            'sku' => 'PlAtFoRm-77',
            'name' => 'Existing',
        ]);

        $result = $this->upserter->upsert($source, $this->input('product.template', '6', sku: 'platform-77'));

        $this->assertSame('sku_exists_in_platform', $result->record->conflict_code);
    }

    #[Test]
    public function linked_platform_subject_does_not_trigger_sku_exists_conflict(): void
    {
        $workspace = $this->defaultWorkspace();
        $source = $this->source($workspace);

        $product = Product::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'product_type_id' => ProductStructureIdentity::basicProductTypeId($workspace->id),
            'onec_guid' => (string) Str::uuid(),
            'sku' => 'LINKED-88',
            'name' => 'Linked',
        ]);

        SourceRecord::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'data_source_id' => $source->id,
            'external_model' => 'product.template',
            'external_id' => '88',
            'product_id' => $product->id,
            'sku' => 'LINKED-88',
            'source_state' => SourceRecordState::Active,
            'first_seen_at' => now(),
            'last_seen_at' => now(),
        ]);

        $this->detector->applyToRecord(SourceRecord::withoutWorkspaceScope()->where('external_id', '88')->firstOrFail());

        $this->assertNull(SourceRecord::withoutWorkspaceScope()->where('external_id', '88')->value('conflict_code'));
    }

    #[Test]
    public function peer_sku_duplicate_cleared_when_other_record_changes_sku(): void
    {
        $source = $this->source();

        $first = $this->upserter->upsert($source, $this->input('product.template', 'dup-a', sku: 'SHARED-DUP'));
        $second = $this->upserter->upsert($source, $this->input('product.template', 'dup-b', sku: 'SHARED-DUP'));

        $this->assertSame('sku_duplicate', $first->record->fresh()->conflict_code);
        $this->assertSame('sku_duplicate', $second->record->conflict_code);

        $this->upserter->upsert($source, $this->input('product.template', 'dup-a', sku: 'UNIQUE-A'));

        $this->assertNull($second->record->fresh()->conflict_code);
    }

    #[Test]
    public function peer_ean_duplicate_cleared_when_other_record_changes_barcode(): void
    {
        $source = $this->source();

        $first = $this->upserter->upsert($source, $this->input('product.template', 'ean-a', sku: 'SKU-EAN-A', barcode: 'SHARED-EAN'));
        $second = $this->upserter->upsert($source, $this->input('product.template', 'ean-b', sku: 'SKU-EAN-B', barcode: 'SHARED-EAN'));

        $this->assertSame('ean_duplicate', $first->record->fresh()->conflict_code);
        $this->assertSame('ean_duplicate', $second->record->fresh()->conflict_code);

        $this->upserter->upsert($source, $this->input('product.template', 'ean-a', sku: 'SKU-EAN-A', barcode: 'UNIQUE-EAN'));

        $this->assertNull($second->record->fresh()->conflict_code);
    }

    #[Test]
    public function peer_sku_duplicate_cleared_when_other_record_archived(): void
    {
        $source = $this->source();

        $first = $this->upserter->upsert($source, $this->input('product.template', 'arch-a', sku: 'SHARED-ARCH'));
        $second = $this->upserter->upsert($source, $this->input('product.template', 'arch-b', sku: 'SHARED-ARCH'));

        $this->assertSame('sku_duplicate', $second->record->fresh()->conflict_code);

        $this->upserter->upsert($source, SourceRecordInput::make(
            externalModel: 'product.template',
            externalId: 'arch-a',
            externalUid: null,
            parentExternalId: null,
            sku: 'SHARED-ARCH',
            barcode: null,
            active: false,
            updatedAt: null,
            significantFields: ['name' => 'Item'],
            snapshot: ['name' => 'Item'],
        ));

        $this->assertNull($second->record->fresh()->conflict_code);
    }

    #[Test]
    public function conflict_priority_prefers_sku_missing_over_duplicates(): void
    {
        $source = $this->source();

        $record = SourceRecord::withoutWorkspaceScope()->create([
            'workspace_id' => $source->workspace_id,
            'data_source_id' => $source->id,
            'external_model' => 'product.template',
            'external_id' => 'prio',
            'sku' => null,
            'barcode' => 'dup-ean',
            'source_state' => SourceRecordState::Active,
            'first_seen_at' => now(),
            'last_seen_at' => now(),
        ]);

        SourceRecord::withoutWorkspaceScope()->create([
            'workspace_id' => $source->workspace_id,
            'data_source_id' => $source->id,
            'external_model' => 'product.template',
            'external_id' => 'prio-peer',
            'sku' => null,
            'barcode' => 'dup-ean',
            'source_state' => SourceRecordState::Active,
            'first_seen_at' => now(),
            'last_seen_at' => now(),
        ]);

        $this->detector->applyToRecord($record->fresh());

        $this->assertSame('sku_missing', $record->fresh()->conflict_code);
    }

    #[Test]
    public function family_header_with_variant_count_gt_one_skips_sku_conflicts(): void
    {
        $source = $this->source();

        $header = $this->upserter->upsert($source, SourceRecordInput::make(
            externalModel: 'product.template',
            externalId: 'family-1',
            externalUid: null,
            parentExternalId: null,
            sku: null,
            barcode: null,
            active: true,
            updatedAt: null,
            significantFields: ['name' => 'Family', 'variant_count' => 3],
            snapshot: ['name' => 'Family', 'variant_count' => 3],
        ));

        $this->assertNull($header->record->conflict_code);

        $variantA = $this->upserter->upsert($source, $this->input('product.product', 'v-a', sku: 'SKU-A'));
        $variantB = $this->upserter->upsert($source, $this->input('product.product', 'v-b', sku: 'SKU-B'));
        $variantC = $this->upserter->upsert($source, $this->input('product.product', 'v-c', sku: 'SKU-C'));

        $this->assertNull($variantA->record->conflict_code);
        $this->assertNull($variantB->record->conflict_code);
        $this->assertNull($variantC->record->conflict_code);

        $dup = $this->upserter->upsert($source, $this->input('product.product', 'v-dup', sku: 'SKU-A'));
        $this->assertSame('sku_duplicate', $dup->record->conflict_code);
    }

    private function source(?Workspace $workspace = null): DataSource
    {
        $workspace ??= $this->defaultWorkspace();

        return DataSource::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'code' => 'odoo-conflict-'.Str::lower(Str::random(4)),
            'type' => DataSourceType::Odoo,
            'name' => 'Odoo',
        ]);
    }

    private function input(
        string $model,
        string $externalId,
        ?string $sku,
        ?string $barcode = null,
    ): SourceRecordInput {
        return SourceRecordInput::make(
            externalModel: $model,
            externalId: $externalId,
            externalUid: null,
            parentExternalId: null,
            sku: $sku,
            barcode: $barcode,
            active: true,
            updatedAt: null,
            significantFields: ['name' => 'Item'],
            snapshot: ['name' => 'Item'],
        );
    }
}
