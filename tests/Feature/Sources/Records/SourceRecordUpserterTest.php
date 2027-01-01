<?php

namespace Tests\Feature\Sources\Records;

use App\Enums\DataSourceType;
use App\Enums\SourceRecordOutcome;
use App\Enums\SourceRecordState;
use App\Models\DataSource;
use App\Models\Product;
use App\Models\SourceRecord;
use App\Models\Workspace;
use App\Services\ProductStructure\BasicProductStructureReconciler;
use App\Services\ProductStructure\ProductStructureIdentity;
use App\Services\Sources\Records\SourceRecordInput;
use App\Services\Sources\Records\SourceRecordReconciler;
use App\Services\Sources\Records\SourceRecordUpserter;
use Database\Seeders\WorkspaceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\InteractsWithWorkspaceRbac;
use Tests\TestCase;

class SourceRecordUpserterTest extends TestCase
{
    use InteractsWithWorkspaceRbac;
    use RefreshDatabase;

    private SourceRecordUpserter $upserter;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(WorkspaceSeeder::class);
        app(BasicProductStructureReconciler::class)->ensureWorkspace($this->defaultWorkspace()->id);
        $this->upserter = app(SourceRecordUpserter::class);
    }

    #[Test]
    public function upsert_creates_record_with_created_outcome(): void
    {
        $source = $this->odooSource();

        $result = $this->upserter->upsert($source, $this->input('product.template', '10', sku: 'SKU-10'));

        $this->assertSame(SourceRecordOutcome::Created, $result->outcome);
        $this->assertSame('SKU-10', $result->record->sku);
        $this->assertNotNull($result->record->first_seen_at);
    }

    #[Test]
    public function identical_input_twice_yields_unchanged_and_stable_snapshot(): void
    {
        $source = $this->odooSource();
        $input = $this->input('product.template', '11', significant: ['name' => 'Stable'], sku: 'SKU-11');

        $first = $this->upserter->upsert($source, $input);
        $second = $this->upserter->upsert($source, $input);

        $this->assertSame(SourceRecordOutcome::Created, $first->outcome);
        $this->assertSame(SourceRecordOutcome::Unchanged, $second->outcome);
        $this->assertSame($first->record->source_hash, $second->record->source_hash);
    }

    #[Test]
    public function changed_significant_fields_yield_changed_outcome(): void
    {
        $source = $this->odooSource();

        $this->upserter->upsert($source, $this->input('product.template', '12', significant: ['name' => 'Old'], sku: 'SKU-12'));
        $result = $this->upserter->upsert($source, $this->input('product.template', '12', significant: ['name' => 'New'], sku: 'SKU-12'));

        $this->assertSame(SourceRecordOutcome::Changed, $result->outcome);
        $this->assertSame('New', $result->record->source_snapshot['name']);
    }

    #[Test]
    public function archive_and_restore_transitions(): void
    {
        $source = $this->odooSource();

        $this->upserter->upsert($source, $this->input('product.template', '13', sku: 'SKU-13', active: true));
        $archived = $this->upserter->upsert($source, $this->input('product.template', '13', sku: 'SKU-13', active: false));
        $restored = $this->upserter->upsert($source, $this->input('product.template', '13', sku: 'SKU-13', active: true));

        $this->assertSame(SourceRecordOutcome::Archived, $archived->outcome);
        $this->assertSame(SourceRecordState::Archived, $archived->record->source_state);
        $this->assertSame(SourceRecordOutcome::Restored, $restored->outcome);
        $this->assertSame(SourceRecordState::Active, $restored->record->source_state);
    }

    #[Test]
    public function missing_record_restored_on_active_upsert(): void
    {
        $source = $this->odooSource();
        $created = $this->upserter->upsert($source, $this->input('product.template', '14', sku: 'SKU-14'));

        SourceRecord::withoutWorkspaceScope()
            ->whereKey($created->record->id)
            ->update([
                'source_state' => SourceRecordState::Missing->value,
                'missing_streak' => 3,
            ]);

        $restored = $this->upserter->upsert($source, $this->input('product.template', '14', sku: 'SKU-14', active: true));

        $this->assertSame(SourceRecordOutcome::Restored, $restored->outcome);
        $this->assertSame(0, $restored->record->missing_streak);
        $this->assertSame(SourceRecordState::Active, $restored->record->source_state);
    }

    #[Test]
    public function upsert_does_not_mutate_linked_platform_product_fields(): void
    {
        $workspace = $this->defaultWorkspace();
        $source = $this->odooSource($workspace);
        $product = Product::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'product_type_id' => ProductStructureIdentity::basicProductTypeId($workspace->id),
            'onec_guid' => (string) Str::uuid(),
            'sku' => 'PLATFORM-SKU',
            'name' => 'Platform title',
            'data_source_id' => $source->id,
        ]);

        $record = SourceRecord::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'data_source_id' => $source->id,
            'external_model' => 'product.template',
            'external_id' => '900',
            'product_id' => $product->id,
            'sku' => 'PLATFORM-SKU',
            'source_state' => SourceRecordState::Active,
            'source_hash' => 'old',
            'source_snapshot' => ['name' => 'Old snapshot'],
            'first_seen_at' => now(),
            'last_seen_at' => now(),
        ]);

        $this->upserter->upsert($source, $this->input(
            'product.template',
            '900',
            significant: ['name' => 'Source title'],
            sku: 'PLATFORM-SKU',
            snapshot: ['name' => 'Source title'],
        ));

        $fresh = $product->fresh();

        $this->assertSame('Platform title', $fresh->name);
        $this->assertSame('PLATFORM-SKU', $fresh->sku);
        $this->assertTrue(SourceRecord::withoutWorkspaceScope()->whereKey($record->id)->exists());
    }

    #[Test]
    public function missing_record_archived_when_inactive_upsert_returns(): void
    {
        $source = $this->odooSource();
        $reconciler = app(SourceRecordReconciler::class);

        $this->upserter->upsert($source, $this->input('product.template', '16-miss', sku: 'SKU-16'));

        foreach (range(1, 3) as $_) {
            $reconciler->applyFullListing($source, 'product.template', [], listingComplete: true, missingThreshold: 3);
        }

        $missing = SourceRecord::withoutWorkspaceScope()->where('external_id', '16-miss')->firstOrFail();
        $this->assertSame(SourceRecordState::Missing, $missing->source_state);

        $result = $this->upserter->upsert($source, $this->input('product.template', '16-miss', sku: 'SKU-16', active: false));

        $this->assertSame(SourceRecordOutcome::Archived, $result->outcome);
        $this->assertSame(SourceRecordState::Archived, $result->record->source_state);
        $this->assertSame(0, $result->record->missing_streak);
    }

    #[Test]
    public function standard_price_is_stripped_from_snapshot(): void
    {
        $source = $this->odooSource();
        $result = $this->upserter->upsert($source, SourceRecordInput::make(
            externalModel: 'product.template',
            externalId: '15',
            externalUid: null,
            parentExternalId: null,
            sku: 'SKU-15',
            barcode: null,
            active: true,
            updatedAt: null,
            significantFields: ['name' => 'Item', 'standard_price' => 99],
            snapshot: ['name' => 'Item', 'standard_price' => 99],
        ));

        $this->assertArrayNotHasKey('standard_price', $result->record->source_snapshot);
    }

    #[Test]
    public function records_are_isolated_by_workspace(): void
    {
        $workspaceA = $this->defaultWorkspace();
        $workspaceBId = (string) Str::uuid();
        DB::table('workspaces')->insert([
            'id' => $workspaceBId,
            'name' => 'Other WS',
            'is_default' => false,
            'default_vat_rate' => 20,
            'default_price_display_mode' => 'tax_inclusive_primary',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $sourceA = $this->odooSource($workspaceA, 'odoo-a');
        $sourceB = $this->odooSourceForWorkspaceId($workspaceBId, 'odoo-b');

        $this->upserter->upsert($sourceA, $this->input('product.template', 'shared-id', sku: 'A-1'));
        $this->upserter->upsert($sourceB, $this->input('product.template', 'shared-id', sku: 'B-1'));

        $this->assertSame(1, SourceRecord::withoutWorkspaceScope()->where('workspace_id', $workspaceA->id)->count());
        $this->assertSame(1, SourceRecord::withoutWorkspaceScope()->where('workspace_id', $workspaceBId)->count());
    }

    private function odooSource(?Workspace $workspace = null, string $code = 'odoo-test'): DataSource
    {
        $workspace ??= $this->defaultWorkspace();

        return $this->odooSourceForWorkspaceId((string) $workspace->id, $code);
    }

    private function odooSourceForWorkspaceId(string $workspaceId, string $code): DataSource
    {
        return DataSource::withoutWorkspaceScope()->create([
            'workspace_id' => $workspaceId,
            'code' => $code,
            'type' => DataSourceType::Odoo,
            'name' => 'Odoo test',
        ]);
    }

    /**
     * @param  array<string, mixed>  $significant
     * @param  array<string, mixed>  $snapshot
     */
    private function input(
        string $model,
        string $externalId,
        array $significant = ['name' => 'Item'],
        array $snapshot = [],
        ?string $sku = null,
        bool $active = true,
    ): SourceRecordInput {
        $snapshot = $snapshot === [] ? $significant : $snapshot;

        return SourceRecordInput::make(
            externalModel: $model,
            externalId: $externalId,
            externalUid: null,
            parentExternalId: null,
            sku: $sku,
            barcode: null,
            active: $active,
            updatedAt: Carbon::parse('2026-12-18 10:00:00'),
            significantFields: $significant,
            snapshot: $snapshot,
        );
    }
}
