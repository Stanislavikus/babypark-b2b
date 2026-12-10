<?php

namespace Tests\Feature;

use App\Enums\AttributeDataType;
use App\Enums\AttributeScope;
use App\Enums\AttributeStatus;
use App\Enums\AttributeStorageType;
use App\Enums\FieldObjectType;
use App\Enums\UserRole;
use App\Filament\Resources\ProductResource\Pages\EditProduct;
use App\Models\AttributeGroup;
use App\Models\Category;
use App\Models\FieldBinding;
use App\Models\FieldDefinition;
use App\Models\Product;
use App\Models\ProductFieldValue;
use App\Models\ProductType;
use App\Models\ProductTypeFieldPlacement;
use App\Models\ProductTypeGroupPlacement;
use App\Models\ProductVariant;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Catalog\ProductListDataStateService;
use App\Support\Workspace\WorkspacePermissions;
use Database\Seeders\FieldDefinitionSeeder;
use Database\Seeders\WorkspaceRbacPermissionSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\CreatesBrandFixtures;
use Tests\Concerns\InteractsWithWorkspaceRbac;
use Tests\TestCase;

class EditProductQualityBlockTest extends TestCase
{
    use CreatesBrandFixtures;
    use InteractsWithWorkspaceRbac;
    use RefreshDatabase;

    private Workspace $workspace;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(WorkspaceRbacPermissionSeeder::class);
        $this->seed(FieldDefinitionSeeder::class);

        $this->workspace = Workspace::query()->where('is_default', true)->sole();
        $this->admin = User::query()->create([
            'name' => 'Quality block admin',
            'email' => 'quality-block@babypark.ua',
            'password' => 'password',
            'role' => UserRole::Admin,
            'is_active' => true,
        ]);

