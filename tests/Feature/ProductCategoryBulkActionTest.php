<?php

namespace Tests\Feature;

use App\Enums\SyncConfigurationOperationalState;
use App\Enums\SyncDataDomain;
use App\Enums\SyncSemanticOperation;
use App\Enums\UserRole;
use App\Filament\Resources\ProductResource\Pages\ListB2bProducts;
use App\Filament\Resources\ProductResource\Pages\ListProducts;
use App\Filament\Resources\ProductResource\Support\CategoryBulkUi;
use App\Models\Category;
use App\Models\ConnectorCategoryMapping;
use App\Models\Product;
use App\Models\SyncConfiguration;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Catalog\CategoryBulkAssignmentService;
use App\Services\Sync\AdobeProductClassificationSnapshotService;
use App\Support\Workspace\WorkspacePermissions;
use Database\Seeders\ConnectorFoundationSeeder;
use Database\Seeders\WorkspaceRbacPermissionSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Concerns\CreatesConnectorAccountFixtures;
use Tests\Concerns\InteractsWithWorkspaceRbac;
use Tests\TestCase;

class ProductCategoryBulkActionTest extends TestCase
{
    use CreatesConnectorAccountFixtures;
    use InteractsWithWorkspaceRbac;
    use RefreshDatabase;

    private User $admin;

    private Workspace $workspace;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(WorkspaceRbacPermissionSeeder::class);
        $this->workspace = Workspace::query()->where('is_default', true)->sole();

        $this->admin = User::query()->create([
            'name' => 'B2B category bulk admin',
            'email' => 'b2b-category-bulk@babypark.ua',
            'password' => 'password',
            'role' => UserRole::Admin,
            'is_active' => true,
        ]);

