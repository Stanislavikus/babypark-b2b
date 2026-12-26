<?php

namespace Tests\Feature;

use App\Enums\AttributeDataType;
use App\Enums\AttributeScope;
use App\Enums\AttributeStatus;
use App\Enums\AttributeStorageType;
use App\Enums\FieldObjectType;
use App\Enums\UserRole;
use App\Filament\Resources\ProductResource\Pages\ListProducts;
use App\Models\AttributeGroup;
use App\Models\Category;
use App\Models\FieldBinding;
use App\Models\FieldDefinition;
use App\Models\Product;
use App\Models\ProductFieldValue;
use App\Models\ProductType;
use App\Models\ProductTypeFieldPlacement;
use App\Models\ProductTypeGroupPlacement;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Catalog\ProductListDataStateService;
use App\Support\Catalog\ProductListDataStateSummary;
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

class ListProductsDataStateColumnTest extends TestCase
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
            'name' => 'Data State List Admin',
            'email' => 'data-state-list@babypark.ua',
            'password' => 'password',
            'role' => UserRole::Admin,
            'is_active' => true,
        ]);

        $membership = $this->makeWorkspaceMembership($this->workspace, $this->admin);
        $role = $this->createRoleWithPermissions($this->workspace->id, 'Data state list editor', [
            WorkspacePermissions::MANAGE_PRODUCTS,
        ]);
        $this->assignRoleToMembership($membership, $role);

        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    #[Test]
    public function data_state_column_renders_red_yellow_and_green_on_mixed_type_page(): void
    {
        $category = Category::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'onec_guid' => (string) Str::uuid(),
            'name' => 'Data State Category',
        ]);
        $brand = $this->brandFixture($this->workspace, 'Data State Brand');

        [$typeRed, $bindingRed] = $this->productTypeWithRequiredField('ds_red_type');
        [$typeYellow, $bindingYellow] = $this->productTypeWithRequiredField('ds_yellow_type');
        [$typeGreen, $bindingGreen] = $this->productTypeWithRequiredField('ds_green_type');

        $red = $this->createProduct($typeRed, [
            'sku' => 'DATASTATE-COL-RED',
            'name' => 'DATASTATE Red Product',
            'category_id' => null,
        ]);

        $yellow = $this->createProduct($typeYellow, [
            'sku' => 'DATASTATE-COL-YEL',
            'name' => 'DATASTATE Yellow Product',
            'category_id' => $category->id,
            'brand_id' => null,
            'description' => null,
        ]);
        ProductFieldValue::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'product_id' => $yellow->id,
            'field_binding_id' => $bindingYellow->id,
            'value_text' => 'filled',
        ]);

        $green = $this->createProduct($typeGreen, [
            'sku' => 'DATASTATE-COL-GRN',
            'name' => 'DATASTATE Green Product',
            'category_id' => $category->id,
            'brand_id' => $brand->id,
            'description' => 'Complete description',
            'images' => json_encode(['https://cdn.example.test/data-state-green.jpg'], JSON_THROW_ON_ERROR),
        ]);
        ProductFieldValue::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'product_id' => $green->id,
            'field_binding_id' => $bindingGreen->id,
            'value_text' => 'filled',
        ]);

        $component = Livewire::actingAs($this->admin)
            ->test(ListProducts::class)
            ->searchTable('DATASTATE-COL')
            ->assertCanRenderTableColumn('data_state');

        foreach ([$red, $yellow, $green] as $product) {
            $component->assertTableColumnFormattedStateSet(
                'data_state',
                $this->formattedDataStateLabel($product->fresh()),
                $product->fresh(),
            );
        }
    }

    private function formattedDataStateLabel(Product $product): string
    {
        $summary = app(ProductListDataStateService::class)
            ->summarizeForProducts(collect([$product]))[(int) $product->id];

        return $this->formatSummaryForColumn($summary);
    }

    private function formatSummaryForColumn(ProductListDataStateSummary $summary): string
    {
        $indicator = match (true) {
            $summary->redIssueCount > 0 => ' 🔴'.$summary->redIssueCount,
            $summary->yellowIssueCount > 0 => ' 🟡'.$summary->yellowIssueCount,
            default => '',
        };

        return $summary->percentage.'%'.$indicator;
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function createProduct(ProductType $type, array $overrides = []): Product
    {
        $product = Product::withoutWorkspaceScope()->create(array_merge([
            'workspace_id' => $this->workspace->id,
            'onec_guid' => (string) Str::uuid(),
            'sku' => 'DS-'.Str::upper(Str::random(8)),
            'name' => 'Data State Product',
            'is_active' => true,
        ], $overrides));
        $product->forceFill(['product_type_id' => $type->id])->save();

        return $product->refresh();
    }

    /** @return array{0: ProductType, 1: FieldBinding} */
    private function productTypeWithRequiredField(string $codePrefix): array
    {
        $type = ProductType::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'code' => $codePrefix.'_'.Str::lower(Str::random(6)),
            'localized_labels' => ['uk' => 'Type '.$codePrefix],
            'status' => 'active',
            'is_default' => false,
            'structure_revision' => 1,
        ]);
        $group = AttributeGroup::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'code' => $codePrefix.'_group',
            'localized_labels' => ['uk' => 'Group'],
            'status' => 'active',
        ]);
        $placement = ProductTypeGroupPlacement::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'product_type_id' => $type->id,
            'attribute_group_id' => $group->id,
            'sort_order' => 100,
            'is_optional' => false,
            'default_active' => true,
        ]);
        $binding = FieldBinding::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'field_definition_id' => FieldDefinition::withoutWorkspaceScope()->create([
                'workspace_id' => $this->workspace->id,
                'code' => $codePrefix.'_field_'.Str::lower(Str::random(4)),
                'data_type' => AttributeDataType::Text,
                'scope' => AttributeScope::WorkspaceCustom,
                'localized_labels' => ['uk' => 'Required field'],
                'validation_rules' => null,
                'is_localizable' => false,
                'is_multi_value' => false,
                'status' => AttributeStatus::Active,
            ])->id,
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
            'workspace_id' => $this->workspace->id,
            'product_type_id' => $type->id,
            'product_type_group_placement_id' => $placement->id,
            'field_binding_id' => $binding->id,
            'sort_order' => 100,
            'required_for_completeness' => true,
        ]);

        return [$type, $binding];
    }
}
