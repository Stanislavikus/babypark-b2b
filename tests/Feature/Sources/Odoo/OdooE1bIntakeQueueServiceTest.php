<?php

namespace Tests\Feature\Sources\Odoo;

use App\Enums\SourceRecordIntakeState;
use App\Models\Product;
use App\Models\SourceRecord;
use App\Services\Sources\Odoo\Exceptions\OdooIntakeAlreadyProcessedException;
use App\Services\Sources\Odoo\OdooIntakeQueueService;
use App\Services\Sources\Odoo\OdooProductReader;
use App\Services\Sources\Records\SourceRecordInput;
use App\Services\Sources\Records\SourceRecordUpserter;
use Carbon\CarbonImmutable;
use Database\Seeders\WorkspaceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\InteractsWithOdooTestFixtures;
use Tests\TestCase;

final class OdooE1bIntakeQueueServiceTest extends TestCase
{
    use InteractsWithOdooTestFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(WorkspaceSeeder::class);
    }

    #[Test]
    public function create_and_dismiss_and_restore_single_template(): void
    {
        $source = $this->odooSource();
        $workspace = $source->workspace;
        $upserter = app(SourceRecordUpserter::class);
        $upserter->upsert($source, SourceRecordInput::make(
            externalModel: OdooProductReader::SCOPE_TEMPLATE,
            externalId: '800',
            externalUid: null,
            parentExternalId: null,
            sku: 'SKU-800',
            barcode: '5900000008000',
            active: true,
            updatedAt: CarbonImmutable::parse('2026-12-01 10:00:00'),
            significantFields: ['name' => 'Single', 'variant_count' => 1],
            snapshot: ['name' => 'Single', 'variant_count' => 1, 'create_date' => '2026-12-01 09:00:00'],
        ));

        $record = SourceRecord::withoutWorkspaceScope()->where('external_id', '800')->firstOrFail();
        $service = app(OdooIntakeQueueService::class);

        $product = $service->createCard($workspace, $source, $record, ['name' => 'Single platform']);
        $this->assertInstanceOf(Product::class, $product);
        $this->assertSame((string) $source->id, (string) $product->data_source_id);

        $record = SourceRecord::withoutWorkspaceScope()->where('external_id', '800')->firstOrFail();
        $this->expectException(OdooIntakeAlreadyProcessedException::class);
        $service->createCard($workspace, $source, $record, ['name' => 'Again']);
    }

    #[Test]
    public function dismiss_moves_record_to_dismissed_state(): void
    {
        $source = $this->odooSource();
        $upserter = app(SourceRecordUpserter::class);
        $upserter->upsert($source, SourceRecordInput::make(
            externalModel: OdooProductReader::SCOPE_TEMPLATE,
            externalId: '801',
            externalUid: null,
            parentExternalId: null,
            sku: 'SKU-801',
            barcode: null,
            active: true,
            updatedAt: CarbonImmutable::parse('2026-12-01 10:00:00'),
            significantFields: ['name' => 'Dismiss me', 'variant_count' => 1],
            snapshot: ['name' => 'Dismiss me', 'variant_count' => 1, 'create_date' => '2026-12-01 09:00:00'],
        ));

        $record = SourceRecord::withoutWorkspaceScope()->where('external_id', '801')->firstOrFail();
        app(OdooIntakeQueueService::class)->dismiss($record, 'noise');
        $fresh = $record->fresh();
        $this->assertSame(SourceRecordIntakeState::Dismissed, $fresh->intake_state);
        app(OdooIntakeQueueService::class)->restoreToQueue($fresh);
        $this->assertSame(SourceRecordIntakeState::Queued, $record->fresh()->intake_state);
    }
}
