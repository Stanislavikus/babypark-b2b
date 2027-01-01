<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Filament\Resources\ProductResource\Pages\ListProducts;
use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Workspace\WorkspacePermissions;
use Database\Seeders\WorkspaceRbacPermissionSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\InteractsWithWorkspaceRbac;
use Tests\TestCase;

class ListProductsCategoryColumnTest extends TestCase
{
    use InteractsWithWorkspaceRbac;
    use RefreshDatabase;

    private Workspace $workspace;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(WorkspaceRbacPermissionSeeder::class);
        $this->workspace = Workspace::query()->where('is_default', true)->sole();
        $this->admin = User::query()->create([
            'name' => 'Category column admin',
            'email' => 'category-column@babypark.ua',
            'password' => 'password',
            'role' => UserRole::Admin,
            'is_active' => true,
        ]);

        $membership = $this->makeWorkspaceMembership($this->workspace, $this->admin);
        $role = $this->createRoleWithPermissions($this->workspace->id, 'Category list editor', [
            WorkspacePermissions::MANAGE_PRODUCTS,
        ]);
        $this->assignRoleToMembership($membership, $role);

        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    #[Test]
    public function category_column_is_visible_by_default_and_shows_name_or_placeholder(): void
    {
        $category = Category::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'onec_guid' => (string) Str::uuid(),
            'name' => 'Категорія для списку',
        ]);

        $withCategory = Product::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'onec_guid' => (string) Str::uuid(),
            'sku' => 'CAT-LIST-WITH',
            'name' => 'Product with category column',
            'category_id' => $category->id,
            'is_active' => true,
        ]);

        $withoutCategory = Product::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'onec_guid' => (string) Str::uuid(),
            'sku' => 'CAT-LIST-WITHOUT',
            'name' => 'Product without category column',
            'category_id' => null,
            'is_active' => true,
        ]);

        $component = Livewire::actingAs($this->admin)
            ->test(ListProducts::class)
            ->searchTable('CAT-LIST-')
            ->assertTableColumnVisible('category.name')
            ->assertCanRenderTableColumn('category.name');

        $component
            ->assertTableColumnFormattedStateSet('category.name', 'Категорія для списку', $withCategory->fresh())
            ->assertTableColumnFormattedStateSet('category.name', '—', $withoutCategory->fresh());
    }
}
