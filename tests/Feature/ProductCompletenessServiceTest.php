<?php

namespace Tests\Feature;

use App\Enums\AttributeDataType;
use App\Enums\AttributeScope;
use App\Enums\AttributeStatus;
use App\Enums\AttributeStorageType;
use App\Enums\FieldObjectType;
use App\Models\AttributeGroup;
use App\Models\Category;
use App\Models\FieldBinding;
use App\Models\FieldDefinition;
use App\Models\Product;
use App\Models\ProductActiveOptionalGroup;
use App\Models\ProductFieldValue;
use App\Models\ProductType;
use App\Models\ProductTypeFieldPlacement;
use App\Models\ProductTypeGroupPlacement;
use App\Models\ProductVariant;
use App\Models\VariantFieldValue;
use App\Models\Workspace;
use App\Services\ProductStructure\ProductCompletenessService;
use App\Support\ProductStructure\ProductCompletenessGroupProjection;
use App\Support\ProductStructure\ProductCompletenessProjection;
use Database\Seeders\FieldDefinitionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\CreatesBrandFixtures;
use Tests\TestCase;

class ProductCompletenessServiceTest extends TestCase
{
    use CreatesBrandFixtures;
    use RefreshDatabase;

    #[Test]
    public function required_product_binding_tracks_missing_and_present_dynamic_value(): void
    {
        [$workspace, $type, $product, $group] = $this->fixture();
        $binding = $this->dynamicBinding($workspace, 'material', FieldObjectType::Product);
        $this->place($workspace, $type, $group, $binding, required: true);
        $outOfType = $this->dynamicBinding($workspace, 'legacy_only', FieldObjectType::Product);
        ProductFieldValue::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'product_id' => $product->id,
            'field_binding_id' => $outOfType->id,
            'value_text' => 'preserved',
        ]);

        $missing = app(ProductCompletenessService::class)->project($product, 'uk');
        $this->assertSame(1, $missing->requiredCount);
        $this->assertSame(0, $missing->filledCount);
        $this->assertSame(0, $missing->percentage);
        $this->assertSame([$binding->id], $missing->missingProductBindingIds);

        ProductFieldValue::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'product_id' => $product->id,
            'field_binding_id' => $binding->id,
            'value_text' => 'cotton',
        ]);

        $complete = app(ProductCompletenessService::class)->project($product, 'uk');
        $this->assertSame(1, $complete->requiredCount);
        $this->assertSame(1, $complete->filledCount);
        $this->assertSame(100, $complete->percentage);
        $this->assertSame([], $complete->missingProductBindingIds);
    }

    #[Test]
    public function variant_requirement_is_complete_only_when_every_active_sibling_is_valid(): void
    {
        [$workspace, $type, $product, $group] = $this->fixture();
        $binding = $this->dynamicBinding($workspace, 'variant_color', FieldObjectType::ProductVariant);
        $this->place($workspace, $type, $group, $binding, required: true);
        $first = $this->variant($workspace, $product, true);
        $second = $this->variant($workspace, $product, true);
        $inactive = $this->variant($workspace, $product, false);

        foreach ([$first, $inactive] as $variant) {
            VariantFieldValue::withoutWorkspaceScope()->create([
                'workspace_id' => $workspace->id,
                'variant_id' => $variant->id,
                'field_binding_id' => $binding->id,
                'value_text' => 'red',
            ]);
        }

        $projection = app(ProductCompletenessService::class)->project($product, 'uk');
        $this->assertSame(1, $projection->requiredCount);
        $this->assertSame(0, $projection->filledCount);
        $this->assertSame([
            ['variant_id' => $second->id, 'field_binding_id' => $binding->id],
        ], $projection->missingVariantCells);

        VariantFieldValue::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'variant_id' => $second->id,
            'field_binding_id' => $binding->id,
            'value_text' => 'blue',
        ]);

        $complete = app(ProductCompletenessService::class)->project($product, 'uk');
        $this->assertSame(1, $complete->filledCount);
        $this->assertSame([], $complete->missingVariantCells);
    }

    #[Test]
    public function variant_requirement_with_zero_active_variants_is_not_applicable(): void
    {
        [$workspace, $type, $product, $group] = $this->fixture();
        $binding = $this->dynamicBinding($workspace, 'variant_size', FieldObjectType::ProductVariant);
        $this->place($workspace, $type, $group, $binding, required: true);
        $this->variant($workspace, $product, false);

        $projection = app(ProductCompletenessService::class)->project($product, 'uk');

        $this->assertSame(0, $projection->requiredCount);
        $this->assertSame(0, $projection->filledCount);
        $this->assertSame(100, $projection->percentage);
        $this->assertSame([], $projection->missingVariantCells);
    }

    #[Test]
    public function inactive_optional_group_is_excluded_until_activated(): void
    {
        [$workspace, $type, $product] = $this->fixture(includeGroup: false);
        $optionalGroup = $this->groupPlacement($workspace, $type, 'optional_specs', true, false);
        $binding = $this->dynamicBinding($workspace, 'optional_material', FieldObjectType::Product);
        $this->place($workspace, $type, $optionalGroup, $binding, required: true);

        $inactive = app(ProductCompletenessService::class)->project($product, 'uk');
        $this->assertSame(0, $inactive->requiredCount);
        $this->assertSame([$optionalGroup->id], $inactive->inactiveOptionalGroupPlacementIds);
        $this->assertSame([], $inactive->activeOptionalGroupPlacementIds);

        ProductActiveOptionalGroup::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'product_id' => $product->id,
            'product_type_group_placement_id' => $optionalGroup->id,
            'is_active' => true,
        ]);

        $active = app(ProductCompletenessService::class)->project($product, 'uk');
        $this->assertSame(1, $active->requiredCount);
        $this->assertSame([$binding->id], $active->missingProductBindingIds);
        $this->assertSame([$optionalGroup->id], $active->activeOptionalGroupPlacementIds);
        $this->assertSame([], $active->inactiveOptionalGroupPlacementIds);
    }

    #[Test]
    public function select_multiselect_and_localized_values_reuse_writer_validity_semantics(): void
    {
        [$workspace, $type, $product, $group] = $this->fixture();
        $select = $this->dynamicBinding($workspace, 'color', FieldObjectType::Product, AttributeDataType::Select, false, false, ['options' => [
            ['code' => 'red'], ['code' => 'blue'],
        ]]);
        $multi = $this->dynamicBinding($workspace, 'features', FieldObjectType::Product, AttributeDataType::MultiSelect, false, true, ['options' => [
            ['code' => 'washable'], ['code' => 'foldable'],
        ]]);
        $localized = $this->dynamicBinding($workspace, 'marketing_copy', FieldObjectType::Product, AttributeDataType::Text, true);
        foreach ([$select, $multi, $localized] as $binding) {
            $this->place($workspace, $type, $group, $binding, required: true);
        }
        ProductFieldValue::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'product_id' => $product->id,
            'field_binding_id' => $select->id,
            'value_text' => 'green',
        ]);
        ProductFieldValue::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'product_id' => $product->id,
            'field_binding_id' => $multi->id,
            'value_jsonb' => ['washable', 'washable'],
        ]);
        ProductFieldValue::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'product_id' => $product->id,
            'field_binding_id' => $localized->id,
            'value_jsonb' => ['en' => 'Hello'],
        ]);

        $invalid = app(ProductCompletenessService::class)->project($product, 'uk');
        $this->assertSame(3, $invalid->requiredCount);
        $this->assertSame(0, $invalid->filledCount);
        $this->assertCount(3, $invalid->missingProductBindingIds);

        ProductFieldValue::withoutWorkspaceScope()->where('product_id', $product->id)->where('field_binding_id', $select->id)->update(['value_text' => 'red']);
        ProductFieldValue::withoutWorkspaceScope()->where('product_id', $product->id)->where('field_binding_id', $multi->id)->update(['value_jsonb' => json_encode(['foldable', 'washable'], JSON_THROW_ON_ERROR)]);
        ProductFieldValue::withoutWorkspaceScope()->where('product_id', $product->id)->where('field_binding_id', $localized->id)->update(['value_jsonb' => json_encode(['en' => 'Hello', 'uk' => 'Привіт'], JSON_THROW_ON_ERROR)]);

        $valid = app(ProductCompletenessService::class)->project($product, 'uk');
        $this->assertSame(3, $valid->filledCount);
        $this->assertSame(100, $valid->percentage);
        $this->assertSame([], $valid->missingProductBindingIds);
    }

    #[Test]
    public function canonical_product_column_binding_uses_governed_column_policy(): void
    {
        $this->seed(FieldDefinitionSeeder::class);
        [$workspace, $type, $product, $group] = $this->fixture();
        $definition = FieldDefinition::withoutWorkspaceScope()
            ->whereNull('workspace_id')
            ->where('code', 'name')
            ->sole();
        $binding = FieldBinding::withoutWorkspaceScope()
            ->whereNull('workspace_id')
            ->where('field_definition_id', $definition->id)
            ->where('object_type', FieldObjectType::Product->value)
            ->where('storage_type', AttributeStorageType::Column->value)
            ->where('storage_path', 'products.name')
            ->sole();
        $this->place($workspace, $type, $group, $binding, required: true);

        $valid = app(ProductCompletenessService::class)->project($product, 'uk');
        $this->assertSame(1, $valid->filledCount);

        Product::withoutWorkspaceScope()->whereKey($product->id)->update(['name' => '   ']);
        $invalid = app(ProductCompletenessService::class)->project($product, 'uk');
        $this->assertSame(0, $invalid->filledCount);
        $this->assertSame([$binding->id], $invalid->missingProductBindingIds);
    }

    #[Test]
    public function canonical_product_variant_columns_and_category_relation_are_read_for_completeness(): void
    {
        $this->seed(FieldDefinitionSeeder::class);
        [$workspace, $type, $product, $group] = $this->fixture();
        $category = Category::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'onec_guid' => (string) Str::uuid(),
            'name' => 'Completeness Category',
            'stock_display_threshold' => 10,
        ]);
        $brand = $this->brandFixture($workspace, 'BabyPark');
        Product::withoutWorkspaceScope()->whereKey($product->id)->update([
            'brand_id' => $brand->id,
            'category_id' => $category->id,
            'min_order_quantity' => 2,
        ]);
        $product->refresh();
        $variant = $this->variant($workspace, $product, true);
        ProductVariant::withoutWorkspaceScope()->whereKey($variant->id)->update(['barcode_ean' => '4820000000001']);

        foreach (['brand', 'category', 'min_order_quantity', 'sku', 'gtin'] as $code) {
            $this->place($workspace, $type, $group, $this->canonicalBinding($code), required: true);
        }

        $complete = app(ProductCompletenessService::class)->project($product, 'uk');
        $this->assertSame(5, $complete->requiredCount);
        $this->assertSame(5, $complete->filledCount);
        $this->assertSame(100, $complete->percentage);

        ProductVariant::withoutWorkspaceScope()->whereKey($variant->id)->update(['barcode_ean' => null]);
        Product::withoutWorkspaceScope()->whereKey($product->id)->update(['category_id' => null]);
        $missing = app(ProductCompletenessService::class)->project($product->fresh(), 'uk');
        $this->assertSame(3, $missing->filledCount);
        $this->assertCount(1, $missing->missingProductBindingIds);
        $this->assertCount(1, $missing->missingVariantCells);
    }

    #[Test]
    public function unsupported_column_binding_fails_safe_without_reading_storage_path_directly(): void
    {
        [$workspace, $type, $product, $group] = $this->fixture();
        $definition = FieldDefinition::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'code' => 'unsafe_column',
            'data_type' => AttributeDataType::Text,
            'scope' => AttributeScope::WorkspaceCustom,
            'localized_labels' => ['en' => 'Unsafe Column'],
            'validation_rules' => null,
            'is_localizable' => false,
            'is_multi_value' => false,
            'status' => AttributeStatus::Active,
        ]);
        $binding = FieldBinding::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'field_definition_id' => $definition->id,
            'object_type' => FieldObjectType::Product,
            'storage_type' => AttributeStorageType::Column,
            'storage_path' => 'products.brand',
            'field_group' => 'characteristics',
            'is_required' => false,
            'is_filterable' => false,
            'is_sortable' => false,
            'visibility_settings' => ['admin' => true, 'b2b' => true, 'channels' => []],
            'sort_order' => 100,
            'status' => AttributeStatus::Active,
        ]);
        $this->place($workspace, $type, $group, $binding, required: true);
        $projection = app(ProductCompletenessService::class)->project($product, 'uk');

        $this->assertSame(1, $projection->requiredCount);
        $this->assertSame(0, $projection->filledCount);
        $this->assertSame([$binding->id], $projection->missingProductBindingIds);
    }

    #[Test]
    public function project_many_matches_singular_project_field_by_field(): void
    {
        $workspace = Workspace::query()->create(['name' => 'Batch Parity Workspace']);
        $typeAlpha = ProductType::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'code' => 'parity_alpha_'.Str::lower(Str::random(6)),
            'localized_labels' => ['en' => 'Alpha Type'],
            'status' => 'active',
            'is_default' => false,
            'structure_revision' => 3,
        ]);
        $typeBeta = ProductType::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'code' => 'parity_beta_'.Str::lower(Str::random(6)),
            'localized_labels' => ['en' => 'Beta Type'],
            'status' => 'active',
            'is_default' => false,
            'structure_revision' => 7,
        ]);

        $alphaGroup = $this->groupPlacement($workspace, $typeAlpha, 'alpha_general');
        $alphaBinding = $this->dynamicBinding($workspace, 'alpha_material', FieldObjectType::Product);
        $this->place($workspace, $typeAlpha, $alphaGroup, $alphaBinding, required: true);

        $betaRequiredGroup = $this->groupPlacement($workspace, $typeBeta, 'beta_core');
        $betaOptionalGroup = $this->groupPlacement($workspace, $typeBeta, 'beta_optional', optional: true, defaultActive: false);
        $betaProductBinding = $this->dynamicBinding($workspace, 'beta_finish', FieldObjectType::Product);
        $betaOptionalBinding = $this->dynamicBinding($workspace, 'beta_optional_trait', FieldObjectType::Product);
        $betaVariantBinding = $this->dynamicBinding($workspace, 'beta_variant_color', FieldObjectType::ProductVariant);
        $this->place($workspace, $typeBeta, $betaRequiredGroup, $betaProductBinding, required: true);
        $this->place($workspace, $typeBeta, $betaOptionalGroup, $betaOptionalBinding, required: true);
        $this->place($workspace, $typeBeta, $betaRequiredGroup, $betaVariantBinding, required: true);

        $alphaMissing = Product::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'onec_guid' => (string) Str::uuid(),
            'sku' => 'PAR-ALPHA-MISS',
            'name' => 'Alpha Missing Material',
            'is_active' => true,
        ]);
        $alphaMissing->forceFill(['product_type_id' => $typeAlpha->id])->save();

        $alphaComplete = Product::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'onec_guid' => (string) Str::uuid(),
            'sku' => 'PAR-ALPHA-OK',
            'name' => 'Alpha Complete Material',
            'is_active' => true,
        ]);
        $alphaComplete->forceFill(['product_type_id' => $typeAlpha->id])->save();
        ProductFieldValue::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'product_id' => $alphaComplete->id,
            'field_binding_id' => $alphaBinding->id,
            'value_text' => 'cotton',
        ]);

        $betaWithOptionalGap = Product::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'onec_guid' => (string) Str::uuid(),
            'sku' => 'PAR-BETA-OPT',
            'name' => 'Beta Optional Gap',
            'is_active' => true,
        ]);
        $betaWithOptionalGap->forceFill(['product_type_id' => $typeBeta->id])->save();
        ProductActiveOptionalGroup::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'product_id' => $betaWithOptionalGap->id,
            'product_type_group_placement_id' => $betaOptionalGroup->id,
            'is_active' => true,
        ]);
        ProductFieldValue::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'product_id' => $betaWithOptionalGap->id,
            'field_binding_id' => $betaProductBinding->id,
            'value_text' => 'matte',
        ]);
        $betaVariantComplete = $this->variant($workspace, $betaWithOptionalGap, true);
        VariantFieldValue::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'variant_id' => $betaVariantComplete->id,
            'field_binding_id' => $betaVariantBinding->id,
            'value_text' => 'navy',
        ]);

        $betaVariantGap = Product::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'onec_guid' => (string) Str::uuid(),
            'sku' => 'PAR-BETA-VAR',
            'name' => 'Beta Variant Gap',
            'is_active' => true,
        ]);
        $betaVariantGap->forceFill(['product_type_id' => $typeBeta->id])->save();
        ProductFieldValue::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'product_id' => $betaVariantGap->id,
            'field_binding_id' => $betaProductBinding->id,
            'value_text' => 'gloss',
        ]);
        $filledVariant = $this->variant($workspace, $betaVariantGap, true);
        $emptyVariant = $this->variant($workspace, $betaVariantGap, true);
        VariantFieldValue::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'variant_id' => $filledVariant->id,
            'field_binding_id' => $betaVariantBinding->id,
            'value_text' => 'red',
        ]);

        $products = collect([$alphaMissing, $alphaComplete, $betaWithOptionalGap, $betaVariantGap]);
        $service = app(ProductCompletenessService::class);
        $batched = $service->projectMany($products, 'uk');

        foreach ($products as $product) {
            $singular = $service->project($product->fresh(), 'uk');
            $this->assertProjectionEquals(
                $singular,
                $batched[(int) $product->id],
                'product '.$product->sku,
            );
        }
    }

    #[Test]
    public function projection_query_count_is_bounded_across_many_groups_and_variants(): void
    {
        [$workspace, $type, $product] = $this->fixture(includeGroup: false);
        $variants = collect(range(1, 5))->map(fn () => $this->variant($workspace, $product, true));

        foreach (range(1, 8) as $index) {
            $group = $this->groupPlacement($workspace, $type, 'batch_'.$index, true, true, $index * 100);
            $binding = $this->dynamicBinding($workspace, 'batch_field_'.$index, FieldObjectType::ProductVariant);
            $this->place($workspace, $type, $group, $binding, required: true);

            foreach ($variants as $variant) {
                VariantFieldValue::withoutWorkspaceScope()->create([
                    'workspace_id' => $workspace->id,
                    'variant_id' => $variant->id,
                    'field_binding_id' => $binding->id,
                    'value_text' => 'value',
                ]);
            }
        }

        $queries = [];
        DB::listen(function ($query) use (&$queries): void {
            $queries[] = $query->sql;
        });

        $projection = app(ProductCompletenessService::class)->project($product, 'uk');

        $this->assertSame(8, $projection->requiredCount);
        $this->assertSame(8, $projection->filledCount);
        $this->assertLessThanOrEqual(12, count($queries), implode("\n", $queries));
    }

    /** @return array{0:Workspace,1:ProductType,2:Product,3?:ProductTypeGroupPlacement} */
    private function fixture(bool $includeGroup = true): array
    {
        $workspace = Workspace::query()->create(['name' => 'Completeness Workspace']);
        $type = ProductType::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'code' => 'completeness_type_'.Str::lower(Str::random(6)),
            'localized_labels' => ['en' => 'Completeness Type'],
            'status' => 'active',
            'is_default' => false,
            'structure_revision' => 1,
        ]);
        $product = Product::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'onec_guid' => (string) Str::uuid(),
            'sku' => 'COMP-'.Str::upper(Str::random(8)),
            'name' => 'Completeness Product',
            'is_active' => true,
        ]);
        $product->forceFill(['product_type_id' => $type->id])->save();

        if (! $includeGroup) {
            return [$workspace, $type, $product];
        }

        return [$workspace, $type, $product, $this->groupPlacement($workspace, $type, 'general')];
    }

    private function groupPlacement(
        Workspace $workspace,
        ProductType $type,
        string $code,
        bool $optional = false,
        bool $defaultActive = true,
        int $sortOrder = 100,
    ): ProductTypeGroupPlacement {
        $group = AttributeGroup::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'code' => $code,
            'localized_labels' => ['en' => Str::headline($code)],
            'status' => 'active',
        ]);

        return ProductTypeGroupPlacement::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'product_type_id' => $type->id,
            'attribute_group_id' => $group->id,
            'sort_order' => $sortOrder,
            'is_optional' => $optional,
            'default_active' => $defaultActive,
        ]);
    }

    private function dynamicBinding(
        Workspace $workspace,
        string $code,
        FieldObjectType $objectType,
        AttributeDataType $dataType = AttributeDataType::Text,
        bool $localizable = false,
        bool $multiValue = false,
        ?array $validationRules = null,
    ): FieldBinding {
        $definition = FieldDefinition::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'code' => $code,
            'data_type' => $dataType,
            'scope' => AttributeScope::WorkspaceCustom,
            'localized_labels' => ['en' => Str::headline($code)],
            'validation_rules' => $validationRules,
            'is_localizable' => $localizable,
            'is_multi_value' => $multiValue,
            'status' => AttributeStatus::Active,
        ]);

        return FieldBinding::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'field_definition_id' => $definition->id,
            'object_type' => $objectType,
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

    private function place(
        Workspace $workspace,
        ProductType $type,
        ProductTypeGroupPlacement $group,
        FieldBinding $binding,
        bool $required,
    ): ProductTypeFieldPlacement {
        return ProductTypeFieldPlacement::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'product_type_id' => $type->id,
            'product_type_group_placement_id' => $group->id,
            'field_binding_id' => $binding->id,
            'sort_order' => 100,
            'required_for_completeness' => $required,
        ]);
    }

    private function canonicalBinding(string $code): FieldBinding
    {
        $definition = FieldDefinition::withoutWorkspaceScope()
            ->whereNull('workspace_id')
            ->where('code', $code)
            ->sole();

        return FieldBinding::withoutWorkspaceScope()
            ->whereNull('workspace_id')
            ->where('field_definition_id', $definition->id)
            ->sole();
    }

    private function variant(Workspace $workspace, Product $product, bool $active): ProductVariant
    {
        return ProductVariant::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'product_id' => $product->id,
            'onec_guid' => (string) Str::uuid(),
            'sku' => 'COMP-V-'.Str::upper(Str::random(8)),
            'is_active' => $active,
        ]);
    }

    private function assertProjectionEquals(
        ProductCompletenessProjection $expected,
        ProductCompletenessProjection $actual,
        string $context,
    ): void {
        $this->assertSame($expected->workspaceId, $actual->workspaceId, $context);
        $this->assertSame($expected->productId, $actual->productId, $context);
        $this->assertSame($expected->productTypeId, $actual->productTypeId, $context);
        $this->assertSame($expected->structureRevision, $actual->structureRevision, $context);
        $this->assertSame($expected->locale, $actual->locale, $context);
        $this->assertSame($expected->requiredCount, $actual->requiredCount, $context);
        $this->assertSame($expected->filledCount, $actual->filledCount, $context);
        $this->assertSame($expected->percentage, $actual->percentage, $context);
        $this->assertSame($expected->missingProductBindingIds, $actual->missingProductBindingIds, $context);
        $this->assertSame($expected->missingVariantCells, $actual->missingVariantCells, $context);
        $this->assertSame($expected->activeOptionalGroupPlacementIds, $actual->activeOptionalGroupPlacementIds, $context);
        $this->assertSame($expected->inactiveOptionalGroupPlacementIds, $actual->inactiveOptionalGroupPlacementIds, $context);

        $this->assertCount(count($expected->groups), $actual->groups, $context);
        foreach ($expected->groups as $index => $expectedGroup) {
            $actualGroup = $actual->groups[$index];
            $this->assertGroupProjectionEquals($expectedGroup, $actualGroup, $context.' group '.$index);
        }
    }

    private function assertGroupProjectionEquals(
        ProductCompletenessGroupProjection $expected,
        ProductCompletenessGroupProjection $actual,
        string $context,
    ): void {
        $this->assertSame($expected->groupPlacementId, $actual->groupPlacementId, $context);
        $this->assertSame($expected->attributeGroupId, $actual->attributeGroupId, $context);
        $this->assertSame($expected->isOptional, $actual->isOptional, $context);
        $this->assertSame($expected->isActive, $actual->isActive, $context);
        $this->assertSame($expected->requiredCount, $actual->requiredCount, $context);
        $this->assertSame($expected->filledCount, $actual->filledCount, $context);
        $this->assertSame($expected->percentage, $actual->percentage, $context);
        $this->assertSame($expected->missingProductBindingIds, $actual->missingProductBindingIds, $context);
        $this->assertSame($expected->missingVariantCells, $actual->missingVariantCells, $context);
    }
}
