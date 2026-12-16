<?php

namespace Tests\Unit\Sources;

use App\Enums\DataSourceType;
use App\Models\DataSource;
use App\Models\Product;
use App\Models\ProductSourceCategory;
use App\Models\SourceCategory;
use App\Services\ProductStructure\BasicProductStructureReconciler;
use App\Services\ProductStructure\ProductStructureIdentity;
use Database\Seeders\WorkspaceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\InteractsWithWorkspaceRbac;
use Tests\TestCase;

class DataSourceModelRelationsTest extends TestCase
{
    use InteractsWithWorkspaceRbac;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(WorkspaceSeeder::class);
    }

    #[Test]
    public function product_relations_to_data_source_and_source_categories(): void
    {
        $workspace = $this->defaultWorkspace();

        app(BasicProductStructureReconciler::class)->ensureWorkspace($workspace->id);

        $source = DataSource::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'code' => 'odoo-rel',
            'type' => DataSourceType::Odoo,
            'name' => 'Odoo',
        ]);

        $category = SourceCategory::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'data_source_id' => $source->id,
            'external_id' => 'cat-1',
            'name' => 'Одяг',
        ]);

        $product = Product::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'product_type_id' => ProductStructureIdentity::basicProductTypeId($workspace->id),
            'onec_guid' => (string) Str::uuid(),
            'sku' => 'REL-001',
            'name' => 'Rel product',
            'data_source_id' => $source->id,
        ]);

        ProductSourceCategory::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'product_id' => $product->id,
            'source_category_id' => $category->id,
        ]);

        $product = $product->fresh(['dataSource', 'sourceCategories']);

        $this->assertTrue($product->dataSource->is($source));
        $this->assertCount(1, $product->sourceCategories);
        $this->assertTrue($product->sourceCategories->first()->is($category));
        $this->assertNull(Product::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'product_type_id' => ProductStructureIdentity::basicProductTypeId($workspace->id),
            'onec_guid' => (string) Str::uuid(),
            'sku' => 'REL-002',
            'name' => 'Platform product',
        ])->data_source_id);
    }
}
