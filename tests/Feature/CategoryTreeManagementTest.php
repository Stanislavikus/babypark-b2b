<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Exceptions\Catalog\CategoryTreeMutationException;
use App\Filament\Resources\CategoryResource;
use App\Filament\Resources\CategoryResource\Pages\ManageCategoryTree;
use App\Models\Category;
use App\Models\ConnectorCategoryMapping;
use App\Models\Product;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Catalog\CategoryHierarchyService;
use App\Services\Catalog\CategoryTreeMutationService;
use App\Support\Workspace\WorkspacePermissions;
use Database\Seeders\ConnectorFoundationSeeder;
use Database\Seeders\WorkspaceRbacPermissionSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Notifications\Livewire\Notifications as FilamentNotifications;
use Filament\Notifications\Notification;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\CreatesConnectorAccountFixtures;
use Tests\Concerns\InteractsWithWorkspaceRbac;
use Tests\TestCase;

class CategoryTreeManagementTest extends TestCase
{
    use CreatesConnectorAccountFixtures;
    use InteractsWithWorkspaceRbac;
    use RefreshDatabase;

    private Workspace $workspace;

    private User $actor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(WorkspaceRbacPermissionSeeder::class);
        $this->workspace = Workspace::query()->where('is_default', true)->sole();

        $this->actor = User::query()->create([
            'name' => 'Category Tree Admin',
            'email' => 'category-tree-admin@babypark.ua',
            'password' => 'password',
            'role' => UserRole::Admin,
            'is_active' => true,
        ]);

