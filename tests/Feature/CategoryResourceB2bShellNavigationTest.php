<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Filament\Resources\CategoryResource;
use App\Filament\Resources\CategoryResource\Pages\ManageCategoryTree;
use App\Filament\Resources\ProductResource;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Workspace\WorkspacePermissions;
use Database\Seeders\WorkspaceRbacPermissionSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\InteractsWithWorkspaceRbac;
use Tests\TestCase;

class CategoryResourceB2bShellNavigationTest extends TestCase
{
    use InteractsWithWorkspaceRbac;
    use RefreshDatabase;

    private Workspace $workspace;

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(WorkspaceRbacPermissionSeeder::class);
        $this->workspace = Workspace::query()->where('is_default', true)->sole();

        $this->manager = User::query()->create([
            'name' => 'B2B shell manager',
            'email' => 'b2b-shell-nav@babypark.ua',
            'password' => 'password',
            'role' => UserRole::Admin,
            'is_active' => true,
        ]);

        $membership = $this->makeWorkspaceMembership($this->workspace, $this->manager);
        $role = $this->createRoleWithPermissions($this->workspace->id, 'B2B shell', [
            WorkspacePermissions::MANAGE_PRODUCTS,
        ]);
        $this->assignRoleToMembership($membership, $role);

        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    #[Test]
    public function category_tree_renders_b2b_workbench_shell_with_active_categories_tab_and_products_link(): void
    {
        Livewire::actingAs($this->manager)
            ->test(ManageCategoryTree::class)
            ->assertOk()
            ->assertSee('b2b-workbench-shell', false)
            ->assertSee('b2b-workbench-tab-categories', false)
            ->assertSee('b2b-workbench-tab-products', false)
            ->assertSee(ProductResource::getUrl('b2b'), false)
            ->assertSee(__('products.pages.b2b_categories.title'));
    }

    #[Test]
    public function category_navigation_hidden_from_catalog_when_b2b_channel_entry_is_available(): void
    {
        $this->actingAs($this->manager);

        $this->assertTrue(ProductResource::getCreateAuthorizationResponse()->allowed());
        $this->assertFalse(CategoryResource::shouldRegisterNavigation());
    }
}
