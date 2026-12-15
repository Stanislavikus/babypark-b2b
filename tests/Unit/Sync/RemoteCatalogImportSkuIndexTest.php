<?php

namespace Tests\Unit\Sync;

use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Workspace;
use App\Services\RemoteCatalog\Import\RemoteCatalogImportSkuIndex;
use Database\Seeders\WorkspaceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class RemoteCatalogImportSkuIndexTest extends TestCase
{
    use RefreshDatabase;

    private Workspace $workspace;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(WorkspaceSeeder::class);
        $this->workspace = Workspace::query()->firstOrFail();
    }

    #[Test]
    public function build_and_exact_matches_are_case_insensitive(): void
    {
        $product = Product::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'onec_guid' => (string) Str::uuid(),
            'sku' => 'platform-Mixed-Case',
            'name' => 'Mixed',
            'is_active' => true,
        ]);

        ProductVariant::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'product_id' => $product->id,
            'onec_guid' => (string) Str::uuid(),
            'sku' => '  platform-Mixed-Case  ',
            'is_active' => true,
            'base_price_cache' => 1,
        ]);

        $index = RemoteCatalogImportSkuIndex::build($this->workspace, ['PLATFORM-mixed-case']);

        $matches = $index->exactMatches('platform-mixed-CASE');
        $this->assertNotEmpty($matches);
        $this->assertSame('platform-Mixed-Case', $matches[0]->matchedSku);
    }

    #[Test]
    public function build_resolves_all_skus_when_where_in_chunk_is_smaller_than_input_count(): void
    {
        foreach (['CHUNK-A', 'CHUNK-B', 'CHUNK-C'] as $index => $sku) {
            $product = Product::withoutWorkspaceScope()->create([
                'workspace_id' => $this->workspace->id,
                'onec_guid' => (string) Str::uuid(),
                'sku' => $sku,
                'name' => 'Chunk '.$index,
                'is_active' => true,
            ]);

            ProductVariant::withoutWorkspaceScope()->create([
                'workspace_id' => $this->workspace->id,
                'product_id' => $product->id,
                'onec_guid' => (string) Str::uuid(),
                'sku' => $sku,
                'is_active' => true,
                'base_price_cache' => 1,
            ]);
        }

        $index = RemoteCatalogImportSkuIndex::build($this->workspace, ['CHUNK-A', 'CHUNK-B', 'CHUNK-C'], whereInChunk: 2);

        foreach (['CHUNK-A', 'CHUNK-B', 'CHUNK-C'] as $sku) {
            $matches = $index->exactMatches($sku);
            $this->assertNotEmpty($matches, $sku);
            $this->assertTrue(
                collect($matches)->contains(static fn ($match): bool => $match->variantId !== null),
                $sku,
            );
        }
    }
}
