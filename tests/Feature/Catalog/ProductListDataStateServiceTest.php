<?php

namespace Tests\Feature\Catalog;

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
use App\Models\ProductFieldValue;
use App\Models\ProductType;
use App\Models\ProductTypeFieldPlacement;
use App\Models\ProductTypeGroupPlacement;
use App\Models\Workspace;
use App\Services\Catalog\ProductListDataStateService;
use App\Support\Catalog\ProductListDataStateSummary;
use Database\Seeders\FieldDefinitionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\CreatesBrandFixtures;
use Tests\TestCase;

class ProductListDataStateServiceTest extends TestCase
{
    use CreatesBrandFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(FieldDefinitionSeeder::class);
    }

    #[Test]
    public function red_band_when_category_missing(): void
    {
        [$workspace, $type] = $this->typeFixture();
        $product = $this->product($workspace, $type, ['category_id' => null, 'name' => 'Named']);

        $summary = $this->summarizeOne($product);

        $this->assertSame('red', $summary->band);
        $this->assertContains('Категорія', $summary->missing);
    }

    #[Test]
    public function red_band_when_required_characteristic_missing(): void
    {
        [$workspace, $type, $group, $binding] = $this->typeWithRequiredProductField();
        $category = $this->category($workspace);
        $product = $this->product($workspace, $type, [
            'name' => 'Complete name',
            'category_id' => $category->id,
            'brand_id' => $this->brandFixture($workspace, 'Brand')->id,
            'description' => 'Description text',
        ]);

        $summary = $this->summarizeOne($product);

        $this->assertSame('red', $summary->band);
        $this->assertGreaterThan(0, $summary->redIssueCount);
    }

    #[Test]
    public function yellow_band_when_optional_basic_fields_missing_but_structure_is_complete(): void
    {
        [$workspace, $type, $group, $binding] = $this->typeWithRequiredProductField();
        $category = $this->category($workspace);
        $product = $this->product($workspace, $type, [
            'name' => 'Named product',
            'category_id' => $category->id,
            'brand_id' => null,
            'description' => null,
        ]);

        ProductFieldValue::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'product_id' => $product->id,
            'field_binding_id' => $binding->id,
            'value_text' => 'filled',
        ]);

        $summary = $this->summarizeOne($product);

        $this->assertSame('yellow', $summary->band);
        $this->assertGreaterThan(0, $summary->yellowIssueCount);
    }

    #[Test]
    public function green_band_when_basic_and_structure_are_complete(): void
    {
        [$workspace, $type, $group, $binding] = $this->typeWithRequiredProductField();
        $category = $this->category($workspace);
        $brand = $this->brandFixture($workspace, 'Green Brand');
        $product = $this->product($workspace, $type, [
            'name' => 'Named product',
            'category_id' => $category->id,
            'brand_id' => $brand->id,
            'description' => 'Rich description',
            'images' => json_encode(['https://cdn.example.test/product.jpg'], JSON_THROW_ON_ERROR),
        ]);

        ProductFieldValue::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'product_id' => $product->id,
            'field_binding_id' => $binding->id,
            'value_text' => 'filled',
        ]);

        $summary = $this->summarizeOne($product);

        $this->assertSame('green', $summary->band);
        $this->assertSame(100, $summary->percentage);
        $this->assertSame([], $summary->missing);
    }

    #[Test]
    public function missing_required_data_keeps_the_percentage_at_or_below_sixty_nine(): void
    {
        [$workspace, $type] = $this->typeWithRequiredProductField();
        $product = $this->product($workspace, $type, [
            'name' => 'Named',
            'category_id' => $this->category($workspace)->id,
            'brand_id' => $this->brandFixture($workspace, 'Brand')->id,
            'description' => 'Everything recommended is filled',
            'images' => json_encode(['https://cdn.example.test/product.jpg'], JSON_THROW_ON_ERROR),
        ]);

        $summary = $this->summarizeOne($product);

        // Two of three required values: round(70 * 2 / 3).
        $this->assertSame(47, $summary->percentage);
        $this->assertSame('red', $summary->band);
        $this->assertSame([0, 1], [$summary->attributesFilled, $summary->attributesTotal]);
        $this->assertCount(1, $summary->missingAttributes);
    }

    #[Test]
    public function the_ceiling_holds_when_only_one_of_many_required_values_is_missing(): void
    {
        $percentage = new \ReflectionMethod(ProductListDataStateService::class, 'percentage');
        $service = app(ProductListDataStateService::class);

        $this->assertSame(69, $percentage->invoke($service, 199, 200, 3, 3));
        $this->assertSame(70, $percentage->invoke($service, 200, 200, 0, 3));
        $this->assertSame(80, $percentage->invoke($service, 200, 200, 1, 3));
        $this->assertSame(100, $percentage->invoke($service, 200, 200, 3, 3));
    }

    #[Test]
    public function complete_required_data_without_recommended_data_gives_seventy(): void
    {
        [$workspace, $type] = $this->typeFixture();
        $product = $this->product($workspace, $type, [
            'name' => 'Named',
            'category_id' => $this->category($workspace)->id,
            'brand_id' => null,
            'description' => null,
        ]);

        $summary = $this->summarizeOne($product);

        $this->assertSame(70, $summary->percentage);
        $this->assertSame('yellow', $summary->band);
    }

    #[Test]
    public function batch_query_count_does_not_grow_with_page_size(): void
    {
        [$workspace, $type] = $this->typeFixture();
        $category = $this->category($workspace);
        $small = $this->products($workspace, $type, $category, 10);
        $large = $this->products($workspace, $type, $category, 50);

        $service = app(ProductListDataStateService::class);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $service->summarizeForProducts($small);
        $smallCount = count(DB::getQueryLog());

        DB::flushQueryLog();
        $service->summarizeForProducts($large);
        $largeCount = count(DB::getQueryLog());

        $this->assertSame($smallCount, $largeCount, 'Expected stable query count between 10 and 50 products.');
    }

    #[Test]
    public function batch_summaries_ignore_other_workspace_products(): void
    {
        [$workspaceA, $typeA] = $this->typeFixture();
        [$workspaceB, $typeB] = $this->typeFixture();
        $categoryA = $this->category($workspaceA);
        $categoryB = $this->category($workspaceB);

        $productA = $this->products($workspaceA, $typeA, $categoryA, 1)->first();
        $this->products($workspaceB, $typeB, $categoryB, 3);

        $summaries = app(ProductListDataStateService::class)->summarizeForProducts(collect([$productA]));

        $this->assertCount(1, $summaries);
        $this->assertArrayHasKey((int) $productA->id, $summaries);
        $this->assertSame('yellow', $summaries[(int) $productA->id]->band);
    }

    #[Test]
    public function batch_runtime_benchmark_for_fifty_and_two_hundred_products(): void
    {
        [$workspace, $type] = $this->typeFixture();
        $category = $this->category($workspace);
        $service = app(ProductListDataStateService::class);

        $fifty = $this->products($workspace, $type, $category, 50);
        DB::flushQueryLog();
        DB::enableQueryLog();
        $startedAt = microtime(true);
        $service->summarizeForProducts($fifty);
        $fiftyMs = (microtime(true) - $startedAt) * 1000;
        $fiftyQueries = count(DB::getQueryLog());

        $twoHundred = $this->products($workspace, $type, $category, 200);
        DB::flushQueryLog();
        $startedAt = microtime(true);
        $service->summarizeForProducts($twoHundred);
        $twoHundredMs = (microtime(true) - $startedAt) * 1000;
        $twoHundredQueries = count(DB::getQueryLog());

        fwrite(STDOUT, PHP_EOL.sprintf(
            'ProductListDataState batch: 50 products => %d queries in %.2f ms; 200 products => %d queries in %.2f ms',
            $fiftyQueries,
            $fiftyMs,
            $twoHundredQueries,
            $twoHundredMs,
        ).PHP_EOL);

        $this->assertSame($fiftyQueries, $twoHundredQueries);
    }

    private function summarizeOne(Product $product): ProductListDataStateSummary
    {
        return app(ProductListDataStateService::class)->summarizeForProducts(collect([$product]))[(int) $product->id];
    }

    /** @return array{0: Workspace, 1: ProductType} */
    private function typeFixture(): array
    {
        $workspace = Workspace::query()->create(['name' => 'Data State '.Str::random(4)]);
        $type = ProductType::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'code' => 'data_state_type_'.Str::lower(Str::random(6)),
            'localized_labels' => ['uk' => 'Тип'],
            'status' => 'active',
            'is_default' => false,
            'structure_revision' => 1,
        ]);

        return [$workspace, $type];
    }

    /** @return array{0: Workspace, 1: ProductType, 2: ProductTypeGroupPlacement, 3: FieldBinding} */
    private function typeWithRequiredProductField(): array
    {
        [$workspace, $type] = $this->typeFixture();
        $group = AttributeGroup::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'code' => 'ds_group_'.Str::lower(Str::random(4)),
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
        $binding = $this->dynamicBinding($workspace, 'material_'.Str::lower(Str::random(4)), FieldObjectType::Product);
        ProductTypeFieldPlacement::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'product_type_id' => $type->id,
            'product_type_group_placement_id' => $placement->id,
            'field_binding_id' => $binding->id,
            'sort_order' => 100,
            'required_for_completeness' => true,
        ]);

        return [$workspace, $type, $placement, $binding];
    }

    private function category(Workspace $workspace): Category
    {
        return Category::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'onec_guid' => (string) Str::uuid(),
            'name' => 'Category '.Str::random(4),
        ]);
    }

    #[Test]
    public function seo_completeness_is_a_value_of_its_own(): void
    {
        [$workspace, $type] = $this->typeFixture();
        $words = '<p>'.implode('</p><p>', array_fill(0, 200, 'слово')).'</p>';
        $products = collect([
            $this->product($workspace, $type),
            $this->product($workspace, $type, ['meta_title' => 'Заголовок', 'description' => 'Короткий опис']),
            $this->product($workspace, $type, ['meta_title' => 'Заголовок', 'meta_description' => 'Опис', 'description' => $words]),
        ]);

        $states = array_values(app(ProductListDataStateService::class)->summarizeForProducts($products));

        $this->assertSame([0, 33, 100], array_column($states, 'seoPercentage'));
        $this->assertSame(['meta_description', 'description'], $states[1]->seoMissing);
        // The product has no category: complete SEO never lifts the completeness of data, and the reverse.
        $this->assertLessThan(70, $states[2]->percentage);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function product(Workspace $workspace, ProductType $type, array $overrides = []): Product
    {
        $product = Product::withoutWorkspaceScope()->create(array_merge([
            'workspace_id' => $workspace->id,
            'onec_guid' => (string) Str::uuid(),
            'sku' => 'DS-'.Str::upper(Str::random(8)),
            'name' => 'Product',
            'is_active' => true,
        ], $overrides));
        $product->forceFill(['product_type_id' => $type->id])->save();

        return $product->refresh();
    }

    /**
     * @return Collection<int, Product>
     */
    private function products(Workspace $workspace, ProductType $type, Category $category, int $count): Collection
    {
        return collect(range(1, $count))->map(fn (int $index): Product => $this->product($workspace, $type, [
            'sku' => 'DS-'.$index.'-'.Str::upper(Str::random(4)),
            'name' => 'Product '.$index,
            'category_id' => $category->id,
        ]));
    }

    private function dynamicBinding(Workspace $workspace, string $code, FieldObjectType $objectType): FieldBinding
    {
        $definition = FieldDefinition::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'code' => $code,
            'data_type' => AttributeDataType::Text,
            'scope' => AttributeScope::WorkspaceCustom,
            'localized_labels' => ['uk' => Str::headline($code)],
            'validation_rules' => null,
            'is_localizable' => false,
            'is_multi_value' => false,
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
}