        $membership = $this->makeWorkspaceMembership($this->workspace, $this->actor);
        $role = $this->createRoleWithPermissions($this->workspace->id, 'Category manager', [
            WorkspacePermissions::MANAGE_PRODUCTS,
        ]);
        $this->assignRoleToMembership($membership, $role);

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($this->actor);
    }

    #[Test]
    public function category_resource_allows_authorized_create_edit_and_delete(): void
    {
        $category = $this->category('Коляски');

        $this->assertTrue(CategoryResource::getCreateAuthorizationResponse()->allowed());
        $this->assertTrue(CategoryResource::getEditAuthorizationResponse($category)->allowed());
        $this->assertTrue(CategoryResource::getDeleteAuthorizationResponse($category)->allowed());
    }

    #[Test]
    public function category_tree_writer_creates_reparents_and_orders_only_complete_workspace_tree(): void
    {
        $service = app(CategoryTreeMutationService::class);
        $rootA = $service->create($this->actor, $this->workspace, ['name' => 'Коляски']);
        $rootB = $service->create($this->actor, $this->workspace, ['name' => 'Автокрісла']);
        $existingRootBChild = $service->create($this->actor, $this->workspace, [
            'name' => 'Група 0+',
            'parent_id' => $rootB->id,
        ]);
        $child = $service->create($this->actor, $this->workspace, [
            'name' => 'Прогулянкові',
            'parent_id' => $rootA->id,
        ]);

        $service->update($this->actor, $this->workspace, $child, [
            'name' => $child->name,
            'parent_id' => $rootB->id,
            'is_active' => true,
            'stock_display_threshold' => 10,
        ]);

        $this->assertSame(1, $child->fresh()->sort_order);

        $service->saveTree($this->actor, $this->workspace, [
            $this->treeNode($rootB, [
                $this->treeNode($existingRootBChild),
                $this->treeNode($child),
            ]),
            $this->treeNode($rootA),
        ]);

        $this->assertDatabaseHas('categories', [
            'id' => $rootB->id,
            'parent_id' => null,
            'sort_order' => 0,
        ]);
        $this->assertDatabaseHas('categories', [
            'id' => $existingRootBChild->id,
            'parent_id' => $rootB->id,
            'sort_order' => 0,
        ]);
        $this->assertDatabaseHas('categories', [
            'id' => $child->id,
            'parent_id' => $rootB->id,
            'sort_order' => 1,
        ]);
        $this->assertDatabaseHas('categories', [
            'id' => $rootA->id,
            'parent_id' => null,
            'sort_order' => 1,
        ]);

        $this->expectException(CategoryTreeMutationException::class);
        $service->saveTree($this->actor, $this->workspace, [
            $this->treeNode($rootA->fresh()),
        ]);
    }

    #[Test]
    public function category_writer_and_resource_reject_user_without_manage_products(): void
    {
        $unauthorized = User::factory()->create([
            'name' => 'Category Read Only',
            'role' => UserRole::Manager,
            'is_active' => true,
        ]);
        $this->makeWorkspaceMembership($this->workspace, $unauthorized);

        $category = $this->category('Protected category');

        $this->actingAs($unauthorized);

        $this->assertTrue(CategoryResource::getCreateAuthorizationResponse()->denied());
        $this->assertTrue(CategoryResource::getDeleteAuthorizationResponse($category)->denied());

        $this->expectException(AuthorizationException::class);

        app(CategoryTreeMutationService::class)->create(
            $unauthorized,
            $this->workspace,
            ['name' => 'Forbidden category'],
        );
    }

    #[Test]
    public function category_writer_rejects_cross_workspace_parent_and_cycles(): void
    {
        $service = app(CategoryTreeMutationService::class);
        $root = $service->create($this->actor, $this->workspace, ['name' => 'Коляски']);
        $child = $service->create($this->actor, $this->workspace, [
            'name' => 'Прогулянкові',
            'parent_id' => $root->id,
        ]);

        try {
            $service->update($this->actor, $this->workspace, $root, [
                'name' => $root->name,
                'parent_id' => $child->id,
                'is_active' => true,
                'stock_display_threshold' => 10,
            ]);

            $this->fail('Cycle must be rejected.');
        } catch (CategoryTreeMutationException $exception) {
            $this->assertSame(
                'Категорію не можна перемістити всередину самої себе або її підкатегорії.',
                $exception->getMessage(),
            );
        }

        $foreignWorkspace = Workspace::query()->create([
            'name' => 'Foreign Category Workspace',
            'is_default' => false,
        ]);
        $foreign = Category::withoutWorkspaceScope()->create([
            'workspace_id' => $foreignWorkspace->id,
            'name' => 'Foreign',
            'parent_id' => null,
        ]);

        $this->expectException(CategoryTreeMutationException::class);
        $service->update($this->actor, $this->workspace, $root, [
            'name' => $root->name,
            'parent_id' => $foreign->id,
            'is_active' => true,
            'stock_display_threshold' => 10,
        ]);
    }

    #[Test]
    public function category_tree_migration_is_reversible(): void
    {
        $migration = require database_path('migrations/2026_10_06_100000_category_tree_management.php');

        $migration->down();

        $this->assertFalse(Schema::hasColumn('categories', 'sort_order'));
        $this->assertFalse(Schema::hasColumn('categories', 'is_active'));

        $migration->up();

        $this->assertTrue(Schema::hasColumn('categories', 'sort_order'));
        $this->assertTrue(Schema::hasColumn('categories', 'is_active'));
    }

    #[Test]
    public function database_rejects_cross_workspace_category_parent_even_outside_domain_writer(): void
    {
        $local = $this->category('Local');

        $foreignWorkspace = Workspace::query()->create([
            'name' => 'Foreign DB Guard Workspace',
            'is_default' => false,
        ]);
        $foreign = Category::withoutWorkspaceScope()->create([
            'workspace_id' => $foreignWorkspace->id,
            'name' => 'Foreign DB Guard Parent',
            'parent_id' => null,
        ]);

        $this->expectException(QueryException::class);

        Category::withoutWorkspaceScope()
            ->whereKey($local->id)
            ->update(['parent_id' => $foreign->id]);
    }

    #[Test]
    public function inactive_ancestor_hides_branch_and_parent_filter_expands_active_descendants(): void
    {
        $root = $this->category('Коляски');
        $child = $this->category('Прогулянкові', $root);
        $grandchild = $this->category('Компактні', $child);

        $hierarchy = app(CategoryHierarchyService::class);

        $this->assertSame(
            [$root->id, $child->id, $grandchild->id],
            $hierarchy->activeDescendantIds((string) $this->workspace->id, [$root->id]),
        );

        $root->update(['is_active' => false]);
        $hierarchy = app(CategoryHierarchyService::class);

        $this->assertSame([], $hierarchy->activeDescendantIds((string) $this->workspace->id, [$root->id]));
        $this->assertSame([], $hierarchy->selectableOptions((string) $this->workspace->id));
    }

    #[Test]
    public function effective_active_visibility_is_independent_of_query_order(): void
    {
        $root = $this->category('ZZZ active root');
        $child = $this->category('AAA inactive child', $root);
        $child->update(['is_active' => false]);

        $hierarchy = app(CategoryHierarchyService::class);

        $this->assertSame(
            [$root->id],
            $hierarchy->effectiveActiveIds((string) $this->workspace->id),
        );
        $this->assertSame(
            [$root->id],
            $hierarchy->activeDescendantIds((string) $this->workspace->id, [$root->id]),
        );
    }

    #[Test]
    public function stale_tree_payload_cannot_overwrite_a_concurrent_reorder(): void
    {
        $service = app(CategoryTreeMutationService::class);
        $rootA = $service->create($this->actor, $this->workspace, ['name' => 'A']);
        $rootB = $service->create($this->actor, $this->workspace, ['name' => 'B']);

        $stalePayload = [
            $this->treeNode($rootA),
            $this->treeNode($rootB),
        ];

        $service->saveTree($this->actor, $this->workspace, [
            $this->treeNode($rootB),
            $this->treeNode($rootA),
        ]);

        $this->expectException(CategoryTreeMutationException::class);
        $this->expectExceptionMessage(
            'Дерево категорій змінилося після відкриття сторінки. Оновіть дерево і повторіть дію.',
        );

        $service->saveTree($this->actor, $this->workspace, $stalePayload);
    }

    #[Test]
    public function stale_ui_reorder_warns_and_does_not_emit_package_success(): void
    {
        $service = app(CategoryTreeMutationService::class);
        $rootA = $service->create($this->actor, $this->workspace, ['name' => 'A']);
        $rootB = $service->create($this->actor, $this->workspace, ['name' => 'B']);

        $component = Livewire::actingAs($this->actor)
            ->test(ManageCategoryTree::class);
        $stalePayload = $component->get('treeNodes');

        $service->saveTree($this->actor, $this->workspace, [
            $this->treeNode($rootB),
            $this->treeNode($rootA),
        ]);

        $component->call('saveTreeOrder', $stalePayload);

        Notification::assertNotified('Дерево не збережено');
        Notification::assertNotNotified('Збережено');

        $this->assertSame(0, $rootB->fresh()->sort_order);
        $this->assertSame(1, $rootA->fresh()->sort_order);
    }

    #[Test]
    public function category_tree_page_renders_real_hierarchy_management_shell(): void
    {
        $root = $this->category('Коляски');
        $child = $this->category('Прогулянкові', $root);

        Product::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'name' => 'Товар у підкатегорії',
            'category_id' => $child->id,
            'is_active' => true,
        ]);

        $component = Livewire::actingAs($this->actor)
            ->test(ManageCategoryTree::class)
            ->assertSet('treeNodes.0.tree_label', 'Коляски')
            ->assertSet('treeNodes.0.children_count', 1)
            ->assertSet('treeNodes.0.products_count', 1)
            ->assertSet('treeNodes.0.stock_display_threshold', 10)
            ->assertSet('treeNodes.0.children.0.tree_label', 'Прогулянкові')
            ->assertSet('treeNodes.0.children.0.products_count', 1)
            ->assertSee('Додати категорію')
            ->assertSee('Категорія')
            ->assertSee('Підкатегорії')
            ->assertSee('Товарів')
            ->assertSee('Поріг відображення')
            ->assertSee('Стан')
            ->assertSee('Дії')
            ->assertDontSee('Згорнути все')
            ->assertDontSee('Розгорнути все')
            ->assertDontSee('Ручний порядок');

        $toolbarActions = $component->instance()->getCachedTree()->getToolbarActions();
        $nodeActionsHtml = implode('', $component->instance()->loadTreeNodeActions($root->id));

        $this->assertSame(['save'], array_map(
            fn ($action): string => $action->getName(),
            $toolbarActions,
        ));
        $this->assertStringNotContainsString('collapseAll()', $component->html());
        $this->assertStringNotContainsString('expandAll()', $component->html());
        $this->assertStringContainsString('bp-category-tree-controls', $component->html());
        $this->assertStringContainsString('bp-category-tree-search', $component->html());
        $this->assertStringContainsString('x-show="node._hasChildren"', $component->html());
        $this->assertStringContainsString('Приховати категорію', $nodeActionsHtml);
        $this->assertStringContainsString('Видалити категорію', $nodeActionsHtml);
    }

    #[Test]
    public function nonempty_category_delete_requires_exact_typed_confirmation(): void
    {
        $source = $this->category('Delete guarded');
        Product::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'name' => 'Guarded product',
            'category_id' => $source->id,
            'is_active' => true,
        ]);

        $action = TestAction::make('delete_category')->arguments([
            'tree' => true,
            'recordKey' => $source->id,
            'nodeId' => $source->id,
            'treeKey' => null,
        ]);

        Livewire::actingAs($this->actor)
            ->test(ManageCategoryTree::class)
            ->mountAction($action)
            ->assertActionDataSet(fn (array $data): bool => (
                (int) ($data['expected_products_count'] ?? -1) === 1
                && (int) ($data['expected_children_count'] ?? -1) === 0
                && (int) ($data['expected_mappings_count'] ?? -1) === 0
            ))
            ->setActionData([
                'product_destination' => '__uncategorized__',
                'confirmation' => 'delete',
            ])
            ->callMountedAction()
            ->assertHasActionErrors(['confirmation']);

        $this->assertDatabaseHas('categories', ['id' => $source->id]);
        $this->assertDatabaseHas('products', ['category_id' => $source->id]);
    }

    #[Test]
    public function confirmed_category_delete_action_uses_governed_writer(): void
    {
        $source = $this->category('Delete confirmed');
        $product = Product::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'name' => 'Product survives category delete',
            'category_id' => $source->id,
            'is_active' => true,
        ]);

        $action = TestAction::make('delete_category')->arguments([
            'tree' => true,
            'recordKey' => $source->id,
            'nodeId' => $source->id,
            'treeKey' => null,
        ]);

        Livewire::actingAs($this->actor)
            ->test(ManageCategoryTree::class)
            ->mountAction($action)
            ->setActionData([
                'product_destination' => '__uncategorized__',
                'confirmation' => 'ВИДАЛИТИ',
            ])
            ->callMountedAction()
            ->assertNotified('Категорію видалено');

        $this->assertSoftDeleted('categories', ['id' => $source->id], deletedAtColumn: 'archived_at');
        $this->assertNull($product->fresh()->category_id);
    }

    #[Test]
    public function category_tree_sorts_siblings_without_mutating_manual_order(): void
    {
        $rootB = $this->category('B category');
        $rootA = $this->category('A category');
        $rootB->update(['sort_order' => 0, 'stock_display_threshold' => 3]);
        $rootA->update(['sort_order' => 1, 'stock_display_threshold' => 20]);
        $this->category('A child', $rootA);

        $component = Livewire::actingAs($this->actor)
            ->test(ManageCategoryTree::class)
            ->assertSet('treeNodes.0.id', $rootB->id)
            ->assertSet('treeNodes.1.id', $rootA->id);

        $this->assertTrue($component->instance()->getCachedTree()->isDraggable());

        $component
            ->call('sortTree', 'name')
            ->assertSet('treeSortColumn', 'name')
            ->assertSet('treeSortDirection', 'asc')
            ->assertSet('treeNodes.0.id', $rootA->id)
            ->assertSet('treeNodes.1.id', $rootB->id);

        $this->assertFalse($component->instance()->getCachedTree()->isDraggable());

        $component
            ->call('sortTree', 'name')
            ->assertSet('treeSortDirection', 'desc')
            ->assertSet('treeNodes.0.id', $rootB->id)
            ->assertSet('treeNodes.1.id', $rootA->id)
            ->call('sortTree', 'name')
            ->assertSet('treeSortColumn', 'manual')
            ->assertSet('treeSortDirection', 'asc')
            ->assertSet('treeNodes.0.id', $rootB->id)
            ->assertSet('treeNodes.1.id', $rootA->id);

        $this->assertTrue($component->instance()->getCachedTree()->isDraggable());

        $component
            ->call('sortTree', 'children_count')
            ->assertSet('treeSortColumn', 'children_count')
            ->assertSet('treeSortDirection', 'asc')
            ->assertSet('treeNodes.0.id', $rootB->id)
            ->assertSet('treeNodes.1.id', $rootA->id);

        $this->assertFalse($component->instance()->getCachedTree()->isDraggable());

        $component
            ->call('sortTree', 'children_count')
            ->call('sortTree', 'children_count')
            ->assertSet('treeSortColumn', 'manual');

        $this->assertTrue($component->instance()->getCachedTree()->isDraggable());
        $this->assertSame(0, $rootB->fresh()->sort_order);
        $this->assertSame(1, $rootA->fresh()->sort_order);
    }

    #[Test]
    public function category_writer_persists_localized_names_on_create_and_update(): void
    {
        // MySQL JSON returns keys in its own order; display order is defined by localizedNames().
        $service = app(CategoryTreeMutationService::class);

        $expectedFull = [
            'uk' => 'Коляски',
            'ru' => 'Коляски RU',
            'en' => 'Strollers EN',
            'de' => 'Kinderwagen DE',
        ];

        $full = $service->create($this->actor, $this->workspace, [
            'name' => 'Коляски',
            'name_ru' => 'Коляски RU',
            'name_en' => 'Strollers EN',
            'name_de' => 'Kinderwagen DE',
        ]);

        $this->assertEquals($expectedFull, $full->fresh()->localized_names);
        $this->assertSame($expectedFull, $full->fresh()->localizedNames());

        $minimal = $service->create($this->actor, $this->workspace, ['name' => 'Автокрісла']);
        $this->assertSame(['uk' => 'Автокрісла'], $minimal->fresh()->localized_names);

        $service->update($this->actor, $this->workspace, $full, [
            'name' => $full->name,
            'parent_id' => null,
            'is_active' => true,
            'stock_display_threshold' => 10,
        ]);

        $this->assertEquals($expectedFull, $full->fresh()->localized_names);
        $this->assertSame($expectedFull, $full->fresh()->localizedNames());

        $expectedWithoutEn = [
            'uk' => 'Коляски',
            'ru' => 'Коляски RU',
            'de' => 'Kinderwagen DE',
        ];

        $service->update($this->actor, $this->workspace, $full, [
            'name' => $full->name,
            'name_en' => '',
            'parent_id' => null,
            'is_active' => true,
            'stock_display_threshold' => 10,
        ]);

        $this->assertEquals($expectedWithoutEn, $full->fresh()->localized_names);
        $this->assertSame($expectedWithoutEn, $full->fresh()->localizedNames());
    }

    #[Test]
    public function category_writer_rejects_localized_name_longer_than_255_characters(): void
    {
        $service = app(CategoryTreeMutationService::class);

        $this->expectException(CategoryTreeMutationException::class);

        $service->create($this->actor, $this->workspace, [
            'name' => 'Коляски',
            'name_ru' => str_repeat('а', 256),
        ]);
    }

    #[Test]
    public function category_localized_name_helpers_fall_back_to_primary_name(): void
    {
        $category = Category::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'name' => 'Primary UA',
            'localized_names' => null,
            'parent_id' => null,
            'sort_order' => 0,
            'is_active' => true,
        ]);

        $this->assertSame(['uk' => 'Primary UA'], $category->localizedNames());
        $this->assertSame('Primary UA', $category->nameFor('ru'));
        $this->assertSame('Primary UA', $category->nameFor('en'));

        $category->update([
            'name' => 'Canonical UA',
            'localized_names' => [
                'uk' => 'Stale stored uk',
                'ru' => 'Russian',
            ],
        ]);

        $this->assertSame([
            'uk' => 'Canonical UA',
            'ru' => 'Russian',
        ], $category->fresh()->localizedNames());
        $this->assertSame('Russian', $category->fresh()->nameFor('ru'));
        $this->assertSame('Canonical UA', $category->fresh()->nameFor('en'));
    }

    #[Test]
    public function sibling_name_conflict_detection_is_scoped_and_non_blocking(): void
    {
        $service = app(CategoryTreeMutationService::class);
        $first = $service->create($this->actor, $this->workspace, [
            'name' => 'Коляски',
            'name_en' => 'Strollers',
        ]);
        $service->create($this->actor, $this->workspace, ['name' => 'Інша']);

        $duplicate = $service->create($this->actor, $this->workspace, [
            'name' => '  КОЛЯСКИ  ',
        ]);

        $conflicts = $service->findSiblingNameConflicts($this->workspace, $duplicate);
        $this->assertNotEmpty($conflicts);
        $this->assertDatabaseHas('categories', ['id' => $duplicate->id, 'name' => 'КОЛЯСКИ']);

        $crossLanguage = $service->create($this->actor, $this->workspace, [
            'name' => 'New category',
            'name_ru' => 'Strollers',
        ]);
        $conflicts = $service->findSiblingNameConflicts($this->workspace, $crossLanguage);
        $this->assertNotEmpty($conflicts);

        $otherParent = $service->create($this->actor, $this->workspace, [
            'name' => 'Коляски',
            'parent_id' => $first->id,
        ]);
        $this->assertSame([], $service->findSiblingNameConflicts($this->workspace, $otherParent));

        $solo = $service->create($this->actor, $this->workspace, ['name' => 'Унікальна гілка']);
        $this->assertSame([], $service->findSiblingNameConflicts($this->workspace, $solo));

        $foreignWorkspace = Workspace::query()->create([
            'name' => 'Foreign sibling workspace',
            'is_default' => false,
        ]);
        Category::withoutWorkspaceScope()->create([
            'workspace_id' => $foreignWorkspace->id,
            'name' => 'Коляски',
            'parent_id' => null,
            'sort_order' => 0,
            'is_active' => true,
        ]);

        $this->assertSame([], $service->findSiblingNameConflicts($this->workspace, $otherParent->fresh()));
    }

    #[Test]
    public function duplicate_category_create_shows_warning_notification_without_blocking(): void
    {
        app(CategoryTreeMutationService::class)->create($this->actor, $this->workspace, [
            'name' => 'Коляски',
        ]);

        $component = Livewire::actingAs($this->actor)
            ->test(ManageCategoryTree::class)
            ->callAction('create_category', [
                'name' => 'Коляски',
                'parent_id' => null,
                'is_active' => true,
                'stock_display_threshold' => 10,
            ]);

        $this->assertQueuedFilamentNotificationsThenAssertEach(
            $component,
            'Категорію створено',
            'Увага: у цьому розділі вже є категорія з такою назвою («Коляски»)',
        );

        $this->assertSame(
            2,
            Category::query()
                ->where('workspace_id', $this->workspace->id)
                ->where('name', 'Коляски')
                ->whereNull('parent_id')
                ->count(),
        );
    }

    #[Test]
    public function duplicate_category_edit_shows_warning_notification_without_blocking(): void
    {
        $first = $this->category('Alpha');
        $second = $this->category('Beta');

        $editAction = TestAction::make('edit_category')->arguments(
            $this->treeNodeActionArguments($second->id),
        );

        $component = Livewire::actingAs($this->actor)
            ->test(ManageCategoryTree::class)
            ->mountAction($editAction)
            ->setActionData([
                'name' => '  ALPHA  ',
                'parent_id' => null,
                'is_active' => true,
                'stock_display_threshold' => 10,
            ])
            ->callMountedAction();

        $this->assertQueuedFilamentNotificationsThenAssertEach(
            $component,
            'Категорію оновлено',
            'Увага: у цьому розділі вже є категорія з такою назвою («Alpha»)',
        );

        $this->assertSame('ALPHA', $second->fresh()->name);
        $this->assertDatabaseHas('categories', ['id' => $first->id, 'name' => 'Alpha']);
    }

    #[Test]
    public function unique_category_create_does_not_show_duplicate_warning(): void
    {
        $component = Livewire::actingAs($this->actor)
            ->test(ManageCategoryTree::class)
            ->callAction('create_category', [
                'name' => 'Унікальна назва',
                'parent_id' => null,
                'is_active' => true,
                'stock_display_threshold' => 10,
            ]);

        $component
            ->assertNotified('Категорію створено')
            ->assertNotNotified(
                'Увага: у цьому розділі вже є категорія з такою назвою («Унікальна назва»)',
            );
    }

    #[Test]
    public function category_tree_renders_secondary_localized_labels_and_hide_modal_counts(): void
    {
        $root = $this->category('Коляски');
        $root->update([
            'localized_names' => [
                'uk' => 'Коляски',
                'ru' => 'Коляски RU',
                'en' => 'Strollers EN',
                'de' => 'Kinderwagen DE',
            ],
        ]);
        $child = $this->category('Прогулянкові', $root);

        Product::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'name' => 'Root product',
            'category_id' => $root->id,
            'is_active' => true,
        ]);
        Product::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'name' => 'Child product',
            'category_id' => $child->id,
            'is_active' => true,
        ]);

        $this->seed(ConnectorFoundationSeeder::class);
        $account = $this->createConnectorAccount($this->workspace);
        ConnectorCategoryMapping::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'connector_account_id' => $account->id,
            'category_id' => $root->id,
            'external_category_id' => '42',
        ]);

        $plain = $this->category('Без перекладу');

        $treeComponent = Livewire::actingAs($this->actor)
            ->test(ManageCategoryTree::class);

        $localizedRoot = collect($treeComponent->get('treeNodes'))
            ->firstWhere('id', $root->id);

        $this->assertSame('Коляски RU', $localizedRoot['name_ru'] ?? null);
        $this->assertSame('Strollers EN', $localizedRoot['name_en'] ?? null);
        $this->assertSame('Kinderwagen DE', $localizedRoot['name_de'] ?? null);

        $plainNode = collect($treeComponent->get('treeNodes'))
            ->firstWhere('id', $plain->id);
        $this->assertNull($plainNode['name_ru'] ?? null);
        $this->assertNull($plainNode['name_en'] ?? null);
        $this->assertNull($plainNode['name_de'] ?? null);

        $toggleAction = TestAction::make('toggle_category_active')->arguments(
            $this->treeNodeActionArguments($root->id),
        );

        Livewire::actingAs($this->actor)
            ->test(ManageCategoryTree::class)
            ->mountAction($toggleAction)
            ->assertMountedActionModalSee('Товарів у категорії: 1')
            ->assertMountedActionModalSee('Підкатегорій: 1')
            ->assertMountedActionModalSee('Зіставлень з каналами: 1')
            ->assertMountedActionModalSee('Категорія не видаляється; товари та зв\'язки зберігаються');
    }

    #[Test]
    public function localized_names_migration_is_reversible(): void
    {
        $migration = require database_path('migrations/2026_12_13_120000_add_localized_names_to_categories_table.php');

        $this->assertTrue(Schema::hasColumn('categories', 'localized_names'));

        $migration->down();

        $this->assertFalse(Schema::hasColumn('categories', 'localized_names'));

        $migration->up();

        $this->assertTrue(Schema::hasColumn('categories', 'localized_names'));
    }

    /**
     * Filament notification tests pull the session queue once per static assert;
     * verify all expected titles from one mount, re-queue, then call the public APIs.
     */
    private function assertQueuedFilamentNotificationsThenAssertEach(
        Testable $component,
        string ...$expectedTitles,
    ): void {
        $notificationsComponent = new FilamentNotifications;
        $notificationsComponent->mount();

        $titles = $notificationsComponent->notifications
            ->map(fn (Notification $notification): string => (string) $notification->getTitle())
            ->values()
            ->all();

        foreach ($expectedTitles as $expectedTitle) {
            $this->assertContains(
                $expectedTitle,
                $titles,
                'Mounted notification titles: '.json_encode($titles, JSON_UNESCAPED_UNICODE),
            );
        }

        foreach ($notificationsComponent->notifications as $notification) {
            session()->push('filament.notifications', $notification->toArray());
        }

        $component->assertNotified($expectedTitles[0]);

        if (isset($expectedTitles[1])) {
            $warning = $notificationsComponent->notifications->first(
                fn (Notification $notification): bool => $notification->getTitle() === $expectedTitles[1],
            );

            $this->assertNotNull($warning);

            session()->push('filament.notifications', $warning->toArray());
            Notification::assertNotified($expectedTitles[1]);
        }
    }

    /**
     * @return array{tree: true, recordKey: int, nodeId: int, treeKey: null}
     */
    private function treeNodeActionArguments(int $categoryId): array
    {
        return [
            'tree' => true,
            'recordKey' => $categoryId,
            'nodeId' => $categoryId,
            'treeKey' => null,
        ];
    }

    private function category(string $name, ?Category $parent = null): Category
    {
        return Category::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'name' => $name,
            'parent_id' => $parent?->id,
            'sort_order' => 0,
            'is_active' => true,
        ]);
    }

    /**
     * @param  list<array<string, mixed>>  $children
     * @return array<string, mixed>
     */
    private function treeNode(Category $category, array $children = []): array
    {
        $category->refresh();

        return [
            'id' => (int) $category->id,
            'original_parent_id' => $category->parent_id === null ? null : (int) $category->parent_id,
            'original_sort_order' => (int) $category->sort_order,
            'children' => $children,
        ];
    }
}
