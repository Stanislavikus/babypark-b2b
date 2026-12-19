<?php

namespace Tests\Feature;

use App\Enums\AttributeDataType;
use App\Enums\AttributeScope;
use App\Enums\AttributeStatus;
use App\Enums\AttributeStorageType;
use App\Enums\FieldObjectType;
use App\Enums\UserRole;
use App\Filament\Resources\ProductResource\Pages\CreateProduct;
use App\Filament\Resources\ProductResource\Pages\EditProduct;
use App\Models\AttributeGroup;
use App\Models\FieldBinding;
use App\Models\FieldDefinition;
use App\Models\Product;
use App\Models\ProductType;
use App\Models\ProductTypeFieldPlacement;
use App\Models\ProductTypeGroupPlacement;
use App\Models\ProductVariant;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Fields\ProductFieldValidation;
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

class F1ProductFieldLimitsTest extends TestCase
{
    use InteractsWithWorkspaceRbac;
    use RefreshDatabase;

    private Workspace $workspace;

    private User $editor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(WorkspaceRbacPermissionSeeder::class);
        $this->workspace = $this->defaultWorkspace();
        $this->editor = User::query()->create([
            'name' => 'F1 limits editor',
            'email' => 'f1-limits@babypark.ua',
            'password' => 'password',
            'role' => UserRole::Admin,
            'is_active' => true,
        ]);
        $membership = $this->makeWorkspaceMembership($this->workspace, $this->editor);
        $role = $this->createRoleWithPermissions(
            $this->workspace->id,
            'F1 product editor',
            [WorkspacePermissions::MANAGE_PRODUCTS],
        );
        $this->assignRoleToMembership($membership, $role);

        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    #[Test]
    public function product_scalar_validation_rejects_out_of_range_values(): void
    {
        $name256 = str_repeat('а', 256);
        $this->assertTrue(ProductFieldValidation::make(['name' => $name256], 'name')->fails());

        $sku65 = str_repeat('S', 65);
        $this->assertFalse(ProductFieldValidation::make(['sku' => $sku65], 'sku')->fails());
        $this->assertTrue(ProductFieldValidation::make(['sku' => str_repeat('S', 256)], 'sku')->fails());

        $this->assertTrue(ProductFieldValidation::make(['meta_title' => str_repeat('t', 71)], 'meta_title')->fails());
        $this->assertFalse(ProductFieldValidation::make(['meta_description' => str_repeat('d', 255)], 'meta_description')->fails());
        $this->assertTrue(ProductFieldValidation::make(['meta_description' => str_repeat('d', 256)], 'meta_description')->fails());
    }

    #[Test]
    public function barcode_ean_checksum_validates_only_when_value_changes(): void
    {
        $valid = '4006381333931';
        $invalidChecksum = '4006381333932';

        $this->assertFalse(ProductFieldValidation::make(
            ['barcode_ean' => $invalidChecksum],
            'barcode_ean',
            $invalidChecksum,
        )->fails());

        $this->assertTrue(ProductFieldValidation::make(
            ['barcode_ean' => $invalidChecksum],
            'barcode_ean',
            $valid,
        )->fails());

        $this->assertFalse(ProductFieldValidation::make(
            ['barcode_ean' => $valid],
            'barcode_ean',
            $invalidChecksum,
        )->fails());

        $this->assertTrue(ProductFieldValidation::make(
            ['barcode_ean' => $invalidChecksum],
            'barcode_ean',
            null,
        )->fails());

        $this->assertFalse(ProductFieldValidation::make(
            ['barcode_ean' => ''],
            'barcode_ean',
            $invalidChecksum,
        )->fails());

        $this->assertTrue(ProductFieldValidation::make(
            ['barcode_ean' => '1234567'],
            'barcode_ean',
            '1234567',
        )->fails());

        $this->assertTrue(ProductFieldValidation::make(
            ['barcode_ean' => '12ab5678'],
            'barcode_ean',
            '12ab5678',
        )->fails());
    }

