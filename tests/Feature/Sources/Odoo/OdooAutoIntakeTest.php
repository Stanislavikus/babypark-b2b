<?php

namespace Tests\Feature\Sources\Odoo;

use App\Enums\SourceRecordState;
use App\Models\DataSource;
use App\Models\Product;
use App\Models\SourceRecord;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Sources\Odoo\OdooAutoIntakeService;
use App\Services\Sources\Odoo\OdooAutoIntakeSettings;
use App\Services\Sources\Odoo\OdooIntakeQueueService;
use App\Services\Sources\Odoo\OdooProductReader;
use App\Services\Sources\Records\SourceRecordInput;
use App\Services\Sources\Records\SourceRecordUpserter;
use App\Support\Workspace\WorkspacePermissions;
use Carbon\CarbonImmutable;
use Database\Seeders\WorkspacePermissionSeeder;
use Database\Seeders\WorkspaceRbacPermissionSeeder;
use Database\Seeders\WorkspaceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\InteractsWithWorkspaceRbac;
use Tests\Support\InteractsWithOdooTestFixtures;
use Tests\TestCase;

final class OdooAutoIntakeTest extends TestCase
{
    use InteractsWithOdooTestFixtures;
    use InteractsWithWorkspaceRbac;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(WorkspaceSeeder::class);
        $this->seed(WorkspacePermissionSeeder::class);
        $this->seed(WorkspaceRbacPermissionSeeder::class);
    }

    private function managerUser(Workspace $workspace): User
    {
        $membership = $this->makeWorkspaceMembership($workspace);
        $role = $this->createRoleWithPermissions(
            $workspace->id,
            'Odoo auto intake manager',
            [WorkspacePermissions::MANAGE_CONNECTOR_ACCOUNTS],
        );
        $this->assignRoleToMembership($membership, $role);

        return $membership->user;
    }

    private function queueTemplate(DataSource $source, string $externalId, array $snapshotExtra = []): SourceRecord
    {
        app(SourceRecordUpserter::class)->upsert($source, SourceRecordInput::make(
            externalModel: OdooProductReader::SCOPE_TEMPLATE,
            externalId: $externalId,
            externalUid: null,
            parentExternalId: null,
            sku: 'SKU-'.$externalId,
            barcode: null,
            active: true,
            updatedAt: CarbonImmutable::parse('2026-12-01 10:00:00'),
            significantFields: array_merge(['name' => 'T'.$externalId, 'variant_count' => 1], $snapshotExtra),
            snapshot: array_merge([
                'name' => 'T'.$externalId,
                'variant_count' => 1,
                'create_date' => '2026-12-01 09:00:00',
                'prep_state' => 'prep',
            ], $snapshotExtra),
        ));

        return SourceRecord::withoutWorkspaceScope()
            ->where('data_source_id', $source->id)
            ->where('external_id', $externalId)
            ->firstOrFail();
    }

    #[Test]
    public function disabled_auto_intake_creates_nothing(): void
    {
        $source = $this->odooSource([
            'auto_intake' => ['enabled' => false, 'max_per_run' => 50],
            'read_scope' => ['only_with_prep_state' => true],
            'field_map' => ['prep_state' => 'bp_prep_state'],
        ]);

        $this->queueTemplate($source, '100');

        $result = app(OdooAutoIntakeService::class)->runForSource($source);

        $this->assertFalse($result['ran']);
        $this->assertSame(0, $result['created']);
        $this->assertNull(Product::withoutWorkspaceScope()->where('data_source_id', $source->id)->first());
    }

    #[Test]
    public function enabled_auto_intake_respects_max_per_run_and_is_idempotent(): void
    {
        $source = $this->odooSource([
            'auto_intake' => ['enabled' => true, 'max_per_run' => 2],
            'read_scope' => ['only_with_prep_state' => true],
            'field_map' => ['prep_state' => 'bp_prep_state'],
        ]);

        $this->managerUser($source->workspace);

        for ($i = 1; $i <= 3; $i++) {
            $this->queueTemplate($source, (string) (900 + $i));
        }

        $service = app(OdooAutoIntakeService::class);
        $first = $service->runForSource($source->fresh());
        $second = $service->runForSource($source->fresh());

        $this->assertTrue($first['ran']);
        $this->assertSame(2, $first['created']);
        $this->assertSame(1, $second['created']);
        $this->assertSame(3, Product::withoutWorkspaceScope()->where('data_source_id', $source->id)->count());
    }

    #[Test]
    public function record_outside_read_scope_is_not_auto_created(): void
    {
        $source = $this->odooSource([
            'auto_intake' => ['enabled' => true, 'max_per_run' => 50],
            'read_scope' => ['odoo_ids' => [42]],
            'field_map' => ['prep_state' => 'bp_prep_state'],
        ]);

        $this->managerUser($source->workspace);

        $this->queueTemplate($source, '99', ['prep_state' => 'prep']);
        $inScope = $this->queueTemplate($source, '42', ['prep_state' => 'prep']);

        $result = app(OdooAutoIntakeService::class)->runForSource($source->fresh());

        $this->assertSame(1, $result['created']);
        $this->assertNotNull($inScope->fresh()->product_id);
        $this->assertNull(SourceRecord::withoutWorkspaceScope()->where('external_id', '99')->first()?->product_id);
    }

    #[Test]
    public function dry_run_does_not_create_cards(): void
    {
        $source = $this->odooSource([
            'auto_intake' => ['enabled' => true, 'max_per_run' => 50],
        ]);

        $this->managerUser($source->workspace);
        $this->queueTemplate($source, '501');

        $result = app(OdooAutoIntakeService::class)->runForSource($source, dryRun: true);

        $this->assertTrue($result['ran']);
        $this->assertSame(1, $result['created']);
        $this->assertNull(SourceRecord::withoutWorkspaceScope()->where('external_id', '501')->first()?->product_id);
    }

    #[Test]
    public function other_workspace_source_isolated_by_command_option(): void
    {
        $source = $this->odooSource(['auto_intake' => ['enabled' => true]]);
        $other = $this->odooSource(['auto_intake' => ['enabled' => true]]);

        $this->managerUser($source->workspace);
        $this->queueTemplate($source, '601');

        $this->artisan('sources:odoo-auto-intake', ['--source' => $other->id])->assertSuccessful();

        $this->assertNull(SourceRecord::withoutWorkspaceScope()->where('data_source_id', $source->id)->where('external_id', '601')->first()?->product_id);
    }

    #[Test]
    public function invalid_auto_intake_max_per_run_rejected_by_settings_parser(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        OdooAutoIntakeSettings::fromDataSourceSettings([
            'auto_intake' => ['enabled' => true, 'max_per_run' => 500],
        ]);
    }

    #[Test]
    public function single_record_failure_does_not_stop_batch(): void
    {
        $source = $this->odooSource([
            'auto_intake' => ['enabled' => true, 'max_per_run' => 10],
        ]);

        $this->managerUser($source->workspace);

        $good = $this->queueTemplate($source, '701');
        $bad = $this->queueTemplate($source, '702');
        $bad->forceFill(['conflict_code' => 'duplicate_sku'])->save();

        $result = app(OdooAutoIntakeService::class)->runForSource($source->fresh());

        $this->assertSame(1, $result['created']);
        $this->assertNotNull($good->fresh()->product_id);
        $this->assertNull($bad->fresh()->product_id);
    }

    #[Test]
    public function auto_intake_requires_manage_permission_actor(): void
    {
        $source = $this->odooSource(['auto_intake' => ['enabled' => true]]);
        $this->queueTemplate($source, '801');

        $result = app(OdooAutoIntakeService::class)->runForSource($source);

        $this->assertFalse($result['ran']);
        $this->assertNotEmpty($result['errors']);
    }

    #[Test]
    public function uncreatable_records_do_not_starve_later_products(): void
    {
        $source = $this->odooSource([
            'auto_intake' => ['enabled' => true, 'max_per_run' => 2],
        ]);

        $this->managerUser($source->workspace);

        $records = [
            $this->queueTemplate($source, '1001'),
            $this->queueTemplate($source, '1002'),
            $this->queueTemplate($source, '1003'),
            $this->queueTemplate($source, '1004'),
            $this->queueTemplate($source, '1005'),
        ];
        usort($records, static fn (SourceRecord $a, SourceRecord $b): int => strcmp((string) $a->id, (string) $b->id));

        $records[0]->forceFill(['source_state' => SourceRecordState::Archived])->save();
        $records[1]->forceFill(['source_state' => SourceRecordState::Archived])->save();

        // Families whose variants have not been read yet.
        foreach ([$records[2], $records[3]] as $family) {
            $family->forceFill(['source_snapshot' => [...$family->source_snapshot, 'variant_count' => 3]])->save();
        }

        $result = app(OdooAutoIntakeService::class)->runForSource($source->fresh());

        $this->assertSame(1, $result['created']);
        $this->assertSame(2, $result['skipped']);
        $this->assertNotNull($records[4]->fresh()->product_id);
    }

    #[Test]
    public function run_limit_above_the_bulk_limit_is_split_into_batches(): void
    {
        $source = $this->odooSource([
            'auto_intake' => ['enabled' => true, 'max_per_run' => 200],
        ]);

        $this->managerUser($source->workspace);

        for ($i = 1; $i <= OdooIntakeQueueService::BULK_LIMIT + 1; $i++) {
            $this->queueTemplate($source, (string) (2000 + $i));
        }

        $result = app(OdooAutoIntakeService::class)->runForSource($source->fresh());

        $this->assertSame(OdooIntakeQueueService::BULK_LIMIT + 1, $result['created']);
        $this->assertSame([], $result['errors']);
    }
}