        $membership = $this->makeWorkspaceMembership($this->workspace, $this->admin);
        $role = $this->createRoleWithPermissions($this->workspace->id, 'Quality block editor', [
            WorkspacePermissions::MANAGE_PRODUCTS,
        ]);
        $this->assignRoleToMembership($membership, $role);

        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    #[Test]
    public function quality_block_matches_list_data_state_summary_with_goto_links_and_severity(): void
    {
        [$type, $binding] = $this->typeWithRequiredField();

        $product = Product::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'onec_guid' => (string) Str::uuid(),
            'sku' => 'QUALITY-BLOCK-1',
            'name' => 'Quality block product',
            'category_id' => null,
            'brand_id' => null,
            'description' => null,
            'images' => [],
            'is_active' => true,
        ]);
        $product->forceFill(['product_type_id' => $type->id])->save();
        ProductVariant::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'product_id' => $product->id,
            'onec_guid' => (string) Str::uuid(),
            'sku' => 'QUALITY-V-1',
            'is_active' => true,
        ]);

        $summary = app(ProductListDataStateService::class)
            ->summarizeForProducts(collect([$product->fresh()]))[(int) $product->id];

        $this->assertSame('red', $summary->band);
        $this->assertContains('Тканина', $summary->missing);
        Livewire::actingAs($this->admin)
            ->test(EditProduct::class, ['record' => $product->getRouteKey()])
            ->assertSee('data-testid="product-quality-panel"', false)
            ->assertSee($summary->percentage.'%', false)
            ->assertSee('Тканина')
            ->assertSee('Перейти')
            ->assertSeeHtml('href="#bp-product-field-category_id"')
            ->assertSeeHtml('href="#bp-product-field-description"')
            ->assertSeeHtml('href="#bp-product-section-media"')
            ->assertDontSee('href="#bp-product-field-brand_id"', false)
            ->assertSee('Заповнюється в 1С')
            ->assertSeeHtml('href="#bp-product-section-characteristics"')
            ->assertSeeHtml('id="bp-product-field-name"')
            ->assertSeeHtml('id="bp-product-field-description"')
            ->assertSeeHtml('id="bp-product-field-category_id"')
            ->assertSeeHtml('id="bp-product-field-brand_id"')
            ->assertSeeHtml('id="bp-product-section-media"')
            ->assertSeeHtml('id="bp-product-section-characteristics"')
            ->assertSeeHtml('color:#991b1b')
            ->assertSeeHtml('color:#92400e');
    }

    #[Test]
    public function quality_block_shows_brand_goto_when_brand_is_editable(): void
    {
        [$type, $binding] = $this->typeWithRequiredField();
        $category = Category::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'onec_guid' => (string) Str::uuid(),
            'name' => 'Brand goto category',
        ]);

        $product = Product::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'onec_guid' => null,
            'sku' => 'QUALITY-BRAND-GOTO',
            'name' => 'Editable brand product',
            'category_id' => $category->id,
            'brand_id' => null,
            'description' => 'Has description',
            'images' => json_encode(['https://cdn.example.test/brand-goto.jpg'], JSON_THROW_ON_ERROR),
            'is_active' => true,
        ]);
        $product->forceFill(['product_type_id' => $type->id])->save();
        ProductFieldValue::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'product_id' => $product->id,
            'field_binding_id' => $binding->id,
            'value_text' => 'filled',
        ]);

        ProductVariant::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'product_id' => $product->id,
            'onec_guid' => null,
            'sku' => 'QUALITY-BRAND-V',
            'is_active' => true,
        ]);

        Livewire::actingAs($this->admin)
            ->test(EditProduct::class, ['record' => $product->fresh()->getRouteKey()])
            ->assertSeeHtml('href="#bp-product-field-brand_id"')
            ->assertDontSee('bp-product-quality-onec-locked', false);
    }

    #[Test]
    public function quality_block_shows_green_state_when_nothing_missing(): void
    {
        [$type, $binding] = $this->typeWithRequiredField();
        $category = Category::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'onec_guid' => (string) Str::uuid(),
            'name' => 'Complete category',
        ]);
        $brand = $this->brandFixture($this->workspace, 'Complete brand');

        $product = Product::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'onec_guid' => (string) Str::uuid(),
            'sku' => 'QUALITY-BLOCK-GREEN',
            'name' => 'Complete quality product',
            'category_id' => $category->id,
            'brand_id' => $brand->id,
            'description' => 'Complete body',
            'images' => json_encode(['https://cdn.example.test/quality.jpg'], JSON_THROW_ON_ERROR),
            'is_active' => true,
        ]);
        $product->forceFill(['product_type_id' => $type->id])->save();

        ProductFieldValue::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'product_id' => $product->id,
            'field_binding_id' => $binding->id,
            'value_text' => 'cotton',
        ]);

        $summary = app(ProductListDataStateService::class)
            ->summarizeForProducts(collect([$product->fresh()]))[(int) $product->id];

        $this->assertSame('green', $summary->band);
        $this->assertSame([], $summary->missing);

        Livewire::actingAs($this->admin)
            ->test(EditProduct::class, ['record' => $product->getRouteKey()])
            ->assertSee('Усе заповнено')
            ->assertSee('100%')
            ->assertDontSee('bp-product-quality-goto');
    }

    #[Test]
    public function quality_block_uses_workspace_scoped_product_and_ignores_foreign_workspace_types(): void
    {
        $foreignWorkspace = Workspace::query()->create(['name' => 'Foreign quality workspace']);
        [$foreignType] = $this->typeWithRequiredField($foreignWorkspace);

        [$type, $binding] = $this->typeWithRequiredField($this->workspace);
        $product = Product::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'onec_guid' => (string) Str::uuid(),
            'sku' => 'QUALITY-ISO',
            'name' => 'Isolation quality product',
            'category_id' => null,
            'is_active' => true,
        ]);
        $product->forceFill(['product_type_id' => $type->id])->save();

        $summary = app(ProductListDataStateService::class)
            ->summarizeForProducts(collect([$product->fresh()]))[(int) $product->id];

        Livewire::actingAs($this->admin)
            ->test(EditProduct::class, ['record' => $product->getRouteKey()])
            ->assertSee($summary->percentage.'%', false)
            ->assertSee('Тканина')
            ->assertSeeHtml('href="#bp-product-field-category_id"')
            ->assertDontSee($foreignType->code);
    }

    /** @return array{0: ProductType, 1: FieldBinding} */
    private function typeWithRequiredField(?Workspace $workspace = null): array
    {
        $workspace ??= $this->workspace;
        $type = ProductType::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'code' => 'quality_type_'.Str::lower(Str::random(6)),
            'localized_labels' => ['uk' => 'Quality type'],
            'status' => 'active',
            'is_default' => false,
            'structure_revision' => 1,
        ]);
        $group = AttributeGroup::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'code' => 'quality_group',
            'localized_labels' => ['uk' => 'Група'],
            'status' => 'active',
        ]);
        $placement = ProductTypeGroupPlacement::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'product_type_id' => $type->id,
            'attribute_group_id' => $group->id,
            'sort_order' => 100,
            'is_optional' => false,
            'default_active' => true,
        ]);
        $definition = FieldDefinition::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'code' => 'fabric_quality_'.Str::lower(Str::random(4)),
            'data_type' => AttributeDataType::Text,
            'scope' => AttributeScope::WorkspaceCustom,
            'localized_labels' => ['uk' => 'Тканина'],
            'validation_rules' => null,
            'is_localizable' => false,
            'is_multi_value' => false,
            'status' => AttributeStatus::Active,
        ]);
        $binding = FieldBinding::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'field_definition_id' => $definition->id,
            'object_type' => FieldObjectType::Product,
            'storage_type' => AttributeStorageType::Dynamic,
            'storage_path' => null,
            'field_group' => 'characteristics',
            'is_required' => false,
            'is_filterable' => false,
            'is_sortable' => false,
            'visibility_settings' => ['admin' => true, 'b2b' => true, 'channels' => []],
            'sort_order' => 100,
            'status' => AttributeStatus::Active,
        ]);
        ProductTypeFieldPlacement::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'product_type_id' => $type->id,
            'product_type_group_placement_id' => $placement->id,
            'field_binding_id' => $binding->id,
            'sort_order' => 100,
            'required_for_completeness' => true,
        ]);

        return [$type, $binding];
    }
}