    #[Test]
    public function barcode_ean_form_scenarios_on_edit_and_create_pages(): void
    {
        $valid = '4006381333931';
        $invalidChecksum = '4006381333932';

        $withValidEan = $this->createBareProduct(['barcode_ean' => $valid]);
        Livewire::actingAs($this->editor)
            ->test(EditProduct::class, ['record' => $withValidEan->getRouteKey()])
            ->fillForm(['barcode_ean' => $invalidChecksum])
            ->call('save')
            ->assertHasFormErrors(['barcode_ean']);

        $withInvalidChecksum = $this->createBareProduct(['barcode_ean' => $invalidChecksum, 'name' => 'B2BTEST bad ean']);
        Livewire::actingAs($this->editor)
            ->test(EditProduct::class, ['record' => $withInvalidChecksum->getRouteKey()])
            ->fillForm(['name' => 'B2BTEST bad ean updated'])
            ->call('save')
            ->assertHasNoFormErrors();

        Livewire::actingAs($this->editor)
            ->test(EditProduct::class, ['record' => $withInvalidChecksum->getRouteKey()])
            ->fillForm(['barcode_ean' => $valid])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertSame($valid, $withInvalidChecksum->fresh()->barcode_ean);

        Livewire::actingAs($this->editor)
            ->test(CreateProduct::class)
            ->fillForm([
                'name' => 'B2BTEST new invalid ean',
                'barcode_ean' => $invalidChecksum,
            ])
            ->call('create')
            ->assertHasFormErrors(['barcode_ean']);

        $emptyEanProduct = $this->createBareProduct(['barcode_ean' => $valid]);
        Livewire::actingAs($this->editor)
            ->test(EditProduct::class, ['record' => $emptyEanProduct->getRouteKey()])
            ->fillForm(['barcode_ean' => ''])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertNull($emptyEanProduct->fresh()->barcode_ean);

        Livewire::actingAs($this->editor)
            ->test(EditProduct::class, ['record' => $withInvalidChecksum->getRouteKey()])
            ->fillForm(['barcode_ean' => '1234567'])
            ->call('save')
            ->assertHasFormErrors(['barcode_ean']);

        Livewire::actingAs($this->editor)
            ->test(EditProduct::class, ['record' => $withInvalidChecksum->getRouteKey()])
            ->fillForm(['barcode_ean' => '12ab5678'])
            ->call('save')
            ->assertHasFormErrors(['barcode_ean']);
    }

    #[Test]
    public function workspace_field_editor_shows_helper_text_and_character_counter_together(): void
    {
        [$product, $requiredTextBinding, $longBinding] = $this->workspaceHelperAndCounterFixtures();

        Livewire::actingAs($this->editor)
            ->test(EditProduct::class, ['record' => $product->getRouteKey()])
            ->mountAction(TestAction::make('edit_product_fields')->schemaComponent('product_characteristics_actions'))
            ->assertMountedActionModalSee('Обов’язкове для повноти даних')
            ->assertMountedActionModalSee('Залишилось')
            ->assertMountedActionModalSee('Пояснення для довгого текстового поля');
    }

