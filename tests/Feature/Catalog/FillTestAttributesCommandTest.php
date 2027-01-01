<?php

namespace Tests\Feature\Catalog;

use App\Console\Commands\FillTestAttributesCommand;
use App\Enums\AttributeDataType;
use App\Enums\AttributeScope;
use App\Enums\AttributeStatus;
use App\Enums\AttributeStorageType;
use App\Enums\FieldObjectType;
use App\Models\AdobeProductAttributeSet;
use App\Models\AdobeProductAttributeSetOverride;
use App\Models\AttributeGroup;
use App\Models\Category;
use App\Models\ConnectorCategoryMapping;
use App\Models\FieldBinding;
use App\Models\FieldDefinition;
use App\Models\Product;
use App\Models\ProductFieldValue;
use App\Models\ProductType;
use App\Models\ProductTypeFieldPlacement;
use App\Models\ProductTypeGroupPlacement;
use App\Models\ProductVariant;
use App\Services\Connectors\ConnectorDiscoverySourceResolver;
use Database\Seeders\ConnectorFoundationSeeder;
use Database\Seeders\FieldDefinitionSeeder;
use Database\Seeders\WorkspaceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\CreatesConnectorAccountFixtures;
use Tests\TestCase;

final class FillTestAttributesCommandTest extends TestCase
{
    use CreatesConnectorAccountFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([WorkspaceSeeder::class, FieldDefinitionSeeder::class, ConnectorFoundationSeeder::class]);
    }

    #[Test]
    public function dry_run_prints_counts_without_writing(): void
    {
        $fixture = $this->productFixture();

        $this->artisan(FillTestAttributesCommand::class, [
            '--set' => 'Strollers',
            '--sku-prefix' => 'B2BTEST-',
            '--dry-run' => true,
        ])
            ->expectsOutputToContain('products_found=1')
            ->expectsOutputToContain('products_changed=1')
            ->assertSuccessful();

        $this->assertDatabaseMissing('product_field_values', [
            'product_id' => $fixture['product']->id,
        ]);
    }

    #[Test]
    public function dry_run_reports_fields_unfillable_for_select_without_options(): void
    {
        $this->productFixtureWithSelectOptions(null);

        $this->artisan(FillTestAttributesCommand::class, [
            '--set' => 'Strollers',
            '--sku-prefix' => 'B2BTEST-',
            '--dry-run' => true,
        ])
            ->expectsOutputToContain('fields_unfillable=1')
            ->assertSuccessful();
    }

    #[Test]
    public function apply_persists_required_field_types_via_governed_writer_and_second_apply_is_noop(): void
    {
        $fixture = $this->multiTypeRequiredFixture();

        $this->artisan(FillTestAttributesCommand::class, [
            '--set' => 'FillTypesSet',
            '--sku-prefix' => 'B2BFILL-',
            '--apply' => true,
        ])->assertSuccessful();

        $product = $fixture['product'];
        foreach ($fixture['bindings'] as $binding) {
            $this->assertNotNull(ProductFieldValue::withoutWorkspaceScope()
                ->where('product_id', $product->id)
                ->where('field_binding_id', $binding->id)
                ->first());
        }

        $this->artisan(FillTestAttributesCommand::class, [
            '--set' => 'FillTypesSet',
            '--sku-prefix' => 'B2BFILL-',
            '--apply' => true,
        ])
            ->expectsOutputToContain('products_changed=0')
            ->assertSuccessful();
    }

    #[Test]
    public function apply_fills_only_matching_set_and_prefix_and_preserves_existing_values(): void
    {
        $fixture = $this->productFixture();
        $binding = $fixture['binding'];

        ProductFieldValue::withoutWorkspaceScope()->create([
            'workspace_id' => $fixture['product']->workspace_id,
            'product_id' => $fixture['product']->id,
            'field_binding_id' => $binding->id,
            'value_text' => 'Існуюче',
        ]);

        $this->artisan(FillTestAttributesCommand::class, [
            '--set' => 'Strollers',
            '--sku-prefix' => 'B2BTEST-',
            '--apply' => true,
        ])->assertSuccessful();

        $this->assertSame('Існуюче', ProductFieldValue::withoutWorkspaceScope()
            ->where('product_id', $fixture['product']->id)
            ->where('field_binding_id', $binding->id)
            ->value('value_text'));

        $output = Artisan::output();
        $this->assertStringNotContainsString('B2BTEST-', $output);
        $this->assertStringNotContainsString('Існуюче', $output);
    }

    /**
     * @return array{product: Product, binding: FieldBinding}
     */
    private function productFixture(): array
    {
        $account = $this->createConnectorAccount();
        $workspaceId = $account->workspace_id;
        $source = app(ConnectorDiscoverySourceResolver::class)->resolve($account);

        $set = AdobeProductAttributeSet::withoutWorkspaceScope()->create([
            'workspace_id' => $workspaceId,
            'connector_account_id' => $account->id,
            'connector_schema_source_id' => $source->id,
            'provider_attribute_set_id' => 10,
            'name' => 'Strollers',
            'first_seen_at' => now(),
            'last_seen_at' => now(),
        ]);

        $productType = ProductType::withoutWorkspaceScope()->create([
            'workspace_id' => $workspaceId,
            'code' => 'mg_type_strollers',
            'localized_labels' => ['uk' => 'Strollers'],
            'status' => 'active',
            'is_default' => false,
            'structure_revision' => 1,
        ]);

        $definition = FieldDefinition::withoutWorkspaceScope()->create([
            'workspace_id' => $workspaceId,
            'code' => 'mg_c_required_test',
            'data_type' => AttributeDataType::Text,
            'scope' => AttributeScope::WorkspaceCustom,
            'localized_labels' => ['uk' => 'Обов뿯ʽязкове'],
            'description' => null,
            'validation_rules' => null,
            'is_localizable' => false,
            'is_multi_value' => false,
            'status' => AttributeStatus::Active,
        ]);

        $binding = FieldBinding::withoutWorkspaceScope()->create([
            'workspace_id' => $workspaceId,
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

        $group = AttributeGroup::withoutWorkspaceScope()->firstOrCreate(
            [
                'workspace_id' => $workspaceId,
                'code' => 'characteristics',
            ],
            [
                'localized_labels' => ['uk' => 'Характеристики'],
                'status' => 'active',
            ],
        );

        $groupPlacement = ProductTypeGroupPlacement::withoutWorkspaceScope()->create([
            'workspace_id' => $workspaceId,
            'product_type_id' => $productType->id,
            'attribute_group_id' => $group->id,
            'sort_order' => 100,
            'is_optional' => false,
            'default_active' => true,
        ]);

        ProductTypeFieldPlacement::withoutWorkspaceScope()->create([
            'workspace_id' => $workspaceId,
            'product_type_id' => $productType->id,
            'product_type_group_placement_id' => $groupPlacement->id,
            'field_binding_id' => $binding->id,
            'sort_order' => 100,
            'required_for_completeness' => true,
        ]);

        $category = Category::withoutWorkspaceScope()->create([
            'workspace_id' => $workspaceId,
            'name' => 'Тестова категорія',
            'slug' => 'test-cat-'.Str::random(4),
            'is_active' => true,
        ]);

        $product = Product::withoutWorkspaceScope()->create([
            'workspace_id' => $workspaceId,
            'onec_guid' => (string) Str::uuid(),
            'sku' => 'B2BTEST-parent',
            'name' => 'Тестовий товар',
            'product_type_id' => $productType->id,
            'category_id' => $category->id,
            'is_active' => true,
        ]);

        ConnectorCategoryMapping::withoutWorkspaceScope()->create([
            'workspace_id' => $workspaceId,
            'connector_account_id' => $account->id,
            'category_id' => $category->id,
            'external_category_id' => '10',
            'adobe_product_attribute_set_id' => $set->id,
        ]);

        ProductVariant::withoutWorkspaceScope()->create([
            'workspace_id' => $workspaceId,
            'product_id' => $product->id,
            'sku' => 'B2BTEST-001',
            'is_active' => true,
        ]);

        AdobeProductAttributeSetOverride::withoutWorkspaceScope()->create([
            'workspace_id' => $workspaceId,
            'connector_account_id' => $account->id,
            'product_id' => $product->id,
            'adobe_product_attribute_set_id' => $set->id,
        ]);

        return ['product' => $product, 'binding' => $binding];
    }

    /**
     * @param  array<int, array{code: string, labels: array<string, string>}>|null  $options
     */
    private function productFixtureWithSelectOptions(?array $options): void
    {
        $account = $this->createConnectorAccount();
        $workspaceId = $account->workspace_id;
        $source = app(ConnectorDiscoverySourceResolver::class)->resolve($account);

        $set = AdobeProductAttributeSet::withoutWorkspaceScope()->create([
            'workspace_id' => $workspaceId,
            'connector_account_id' => $account->id,
            'connector_schema_source_id' => $source->id,
            'provider_attribute_set_id' => 10,
            'name' => 'Strollers',
            'first_seen_at' => now(),
            'last_seen_at' => now(),
        ]);

        $productType = ProductType::withoutWorkspaceScope()->create([
            'workspace_id' => $workspaceId,
            'code' => 'mg_type_strollers_unfill',
            'localized_labels' => ['uk' => 'Strollers'],
            'status' => 'active',
            'is_default' => false,
            'structure_revision' => 1,
        ]);

        $definition = FieldDefinition::withoutWorkspaceScope()->create([
            'workspace_id' => $workspaceId,
            'code' => 'mg_select_no_options',
            'data_type' => AttributeDataType::Select,
            'scope' => AttributeScope::WorkspaceCustom,
            'localized_labels' => ['uk' => 'Select без опцій'],
            'description' => null,
            'validation_rules' => $options === null ? null : ['options' => $options],
            'is_localizable' => false,
            'is_multi_value' => false,
            'status' => AttributeStatus::Active,
        ]);

        $this->attachRequiredProductField($workspaceId, $productType, $definition, 10);
        $this->attachClassifiedProduct($account, $set, $productType, $workspaceId, 'B2BTEST-');
    }

    /**
     * @return array{product: Product, bindings: list<FieldBinding>}
     */
    private function multiTypeRequiredFixture(): array
    {
        $account = $this->createConnectorAccount();
        $workspaceId = $account->workspace_id;
        $source = app(ConnectorDiscoverySourceResolver::class)->resolve($account);

        $set = AdobeProductAttributeSet::withoutWorkspaceScope()->create([
            'workspace_id' => $workspaceId,
            'connector_account_id' => $account->id,
            'connector_schema_source_id' => $source->id,
            'provider_attribute_set_id' => 55,
            'name' => 'FillTypesSet',
            'first_seen_at' => now(),
            'last_seen_at' => now(),
        ]);

        $productType = ProductType::withoutWorkspaceScope()->create([
            'workspace_id' => $workspaceId,
            'code' => 'mg_type_fill_types',
            'localized_labels' => ['uk' => 'FillTypesSet'],
            'status' => 'active',
            'is_default' => false,
            'structure_revision' => 1,
        ]);

        $bindings = [];
        $sort = 10;
        foreach ([
            ['code' => 'mg_fill_text', 'type' => AttributeDataType::Text, 'rules' => null],
            ['code' => 'mg_fill_select', 'type' => AttributeDataType::Select, 'rules' => ['options' => [['code' => 'opt_a', 'labels' => ['uk' => 'A']]]]],
            ['code' => 'mg_fill_decimal', 'type' => AttributeDataType::Decimal, 'rules' => null],
            ['code' => 'mg_fill_bool', 'type' => AttributeDataType::Boolean, 'rules' => null],
            ['code' => 'mg_fill_multi', 'type' => AttributeDataType::MultiSelect, 'rules' => ['options' => [['code' => 'm1', 'labels' => ['uk' => 'M1']]]]],
        ] as $spec) {
            $definition = FieldDefinition::withoutWorkspaceScope()->create([
                'workspace_id' => $workspaceId,
                'code' => $spec['code'],
                'data_type' => $spec['type'],
                'scope' => AttributeScope::WorkspaceCustom,
                'localized_labels' => ['uk' => $spec['code']],
                'description' => null,
                'validation_rules' => $spec['rules'],
                'is_localizable' => false,
                'is_multi_value' => $spec['type'] === AttributeDataType::MultiSelect,
                'status' => AttributeStatus::Active,
            ]);
            $bindings[] = $this->attachRequiredProductField($workspaceId, $productType, $definition, $sort);
            $sort += 10;
        }

        $product = $this->attachClassifiedProduct($account, $set, $productType, $workspaceId, 'B2BFILL-');

        return ['product' => $product, 'bindings' => $bindings];
    }

    private function attachRequiredProductField(
        string $workspaceId,
        ProductType $productType,
        FieldDefinition $definition,
        int $sortOrder,
    ): FieldBinding {
        $binding = FieldBinding::withoutWorkspaceScope()->create([
            'workspace_id' => $workspaceId,
            'field_definition_id' => $definition->id,
            'object_type' => FieldObjectType::Product,
            'storage_type' => AttributeStorageType::Dynamic,
            'storage_path' => null,
            'field_group' => 'characteristics',
            'is_required' => false,
            'is_filterable' => false,
            'is_sortable' => false,
            'visibility_settings' => ['admin' => true, 'b2b' => true, 'channels' => []],
            'sort_order' => $sortOrder,
            'status' => AttributeStatus::Active,
        ]);

        $group = AttributeGroup::withoutWorkspaceScope()->firstOrCreate(
            ['workspace_id' => $workspaceId, 'code' => 'characteristics'],
            ['localized_labels' => ['uk' => 'Характеристики'], 'status' => 'active'],
        );

        $groupPlacement = ProductTypeGroupPlacement::withoutWorkspaceScope()->firstOrCreate(
            [
                'workspace_id' => $workspaceId,
                'product_type_id' => $productType->id,
                'attribute_group_id' => $group->id,
            ],
            [
                'sort_order' => 100,
                'is_optional' => false,
                'default_active' => true,
            ],
        );

        ProductTypeFieldPlacement::withoutWorkspaceScope()->create([
            'workspace_id' => $workspaceId,
            'product_type_id' => $productType->id,
            'product_type_group_placement_id' => $groupPlacement->id,
            'field_binding_id' => $binding->id,
            'sort_order' => $sortOrder,
            'required_for_completeness' => true,
        ]);

        return $binding;
    }

    private function attachClassifiedProduct(
        $account,
        AdobeProductAttributeSet $set,
        ProductType $productType,
        string $workspaceId,
        string $skuPrefix,
    ): Product {
        $category = Category::withoutWorkspaceScope()->create([
            'workspace_id' => $workspaceId,
            'name' => 'Категорія fill',
            'slug' => 'fill-cat-'.Str::random(4),
            'is_active' => true,
        ]);

        $product = Product::withoutWorkspaceScope()->create([
            'workspace_id' => $workspaceId,
            'onec_guid' => (string) Str::uuid(),
            'sku' => $skuPrefix.'parent',
            'name' => 'Fill product',
            'product_type_id' => $productType->id,
            'category_id' => $category->id,
            'is_active' => true,
        ]);

        ConnectorCategoryMapping::withoutWorkspaceScope()->create([
            'workspace_id' => $workspaceId,
            'connector_account_id' => $account->id,
            'category_id' => $category->id,
            'external_category_id' => '10',
            'adobe_product_attribute_set_id' => $set->id,
        ]);

        ProductVariant::withoutWorkspaceScope()->create([
            'workspace_id' => $workspaceId,
            'product_id' => $product->id,
            'sku' => $skuPrefix.'001',
            'is_active' => true,
        ]);

        AdobeProductAttributeSetOverride::withoutWorkspaceScope()->create([
            'workspace_id' => $workspaceId,
            'connector_account_id' => $account->id,
            'product_id' => $product->id,
            'adobe_product_attribute_set_id' => $set->id,
        ]);

        return $product;
    }
}
