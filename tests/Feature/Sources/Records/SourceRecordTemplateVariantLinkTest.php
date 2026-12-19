<?php

namespace Tests\Feature\Sources\Records;

use App\Enums\DataSourceType;
use App\Models\DataSource;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\SourceRecord;
use App\Services\ProductStructure\BasicProductStructureReconciler;
use App\Services\ProductStructure\ProductStructureIdentity;
use Database\Seeders\WorkspaceSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\InteractsWithWorkspaceRbac;
use Tests\TestCase;

class SourceRecordTemplateVariantLinkTest extends TestCase
{
    use InteractsWithWorkspaceRbac;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(WorkspaceSeeder::class);
        app(BasicProductStructureReconciler::class)->ensureWorkspace($this->defaultWorkspace()->id);
    }

    #[Test]
    public function template_and_variant_records_link_to_platform_subjects(): void
    {
        $workspace = $this->defaultWorkspace();
        $source = DataSource::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'code' => 'odoo-template-variant',
            'type' => DataSourceType::Odoo,
            'name' => 'Odoo',
        ]);

        $product = Product::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'product_type_id' => ProductStructureIdentity::basicProductTypeId($workspace->id),
            'onec_guid' => (string) Str::uuid(),
            'sku' => 'TPL-100',
            'name' => 'Template product',
        ]);

        $variant = ProductVariant::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'product_id' => $product->id,
            'onec_guid' => (string) Str::uuid(),
            'sku' => 'VAR-100-RED',
            'is_active' => true,
        ]);

        $templateRecord = SourceRecord::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'data_source_id' => $source->id,
            'external_model' => 'product.template',
            'external_id' => '100',
            'product_id' => $product->id,
            'sku' => 'TPL-100',
            'source_state' => 'active',
            'first_seen_at' => now(),
            'last_seen_at' => now(),
        ]);

        foreach (['201', '202', '203'] as $index => $externalId) {
            SourceRecord::withoutWorkspaceScope()->create([
                'workspace_id' => $workspace->id,
                'data_source_id' => $source->id,
                'external_model' => 'product.product',
                'external_id' => $externalId,
                'parent_external_id' => '100',
                'product_variant_id' => $index === 0 ? $variant->id : null,
                'sku' => 'VAR-'.$externalId,
                'source_state' => 'active',
                'first_seen_at' => now(),
                'last_seen_at' => now(),
            ]);
        }

        $this->assertSame(1, SourceRecord::withoutWorkspaceScope()->where('external_model', 'product.template')->count());
        $this->assertSame(3, SourceRecord::withoutWorkspaceScope()->where('external_model', 'product.product')->count());
        $this->assertTrue($product->fresh()->sourceRecords->contains($templateRecord));
    }

    #[Test]
    public function second_source_record_for_same_variant_is_rejected(): void
    {
        $workspace = $this->defaultWorkspace();
        $source = DataSource::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'code' => 'odoo-dup-variant',
            'type' => DataSourceType::Odoo,
            'name' => 'Odoo',
        ]);

        $product = Product::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'product_type_id' => ProductStructureIdentity::basicProductTypeId($workspace->id),
            'onec_guid' => (string) Str::uuid(),
            'sku' => 'TPL-200',
            'name' => 'Template',
        ]);

        $variant = ProductVariant::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'product_id' => $product->id,
            'onec_guid' => (string) Str::uuid(),
            'sku' => 'VAR-200',
            'is_active' => true,
        ]);

        SourceRecord::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'data_source_id' => $source->id,
            'external_model' => 'product.product',
            'external_id' => '301',
            'parent_external_id' => '200',
            'product_variant_id' => $variant->id,
            'sku' => 'VAR-200',
            'source_state' => 'active',
            'first_seen_at' => now(),
            'last_seen_at' => now(),
        ]);

        $this->expectException(QueryException::class);

        SourceRecord::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'data_source_id' => $source->id,
            'external_model' => 'product.product',
            'external_id' => '302',
            'parent_external_id' => '200',
            'product_variant_id' => $variant->id,
            'sku' => 'VAR-200-B',
            'source_state' => 'active',
            'first_seen_at' => now(),
            'last_seen_at' => now(),
        ]);
    }
}
