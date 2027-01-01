<?php

namespace Tests\Feature;

use App\Enums\AttributeDataType;
use App\Enums\AttributeScope;
use App\Enums\AttributeStatus;
use App\Enums\AttributeStorageType;
use App\Enums\FieldObjectType;
use App\Enums\UserRole;
use App\Filament\Resources\ProductResource\Pages\EditProduct;
use App\Models\FieldBinding;
use App\Models\FieldDefinition;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Catalog\ProductVariantStructureService;
use App\Support\Workspace\WorkspacePermissions;
use Database\Seeders\WorkspaceRbacPermissionSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\InteractsWithWorkspaceRbac;
use Tests\TestCase;

class F2VariantIdentityEditProductTest extends TestCase
{
    use InteractsWithWorkspaceRbac;
    use RefreshDatabase;

    private Workspace $workspace;

    private User $actor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(WorkspaceRbacPermissionSeeder::class);
        $this->workspace = $this->defaultWorkspace();
        $this->actor = User::factory()->create(['role' => UserRole::Admin]);
        $membership = $this->makeWorkspaceMembership($this->workspace, $this->actor);
        $role = $this->createRoleWithPermissions($this->workspace->id, 'F2 variant identity editor', [
            WorkspacePermissions::MANAGE_PRODUCTS,
            WorkspacePermissions::MANAGE_PRODUCT_STRUCTURE,
        ]);
        $this->assignRoleToMembership($membership, $role);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    #[Test]
    public function manual_multi_variant_edit_page_exposes_change_identity_action_per_row(): void
    {
        [$product, $variants] = $this->manualProductWithTwoVariants();

        $identityAction = TestAction::make('edit_variant_identity')->schemaComponent('product_variant_row_actions');

        $component = Livewire::actingAs($this->actor)
            ->test(EditProduct::class, ['record' => $product->getRouteKey()]);

        $html = $component->html();
        $this->assertSame(
            2,
            substr_count($html, 'Змінити</button>'),
            'Each variant row should render a «Змінити» button when edit_variant_identity is reachable from the schema.',
        );

        $component
            ->mountAction($identityAction, ['variant_id' => $variants[0]->id])
            ->assertActionMounted($identityAction)
            ->unmountAction()
            ->mountAction($identityAction, ['variant_id' => $variants[1]->id])
            ->assertActionMounted($identityAction)
            ->unmountAction();

        $newSku = 'F2-VAR-'.$variants[0]->id.'-'.Str::lower(Str::random(6));
        $component
            ->callAction($identityAction, [
                'variant_id' => $variants[0]->id,
                'sku' => $newSku,
                'gtin' => '5901234123457',
            ], ['variant_id' => $variants[0]->id])
            ->assertNotified();

        $this->assertSame($newSku, $variants[0]->fresh()->sku);
        $this->assertSame('5901234123457', $variants[0]->fresh()->barcode_ean);

        Product::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'onec_guid' => null,
            'sku' => 'DUPLICATE-SKU-BLOCK',
            'name' => 'Other manual product',
            'is_active' => true,
        ]);

        Livewire::actingAs($this->actor)
            ->test(EditProduct::class, ['record' => $product->getRouteKey()])
            ->callAction($identityAction, [
                'variant_id' => $variants[1]->id,
                'sku' => 'DUPLICATE-SKU-BLOCK',
                'gtin' => null,
            ], ['variant_id' => $variants[1]->id])
            ->assertNotified();
    }

    /**
     * @return array{0: Product, 1: list<ProductVariant>}
     */
    private function manualProductWithTwoVariants(): array
    {
        $product = Product::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'onec_guid' => null,
            'sku' => null,
            'name' => 'F2 manual variants',
            'is_active' => true,
        ]);
        ProductVariant::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'product_id' => $product->id,
            'onec_guid' => null,
            'sku' => 'F2-V-BASE',
            'barcode_ean' => null,
            'attributes' => [],
            'is_active' => true,
        ]);

        $color = $this->selectVariantBinding('f2_color_axis', 'Колір', ['black' => 'Чорний', 'white' => 'Білий']);
        $variants = app(ProductVariantStructureService::class)->promoteSimple(
            $this->actor,
            $this->workspace,
            $product,
            $color->id,
            'black',
            ['white'],
        )->values()->all();

        $this->assertCount(2, $variants);

        return [$product->fresh(), $variants];
    }

    /** @param array<string,string> $options */
    private function selectVariantBinding(string $code, string $label, array $options): FieldBinding
    {
        $definition = FieldDefinition::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'code' => $code,
            'data_type' => AttributeDataType::Select,
            'scope' => AttributeScope::WorkspaceCustom,
            'localized_labels' => ['uk' => $label],
            'validation_rules' => [
                'options' => collect($options)->map(fn (string $optionLabel, string $optionCode): array => [
                    'code' => $optionCode,
                    'labels' => ['uk' => $optionLabel],
                ])->values()->all(),
            ],
            'is_localizable' => false,
            'is_multi_value' => false,
            'status' => AttributeStatus::Active,
        ]);

        return FieldBinding::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'field_definition_id' => $definition->id,
            'object_type' => FieldObjectType::ProductVariant,
            'storage_type' => AttributeStorageType::Dynamic,
            'storage_path' => null,
            'field_group' => 'characteristics',
            'is_required' => false,
            'is_filterable' => true,
            'is_sortable' => false,
            'visibility_settings' => ['admin' => true, 'b2b' => true, 'channels' => []],
            'sort_order' => 100,
            'status' => AttributeStatus::Active,
        ]);
    }
}
