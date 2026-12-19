<?php

namespace Tests\Feature\Sources\Records;

use App\Enums\DataSourceType;
use App\Enums\SourceRecordOutcome;
use App\Enums\SourceRecordState;
use App\Models\DataSource;
use App\Models\SourceRecord;
use App\Services\Sources\Records\SourceRecordInput;
use App\Services\Sources\Records\SourceRecordReconciler;
use App\Services\Sources\Records\SourceRecordUpserter;
use Database\Seeders\WorkspaceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\InteractsWithWorkspaceRbac;
use Tests\TestCase;

class SourceRecordReconcilerTest extends TestCase
{
    use InteractsWithWorkspaceRbac;
    use RefreshDatabase;

    private SourceRecordUpserter $upserter;

    private SourceRecordReconciler $reconciler;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(WorkspaceSeeder::class);
        $this->upserter = app(SourceRecordUpserter::class);
        $this->reconciler = app(SourceRecordReconciler::class);
    }

    #[Test]
    public function incomplete_listing_does_not_increment_missing_streak(): void
    {
        $source = $this->source();

        $this->upserter->upsert($source, $this->input('product.template', 'seen-1', 'SKU-1'));
        $this->upserter->upsert($source, $this->input('product.template', 'unseen-9', 'SKU-9'));

        $this->reconciler->applyFullListing($source, 'product.template', ['seen-1'], listingComplete: false);

        $unseen = SourceRecord::withoutWorkspaceScope()->where('external_id', 'unseen-9')->firstOrFail();
        $this->assertSame(0, $unseen->missing_streak);
        $this->assertSame(SourceRecordState::Active, $unseen->source_state);
    }

    #[Test]
    public function missing_threshold_marks_records_missing_after_three_listings(): void
    {
        $source = $this->source();

        $this->upserter->upsert($source, $this->input('product.template', 'gone', 'SKU-GONE'));

        $this->reconciler->applyFullListing($source, 'product.template', [], listingComplete: true, missingThreshold: 3);
        $this->reconciler->applyFullListing($source, 'product.template', [], listingComplete: true, missingThreshold: 3);
        $this->reconciler->applyFullListing($source, 'product.template', [], listingComplete: true, missingThreshold: 3);

        $record = SourceRecord::withoutWorkspaceScope()->where('external_id', 'gone')->firstOrFail();

        $this->assertSame(3, $record->missing_streak);
        $this->assertSame(SourceRecordState::Missing, $record->source_state);
    }

    #[Test]
    public function missing_record_restored_after_it_reappears_in_source_feed(): void
    {
        $source = $this->source();

        $this->upserter->upsert($source, $this->input('product.template', 'back', 'SKU-BACK'));

        foreach (range(1, 3) as $_) {
            $this->reconciler->applyFullListing($source, 'product.template', [], listingComplete: true, missingThreshold: 3);
        }

        $before = SourceRecord::withoutWorkspaceScope()->where('external_id', 'back')->firstOrFail();
        $this->assertSame(SourceRecordState::Missing, $before->source_state);

        $result = $this->upserter->upsert($source, $this->input('product.template', 'back', 'SKU-BACK', active: true));

        $this->assertSame(SourceRecordOutcome::Restored, $result->outcome);
        $this->assertSame(SourceRecordState::Active, $result->record->source_state);
        $this->assertSame(0, $result->record->missing_streak);
    }

    #[Test]
    public function other_model_and_other_source_are_not_affected(): void
    {
        $sourceA = $this->source('source-a');
        $sourceB = $this->source('source-b');

        $this->upserter->upsert($sourceA, $this->input('product.template', 'tpl', 'SKU-T'));
        $this->upserter->upsert($sourceA, $this->input('product.product', 'var', 'SKU-V'));
        $this->upserter->upsert($sourceB, $this->input('product.template', 'tpl', 'SKU-TB'));

        $this->reconciler->applyFullListing($sourceA, 'product.template', [], listingComplete: true, missingThreshold: 1);

        $template = SourceRecord::withoutWorkspaceScope()->where('external_model', 'product.template')->where('data_source_id', $sourceA->id)->firstOrFail();
        $variant = SourceRecord::withoutWorkspaceScope()->where('external_model', 'product.product')->where('data_source_id', $sourceA->id)->firstOrFail();
        $otherSource = SourceRecord::withoutWorkspaceScope()->where('data_source_id', $sourceB->id)->firstOrFail();

        $this->assertSame(SourceRecordState::Missing, $template->source_state);
        $this->assertSame(SourceRecordState::Active, $variant->source_state);
        $this->assertSame(SourceRecordState::Active, $otherSource->source_state);
    }

    private function source(string $code = 'odoo-reconciler'): DataSource
    {
        $workspace = $this->defaultWorkspace();

        return DataSource::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'code' => $code.'-'.Str::lower(Str::random(4)),
            'type' => DataSourceType::Odoo,
            'name' => 'Odoo',
        ]);
    }

    private function input(string $model, string $externalId, string $sku, bool $active = true): SourceRecordInput
    {
        return SourceRecordInput::make(
            externalModel: $model,
            externalId: $externalId,
            externalUid: null,
            parentExternalId: null,
            sku: $sku,
            barcode: null,
            active: $active,
            updatedAt: null,
            significantFields: ['name' => 'Item'],
            snapshot: ['name' => 'Item'],
        );
    }
}