    #[Test]
    public function meta_fields_persist_through_edit_form_and_empty_becomes_null(): void
    {
        $product = $this->createBareProduct();

        Livewire::actingAs($this->editor)
            ->test(EditProduct::class, ['record' => $product->getRouteKey()])
            ->fillForm([
                'meta_title' => 'Тестовий SEO заголовок',
                'meta_description' => 'Короткий meta опис',
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $product->refresh();
        $this->assertSame('Тестовий SEO заголовок', $product->meta_title);
        $this->assertSame('Короткий meta опис', $product->meta_description);

        Livewire::actingAs($this->editor)
            ->test(EditProduct::class, ['record' => $product->getRouteKey()])
            ->fillForm([
                'meta_title' => '',
                'meta_description' => '',
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $product->refresh();
        $this->assertNull($product->meta_title);
        $this->assertNull($product->meta_description);
    }

    #[Test]
    public function edit_product_page_renders_character_counters(): void
    {
        $product = $this->createBareProduct();

        Livewire::actingAs($this->editor)
            ->test(EditProduct::class, ['record' => $product->getRouteKey()])
            ->assertSee('Залишилось')
            ->assertSee('знаків');
    }

    #[Test]
    public function edit_product_page_rich_counter_markup_observes_wrapper_and_retries_initial_count(): void
    {
        $description = '<p>'.str_repeat('а', 66).'</p>';
        $product = $this->createBareProduct(['description' => $description]);

        $html = Livewire::actingAs($this->editor)
            ->test(EditProduct::class, ['record' => $product->getRouteKey()])
            ->html();

        $this->assertStringContainsString(
            'observer.observe(wrapper, { childList: true, subtree: true, characterData: true })',
            $html,
        );
        $this->assertStringContainsString('[100, 300, 800].forEach((delay) => {', $html);
        $this->assertStringContainsString('setTimeout(() => update(), delay);', $html);
    }

    #[Test]
    public function workspace_text_field_rejects_256_characters_and_long_text_rejects_65536(): void
    {
        [$product, $textBinding, $longBinding] = $this->workspaceTextFixtures();

        Livewire::actingAs($this->editor)
            ->test(EditProduct::class, ['record' => $product->getRouteKey()])
            ->mountAction(TestAction::make('edit_product_fields')->schemaComponent('product_characteristics_actions'))
            ->setActionData([
                'values' => [
                    'product' => [
                        $textBinding->id => str_repeat('т', 256),
                    ],
                ],
            ])
            ->callMountedAction()
            ->assertHasActionErrors();

        Livewire::actingAs($this->editor)
            ->test(EditProduct::class, ['record' => $product->getRouteKey()])
            ->mountAction(TestAction::make('edit_product_fields')->schemaComponent('product_characteristics_actions'))
            ->setActionData([
                'values' => [
                    'product' => [
                        $longBinding->id => str_repeat('д', 65_536),
                    ],
                ],
            ])
            ->callMountedAction()
            ->assertHasActionErrors();
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function createBareProduct(array $overrides = []): Product
    {
        $product = Product::withoutWorkspaceScope()->create(array_merge([
            'workspace_id' => $this->workspace->id,
            'onec_guid' => null,
            'sku' => 'B2BTEST-F1-'.Str::upper(Str::random(4)),
            'name' => 'B2BTEST F1 limits',
            'is_active' => true,
        ], $overrides));
        ProductVariant::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'product_id' => $product->id,
            'onec_guid' => null,
            'sku' => 'B2BTEST-F1-V1-'.Str::upper(Str::random(4)),
            'is_active' => true,
        ]);

        return $product;
    }

    /**
     * @return array{Product, FieldBinding, FieldBinding}
     */
    private function workspaceTextFixtures(): array
    {
        $type = ProductType::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'code' => 'f1-text-type-'.Str::lower(Str::random(6)),
            'localized_labels' => ['uk' => 'F1 text type'],
            'status' => 'active',
            'is_default' => false,
            'structure_revision' => 1,
        ]);
        $group = AttributeGroup::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'code' => 'f1-text-group-'.Str::lower(Str::random(6)),
            'localized_labels' => ['uk' => 'Текстові поля'],
            'status' => 'active',
        ]);
        $groupPlacement = ProductTypeGroupPlacement::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'product_type_id' => $type->id,
            'attribute_group_id' => $group->id,
            'sort_order' => 100,
            'is_optional' => false,
            'default_active' => true,
        ]);

        $textBinding = $this->binding('f1_short_text', 'Короткий текст', AttributeDataType::Text);
        $longBinding = $this->binding('f1_long_text', 'Довгий текст', AttributeDataType::LongText);

        foreach ([[$textBinding, 100], [$longBinding, 110]] as [$binding, $sort]) {
            ProductTypeFieldPlacement::withoutWorkspaceScope()->create([
                'workspace_id' => $this->workspace->id,
                'product_type_id' => $type->id,
                'product_type_group_placement_id' => $groupPlacement->id,
                'field_binding_id' => $binding->id,
                'sort_order' => $sort,
                'required_for_completeness' => false,
            ]);
        }

        $product = Product::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'onec_guid' => null,
            'sku' => 'B2BTEST-F1-TXT',
            'name' => 'B2BTEST text limits',
            'is_active' => true,
        ]);
        $product->forceFill(['product_type_id' => $type->id])->save();
        ProductVariant::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'product_id' => $product->id,
            'onec_guid' => null,
            'sku' => 'B2BTEST-F1-TXT-V1',
            'is_active' => true,
        ]);

        return [$product, $textBinding, $longBinding];
    }

    /**
     * @return array{Product, FieldBinding, FieldBinding}
     */
    private function workspaceHelperAndCounterFixtures(): array
    {
        $type = ProductType::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'code' => 'f1-helper-type-'.Str::lower(Str::random(6)),
            'localized_labels' => ['uk' => 'F1 helper type'],
            'status' => 'active',
            'is_default' => false,
            'structure_revision' => 1,
        ]);
        $group = AttributeGroup::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'code' => 'f1-helper-group-'.Str::lower(Str::random(6)),
            'localized_labels' => ['uk' => 'Підказки'],
            'status' => 'active',
        ]);
        $groupPlacement = ProductTypeGroupPlacement::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'product_type_id' => $type->id,
            'attribute_group_id' => $group->id,
            'sort_order' => 100,
            'is_optional' => false,
            'default_active' => true,
        ]);

        $requiredTextBinding = $this->binding('f1_required_text', 'Обов’язковий текст', AttributeDataType::Text);
        $longBinding = $this->binding(
            'f1_described_long',
            'Довгий текст з описом',
            AttributeDataType::LongText,
            description: 'Пояснення для довгого текстового поля',
        );

        ProductTypeFieldPlacement::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'product_type_id' => $type->id,
            'product_type_group_placement_id' => $groupPlacement->id,
            'field_binding_id' => $requiredTextBinding->id,
            'sort_order' => 100,
            'required_for_completeness' => true,
        ]);
        ProductTypeFieldPlacement::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'product_type_id' => $type->id,
            'product_type_group_placement_id' => $groupPlacement->id,
            'field_binding_id' => $longBinding->id,
            'sort_order' => 110,
            'required_for_completeness' => false,
        ]);

        $product = Product::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'onec_guid' => null,
            'sku' => 'B2BTEST-F1-HELP',
            'name' => 'B2BTEST helper counter',
            'is_active' => true,
        ]);
        $product->forceFill(['product_type_id' => $type->id])->save();
        ProductVariant::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'product_id' => $product->id,
            'onec_guid' => null,
            'sku' => 'B2BTEST-F1-HELP-V1',
            'is_active' => true,
        ]);

        return [$product, $requiredTextBinding, $longBinding];
    }

    private function binding(
        string $code,
        string $label,
        AttributeDataType $dataType,
        ?string $description = null,
    ): FieldBinding {
        $definition = FieldDefinition::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'code' => $code.'-'.Str::lower(Str::random(4)),
            'data_type' => $dataType,
            'scope' => AttributeScope::WorkspaceCustom,
            'localized_labels' => ['uk' => $label],
            'description' => $description,
            'validation_rules' => null,
            'is_localizable' => false,
            'is_multi_value' => false,
            'status' => AttributeStatus::Active,
        ]);

        return FieldBinding::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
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
    }
}
