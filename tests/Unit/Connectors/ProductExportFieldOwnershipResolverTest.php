<?php

namespace Tests\Unit\Connectors;

use App\Enums\DataSourceType;
use App\Enums\ProductExportFieldOwner;
use App\Models\DataSource;
use App\Models\Product;
use App\Models\Workspace;
use App\Services\Connectors\ProductExportFieldOwnershipResolver;
use App\Support\Sync\Preview\ProductExecutionAggregate;
use App\Support\Sync\Preview\ProductExecutionImageInput;
use App\Support\Sync\Preview\ProductExecutionImageStructuralState;
use Database\Seeders\WorkspaceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ProductExportFieldOwnershipResolverTest extends TestCase
{
    use RefreshDatabase;

    private ProductExportFieldOwnershipResolver $resolver;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(WorkspaceSeeder::class);
        $this->resolver = new ProductExportFieldOwnershipResolver;
    }

    #[Test]
    public function product_without_data_source_treats_status_as_platform_owned(): void
    {
        $workspace = Workspace::query()->where('is_default', true)->firstOrFail();
        $product = Product::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'onec_guid' => 'guid-1',
            'sku' => 'SKU-1',
            'name' => 'Manual',
            'is_active' => true,
        ]);

        $this->assertSame(
            ProductExportFieldOwner::Platform,
            $this->resolver->ownerForProduct($product, 'status'),
        );
    }

    #[Test]
    public function odoo_data_source_defaults_status_stock_and_price_to_source(): void
    {
        $workspace = Workspace::query()->where('is_default', true)->firstOrFail();
        $source = DataSource::factory()->forWorkspace($workspace)->odoo()->create();
        $product = Product::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'data_source_id' => $source->id,
            'onec_guid' => 'guid-2',
            'sku' => 'SKU-2',
            'name' => 'Odoo',
            'is_active' => true,
        ]);

        $this->assertSame(ProductExportFieldOwner::Source, $this->resolver->ownerForProduct($product, 'status'));
        $this->assertSame(ProductExportFieldOwner::Source, $this->resolver->ownerForProduct($product, 'stock'));
        $this->assertSame(ProductExportFieldOwner::Source, $this->resolver->ownerForProduct($product, 'price'));
    }

    #[Test]
    public function field_ownership_settings_can_force_status_back_to_platform(): void
    {
        $workspace = Workspace::query()->where('is_default', true)->firstOrFail();
        $source = DataSource::factory()->forWorkspace($workspace)->odoo()->create([
            'settings' => ['field_ownership' => ['status' => 'platform']],
        ]);
        $product = Product::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'data_source_id' => $source->id,
            'onec_guid' => 'guid-3',
            'sku' => 'SKU-3',
            'name' => 'Odoo override',
            'is_active' => true,
        ]);

        $this->assertTrue($this->resolver->platformWrites($product, 'status'));
    }

    #[Test]
    public function invalid_field_ownership_values_fall_back_to_odoo_defaults(): void
    {
        $workspace = Workspace::query()->where('is_default', true)->firstOrFail();
        $source = DataSource::factory()->forWorkspace($workspace)->odoo()->create([
            'settings' => [
                'field_ownership' => [
                    'status' => 'invalid-owner',
                    'unexpected_key' => 'platform',
                ],
            ],
        ]);
        $product = Product::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'data_source_id' => $source->id,
            'onec_guid' => 'guid-4',
            'sku' => 'SKU-4',
            'name' => 'Garbage settings',
            'is_active' => true,
        ]);

        $this->assertSame(ProductExportFieldOwner::Source, $this->resolver->ownerForProduct($product, 'status'));
    }

    #[Test]
    public function aggregate_uses_embedded_data_source_not_foreign_workspace(): void
    {
        $aggregate = new ProductExecutionAggregate(
            productId: 'product-odoo',
            productValues: [],
            variants: [],
            sellableVariantCount: 0,
            imageInput: new ProductExecutionImageInput(ProductExecutionImageStructuralState::Valid, []),
            dataSourceId: 'foreign-source',
            dataSourceType: DataSourceType::Odoo,
            dataSourceSettings: ['field_ownership' => ['status' => 'platform']],
        );

        $this->assertTrue($this->resolver->platformWritesForAggregate($aggregate, 'status'));
    }

    #[Test]
    public function adobe_paas_connector_has_no_stock_items_payload_keys(): void
    {
        $matches = [];
        $root = base_path('app/Support/Connectors/AdobePaaS');
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root));

        foreach ($iterator as $file) {
            if (! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            $contents = file_get_contents($file->getPathname());
            if ($contents !== false && preg_match("/['\"]stockItems['\"]/", $contents) === 1) {
                $matches[] = $file->getPathname();
            }
        }

        $this->assertSame([], $matches, 'stockItems payload keys must not appear under AdobePaaS yet.');
    }
}
