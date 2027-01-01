<?php

namespace Tests\Feature\Sources\Odoo;

use App\Enums\SourceRecordIntakeState;
use App\Models\AdobeProductAttributeSet;
use App\Models\Category;
use App\Models\ConnectorAccount;
use App\Models\ConnectorCategoryMapping;
use App\Models\ConnectorSchemaSource;
use App\Models\Product;
use App\Models\ProductType;
use App\Models\SourceRecord;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Sources\Odoo\Exceptions\OdooIntakeAlreadyProcessedException;
use App\Services\Sources\Odoo\OdooIntakeQueueService;
use App\Services\Sources\Odoo\OdooProductReader;
use App\Services\Sources\Records\SourceRecordInput;
use App\Services\Sources\Records\SourceRecordUpserter;
use App\Support\Workspace\WorkspacePermissions;
use Carbon\CarbonImmutable;
use Database\Seeders\ConnectorFoundationSeeder;
use Database\Seeders\WorkspacePermissionSeeder;
use Database\Seeders\WorkspaceRbacPermissionSeeder;
use Database\Seeders\WorkspaceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\InteractsWithWorkspaceRbac;
use Tests\Support\InteractsWithOdooTestFixtures;
use Tests\TestCase;

final class OdooE1bIntakeQueueServiceTest extends TestCase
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
            'Odoo intake manager',
            [WorkspacePermissions::MANAGE_CONNECTOR_ACCOUNTS],
        );
        $this->assignRoleToMembership($membership, $role);

        return $membership->user;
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
        $user = $this->managerUser($workspace);

        $product = $service->createCard($user, $workspace, $source, $record, ['name' => 'Single platform']);
        $this->assertInstanceOf(Product::class, $product);
        $this->assertSame((string) $source->id, (string) $product->data_source_id);

        $record = SourceRecord::withoutWorkspaceScope()->where('external_id', '800')->firstOrFail();
        $this->expectException(OdooIntakeAlreadyProcessedException::class);
        $service->createCard($user, $workspace, $source, $record, ['name' => 'Again']);
    }

    #[Test]
    public function a_card_from_odoo_gets_the_type_of_the_chosen_category(): void
    {
        $source = $this->odooSource();
        $workspace = $source->workspace;
        app(SourceRecordUpserter::class)->upsert($source, SourceRecordInput::make(
            externalModel: OdooProductReader::SCOPE_TEMPLATE,
            externalId: '810',
            externalUid: null,
            parentExternalId: null,
            sku: 'SKU-810',
            barcode: null,
            active: true,
            updatedAt: CarbonImmutable::parse('2026-12-01 10:00:00'),
            significantFields: ['name' => 'Single', 'variant_count' => 1],
            snapshot: ['name' => 'Single', 'variant_count' => 1, 'create_date' => '2026-12-01 09:00:00'],
        ));
        $account = ConnectorAccount::withoutWorkspaceScope()->where('workspace_id', $workspace->id)->firstOrFail();
        $type = ProductType::withoutWorkspaceScope()->create(['workspace_id' => $workspace->id, 'code' => 'sofas', 'localized_labels' => ['uk' => 'Дивани'],
            'status' => 'active', 'is_default' => false, 'structure_revision' => 1]);
        $this->seed(ConnectorFoundationSeeder::class);
        $schema = ConnectorSchemaSource::query()->firstOrFail();
        $set = AdobeProductAttributeSet::withoutWorkspaceScope()->create(['workspace_id' => $workspace->id, 'connector_account_id' => $account->id,
            'connector_schema_source_id' => $schema->id, 'provider_attribute_set_id' => 10, 'name' => 'Дивани', 'product_type_id' => $type->id,
            'first_seen_at' => now(), 'last_seen_at' => now()]);
        $category = Category::withoutWorkspaceScope()->create(['workspace_id' => $workspace->id, 'name' => 'Дивани', 'slug' => 'sofas', 'is_active' => true]);
        ConnectorCategoryMapping::withoutWorkspaceScope()->create(['workspace_id' => $workspace->id, 'connector_account_id' => $account->id,
            'category_id' => $category->id, 'external_category_id' => '44', 'adobe_product_attribute_set_id' => $set->id]);

        $product = app(OdooIntakeQueueService::class)->createCard($this->managerUser($workspace), $workspace, $source,
            SourceRecord::withoutWorkspaceScope()->where('external_id', '810')->firstOrFail(), ['name' => 'Диван', 'category_id' => (string) $category->id]);

        $this->assertSame([(string) $type->id, 'category'], [(string) $product->fresh()->product_type_id, $product->fresh()->product_type_source]);
    }

    #[Test]
    public function dismiss_moves_record_to_dismissed_state(): void
    {
        $source = $this->odooSource();
        $workspace = $source->workspace;
        $user = $this->managerUser($workspace);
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
        $queue = app(OdooIntakeQueueService::class);
        $queue->dismiss($user, $workspace, $source, $record, 'noise');
        $fresh = $record->fresh();
        $this->assertSame(SourceRecordIntakeState::Dismissed, $fresh->intake_state);
        $queue->restoreToQueue($user, $workspace, $source, $fresh);
        $this->assertSame(SourceRecordIntakeState::Queued, $record->fresh()->intake_state);
    }
}