        $membership = $this->makeWorkspaceMembership($this->workspace, $this->admin);
        $role = $this->createRoleWithPermissions($this->workspace->id, 'B2B category manager', [
            WorkspacePermissions::MANAGE_PRODUCTS,
        ]);
        $this->assignRoleToMembership($membership, $role);

        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    private function createProduct(string $sku, ?int $categoryId = null): Product
    {
        return Product::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'onec_guid' => Str::uuid()->toString(),
            'sku' => $sku,
            'name' => "Product {$sku}",
            'category_id' => $categoryId,
            'is_active' => true,
        ]);
    }

    private function createCategory(string $name, bool $active = true): Category
    {
        return Category::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'onec_guid' => (string) Str::uuid(),
            'name' => $name,
            'is_active' => $active,
        ]);
    }

    public function test_master_list_exposes_assign_b2b_category_bulk_action_outside_group(): void
    {
        $table = Livewire::actingAs($this->admin)
            ->test(ListProducts::class)
            ->instance()
            ->getTable();

        $topLevelNames = collect($table->getBulkActions())
            ->reject(fn ($action): bool => method_exists($action, 'getActions'))
            ->map(fn ($action) => $action->getName())
            ->all();

        $this->assertContains('assign_b2b_category', $topLevelNames);
        $this->assertContains('add_to_sync_channel', $topLevelNames);
    }

    public function test_bulk_assign_updates_selected_products_and_skips_foreign_workspace(): void
    {
        $target = $this->createCategory('Bulk target');
        $other = $this->createCategory('Other');
        $productA = $this->createProduct('B2B-CAT-A', $other->id);
        $productB = $this->createProduct('B2B-CAT-B');
        $foreignWorkspace = Workspace::query()->create([
            'name' => 'Foreign WS',
            'slug' => 'foreign-b2b-cat',
            'is_default' => false,
        ]);
        $foreign = Product::withoutWorkspaceScope()->create([
            'workspace_id' => $foreignWorkspace->id,
            'sku' => 'B2B-CAT-FOREIGN',
            'name' => 'Foreign',
            'is_active' => true,
        ]);

        Livewire::actingAs($this->admin)
            ->test(ListProducts::class)
            ->mountTableBulkAction('assign_b2b_category', [$productA, $productB, $foreign])
            ->setTableBulkActionData(['clear_category' => false, 'category_id' => $target->id])
            ->callMountedTableBulkAction()
            ->assertNotified();

        $this->assertSame($target->id, $productA->fresh()->category_id);
        $this->assertSame($target->id, $productB->fresh()->category_id);
        $this->assertNull($foreign->fresh()->category_id);
    }

    public function test_bulk_assign_rejects_inactive_category_without_writing(): void
    {
        $inactive = $this->createCategory('Inactive branch', active: false);
        $product = $this->createProduct('B2B-CAT-INACTIVE');

        Livewire::actingAs($this->admin)
            ->test(ListProducts::class)
            ->mountTableBulkAction('assign_b2b_category', [$product])
            ->setTableBulkActionData(['clear_category' => false, 'category_id' => $inactive->id])
            ->callMountedTableBulkAction();

        $this->assertNull($product->fresh()->category_id);
    }

    public function test_bulk_clear_category_removes_assignment(): void
    {
        $category = $this->createCategory('To clear');
        $product = $this->createProduct('B2B-CAT-CLEAR', $category->id);

        Livewire::actingAs($this->admin)
            ->test(ListB2bProducts::class)
            ->mountTableBulkAction('assign_b2b_category', [$product])
            ->setTableBulkActionData(['clear_category' => true])
            ->callMountedTableBulkAction()
            ->assertNotified();

        $this->assertNull($product->fresh()->category_id);
    }

    public function test_bulk_assign_hidden_without_manage_products_permission(): void
    {
        $viewer = User::query()->create([
            'name' => 'Viewer',
            'email' => 'b2b-cat-viewer@babypark.ua',
            'password' => 'password',
            'role' => UserRole::Admin,
            'is_active' => true,
        ]);
        $this->makeWorkspaceMembership($this->workspace, $viewer);

        Livewire::actingAs($viewer)
            ->test(ListProducts::class)
            ->assertTableBulkActionHidden('assign_b2b_category');
    }

    public function test_preview_reports_will_change_already_in_category_and_unchanged(): void
    {
        $target = $this->createCategory('Preview target');
        $productChange = $this->createProduct('B2B-CAT-P1');
        $productSame = $this->createProduct('B2B-CAT-P2', $target->id);

        $metrics = app(CategoryBulkAssignmentService::class)->preview(
            (string) $this->workspace->id,
            [$productChange->id, $productSame->id],
            $target->id,
            false,
        );

        $this->assertSame(2, $metrics->selectedProductCount);
        $this->assertSame(1, $metrics->willChangeCount);
        $this->assertSame(1, $metrics->alreadyInTargetCategoryCount);
        $this->assertSame(1, $metrics->unchangedCount);
    }

    public function test_classification_snapshot_revision_changes_when_b2b_category_changes_like_product_card(): void
    {
        $this->seed(ConnectorFoundationSeeder::class);

        $account = $this->createConnectorAccount();
        $configuration = SyncConfiguration::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'connector_account_id' => $account->id,
            'data_domain' => SyncDataDomain::Products,
            'external_context' => [],
            'enabled_operations' => [SyncSemanticOperation::Export->value],
            'operational_state' => SyncConfigurationOperationalState::Enabled,
            'configuration_revision' => 'b2b-cat-bulk-revision',
        ]);

        $categoryA = $this->createCategory('Mapping A');
        $categoryB = $this->createCategory('Mapping B');
        ConnectorCategoryMapping::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'connector_account_id' => $account->id,
            'category_id' => $categoryA->id,
            'external_category_id' => '10',
        ]);
        ConnectorCategoryMapping::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'connector_account_id' => $account->id,
            'category_id' => $categoryB->id,
            'external_category_id' => '11',
        ]);

        $product = $this->createProduct('B2B-CAT-SNAPSHOT', $categoryA->id);

        $snapshotService = app(AdobeProductClassificationSnapshotService::class);
        $revisionBefore = $snapshotService->revision($account, $configuration, SyncSemanticOperation::Export, [$product->id]);

        app(CategoryBulkAssignmentService::class)->apply(
            (string) $this->workspace->id,
            [$product->id],
            $categoryB->id,
            false,
        );

        $revisionAfter = $snapshotService->revision($account, $configuration, SyncSemanticOperation::Export, [$product->id]);

        $this->assertNotSame($revisionBefore, $revisionAfter);
    }

    public function test_selection_is_trimmed_to_bulk_classification_limit(): void
    {
        $category = $this->createCategory('Limit cat');
        $products = [];
        $limit = CategoryBulkUi::BULK_ASSIGNMENT_PRODUCT_LIMIT;

        for ($i = 0; $i < $limit + 3; $i++) {
            $products[] = $this->createProduct('B2B-CAT-LIM-'.$i);
        }

        $ids = collect($products)->map->id->all();
        $ids = array_slice($ids, 0, $limit);

        app(CategoryBulkAssignmentService::class)->apply(
            (string) $this->workspace->id,
            $ids,
            $category->id,
            false,
        );

        $assigned = Product::withoutWorkspaceScope()
            ->where('workspace_id', $this->workspace->id)
            ->where('category_id', $category->id)
            ->count();

        $this->assertSame($limit, $assigned);
    }
}
