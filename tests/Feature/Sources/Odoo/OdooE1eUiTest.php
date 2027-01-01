<?php

namespace Tests\Feature\Sources\Odoo;

use App\Enums\SourceRecordIntakeState;
use App\Filament\Pages\Sources\OdooNewProductsQueue;
use App\Filament\Resources\ProductResource;
use App\Models\PriceList;
use App\Models\Product;
use App\Models\SourceRecord;
use App\Models\SourceSyncCursor;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Sources\Odoo\OdooIntakeQueueQuery;
use App\Services\Sources\Odoo\OdooProductReader;
use App\Services\Sources\Odoo\OdooSourceHealth;
use App\Services\Sources\Records\SourceRecordInput;
use App\Services\Sources\Records\SourceRecordUpserter;
use App\Support\Workspace\WorkspacePermissions;
use Carbon\CarbonImmutable;
use Database\Seeders\WorkspacePermissionSeeder;
use Database\Seeders\WorkspaceRbacPermissionSeeder;
use Database\Seeders\WorkspaceSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\CreatesPricingFixtures;
use Tests\Concerns\InteractsWithWorkspaceRbac;
use Tests\Support\InteractsWithOdooTestFixtures;
use Tests\TestCase;

final class OdooE1eUiTest extends TestCase
{
    use CreatesPricingFixtures;
    use InteractsWithOdooTestFixtures;
    use InteractsWithWorkspaceRbac {
        CreatesPricingFixtures::defaultWorkspace insteadof InteractsWithWorkspaceRbac;
    }
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(WorkspaceSeeder::class);
        $this->seed(WorkspacePermissionSeeder::class);
        $this->seed(WorkspaceRbacPermissionSeeder::class);
    }

    private function manager(Workspace $workspace): User
    {
        $membership = $this->makeWorkspaceMembership($workspace);
        $role = $this->createRoleWithPermissions(
            $workspace->id,
            'Odoo UI manager',
            [
                WorkspacePermissions::MANAGE_CONNECTOR_ACCOUNTS,
                WorkspacePermissions::VIEW_CONNECTOR_ACCOUNTS,
                WorkspacePermissions::MANAGE_PRODUCTS,
            ],
        );
        $this->assignRoleToMembership($membership, $role);

        return $membership->user;
    }

    #[Test]
    public function product_infolist_primary_section_label_depends_on_source(): void
    {
        $workspace = $this->defaultWorkspace();
        $odooSource = $this->odooSource();

        $odooProduct = Product::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'name' => 'From Odoo',
            'sku' => 'ODOO-LABEL',
            'is_active' => true,
            'data_source_id' => $odooSource->id,
        ]);

        $neutral = Product::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'name' => 'Manual',
            'sku' => 'NEUTRAL',
            'is_active' => true,
        ]);

        $this->assertSame(__('products.sections.primary_odoo'), ProductResource::primaryIdentitySectionLabel($odooProduct));
        $this->assertSame(__('products.sections.primary'), ProductResource::primaryIdentitySectionLabel($neutral));
    }

    #[Test]
    public function bulk_create_refreshes_queued_counter_immediately(): void
    {
        $source = $this->odooSource();
        $workspace = $source->workspace;
        $manager = $this->manager($workspace);
        PriceList::withoutWorkspaceScope()
            ->where('workspace_id', $workspace->id)
            ->where('is_default', true)
            ->update(['is_default' => false]);
        $this->createPriceList($workspace, isDefault: true);
        Filament::setCurrentPanel('admin');
        $this->actingAs($manager);

        app(SourceRecordUpserter::class)->upsert($source, SourceRecordInput::make(
            externalModel: OdooProductReader::SCOPE_TEMPLATE,
            externalId: 'ui-bulk',
            externalUid: null,
            parentExternalId: null,
            sku: 'UI-BULK',
            barcode: null,
            active: true,
            updatedAt: CarbonImmutable::parse('2026-12-01 10:00:00'),
            significantFields: ['name' => 'Bulk UI', 'variant_count' => 1, 'list_price' => 12],
            snapshot: ['name' => 'Bulk UI', 'variant_count' => 1, 'list_price' => 12, 'create_date' => '2026-12-01 09:00:00'],
        ));

        $record = SourceRecord::withoutWorkspaceScope()->where('external_id', 'ui-bulk')->firstOrFail();
        $afterAdd = app(OdooSourceHealth::class)->queuedUnlinkedCount($source);

        Livewire::test(OdooNewProductsQueue::class)
            ->callTableBulkAction('bulk_create', [$record])
            ->assertSet('healthView.queued', $afterAdd - 1);
    }

    #[Test]
    public function baseline_category_column_shows_dash_when_empty(): void
    {
        $source = $this->odooSource();
        $manager = $this->manager($source->workspace);
        Filament::setCurrentPanel('admin');
        $this->actingAs($manager);

        app(SourceRecordUpserter::class)->upsert($source, SourceRecordInput::make(
            externalModel: OdooProductReader::SCOPE_TEMPLATE,
            externalId: 'ui-cat',
            externalUid: null,
            parentExternalId: null,
            sku: 'UI-CAT',
            barcode: null,
            active: true,
            updatedAt: CarbonImmutable::parse('2026-12-01 10:00:00'),
            significantFields: ['name' => 'No cat', 'variant_count' => 1],
            snapshot: ['name' => 'No cat', 'variant_count' => 1, 'create_date' => '2026-12-01 09:00:00'],
            intakeStateOnCreate: SourceRecordIntakeState::Baseline,
        ));

        Livewire::test(OdooNewProductsQueue::class)
            ->call('setTab', OdooIntakeQueueQuery::TAB_BASELINE)
            ->assertCanSeeTableRecords(SourceRecord::withoutWorkspaceScope()->where('external_id', 'ui-cat')->get())
            ->assertSee('—');
    }

    #[Test]
    public function new_tab_empty_state_is_ukrainian(): void
    {
        $source = $this->odooSource();
        $manager = $this->manager($source->workspace);
        Filament::setCurrentPanel('admin');
        $this->actingAs($manager);

        Livewire::test(OdooNewProductsQueue::class)
            ->assertSee(__('odoo.queue.empty_state.heading'));
    }

    #[Test]
    public function from_start_read_resets_cursor_and_reads_older_templates_after_scope_expansion(): void
    {
        $this->bindFakeOdooTransport();

        $source = $this->odooSource([
            'read_scope' => ['max_templates' => 1],
            'page_size' => 5,
            'max_pages_per_run' => 5,
        ]);

        $this->odooTransport->pushJson(200, [$this->templateRow(10), $this->templateRow(20)]);
        app(OdooProductReader::class)->run($source, OdooProductReader::SCOPE_TEMPLATE, false);

        $cursorAfterLimit = SourceSyncCursor::withoutWorkspaceScope()
            ->where('data_source_id', $source->id)
            ->where('scope', OdooProductReader::SCOPE_TEMPLATE)
            ->firstOrFail();
        $this->assertTrue(($cursorAfterLimit->cursor['read_scope_limit_reached'] ?? false) === true);

        $source->update([
            'settings' => array_merge(is_array($source->settings) ? $source->settings : [], [
                'read_scope' => ['max_templates' => 5],
            ]),
        ]);
        $source->refresh();

        $this->odooTransport->pushJson(200, [$this->templateRow(10), $this->templateRow(20)]);

        $this->artisan('sources:odoo-read', [
            '--source' => (string) $source->id,
            '--scope' => OdooProductReader::SCOPE_TEMPLATE,
            '--from-start' => true,
        ])->assertSuccessful();

        $this->assertTrue(
            SourceRecord::withoutWorkspaceScope()
                ->where('data_source_id', $source->id)
                ->where('external_id', '20')
                ->exists(),
        );

        $cursorAfterRestart = SourceSyncCursor::withoutWorkspaceScope()
            ->where('data_source_id', $source->id)
            ->where('scope', OdooProductReader::SCOPE_TEMPLATE)
            ->firstOrFail();
        $this->assertFalse(($cursorAfterRestart->cursor['read_scope_limit_reached'] ?? false) === true);
    }

    /**
     * @return array<string, mixed>
     */
    private function templateRow(int $id): array
    {
        return [
            'id' => $id,
            'name' => 'T'.$id,
            'default_code' => 'SKU-'.$id,
            'barcode' => false,
            'active' => true,
            'write_date' => '2026-12-10 10:00:00',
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
}
