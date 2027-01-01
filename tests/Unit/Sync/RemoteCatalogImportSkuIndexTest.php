<?php

namespace Tests\Unit\Sync;

use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Workspace;
use App\Services\RemoteCatalog\Import\RemoteCatalogImportSkuIndex;
use Database\Seeders\WorkspaceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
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

    #[Test]
    public function build_resolves_numeric_and_leading_zero_skus_distinctly(): void
    {
        $productHundred = Product::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'onec_guid' => (string) Str::uuid(),
            'sku' => '100200',
            'name' => 'Numeric hundred',
            'is_active' => true,
        ]);

        ProductVariant::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'product_id' => $productHundred->id,
            'onec_guid' => (string) Str::uuid(),
            'sku' => '100200',
            'is_active' => true,
            'base_price_cache' => 1,
        ]);

        Product::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'onec_guid' => (string) Str::uuid(),
            'sku' => '00123',
            'name' => 'Leading zero',
            'is_active' => true,
        ]);

        $index = RemoteCatalogImportSkuIndex::build($this->workspace, ['100200', '00123', '123']);

        $hundredMatches = $index->exactMatches('100200');
        $this->assertNotEmpty($hundredMatches);
        $this->assertTrue(
            collect($hundredMatches)->contains(static fn ($match): bool => $match->matchedSku === '100200'),
        );

        $leadingZeroMatches = $index->exactMatches('00123');
        $this->assertNotEmpty($leadingZeroMatches);
        $this->assertSame('00123', $leadingZeroMatches[0]->matchedSku);

        $this->assertSame([], $index->exactMatches('123'));
    }

    #[Test]
    public function build_binds_numeric_skus_as_strings_in_where_in_queries(): void
    {
        $sqlite = DB::connection();
        $connection = \Mockery::mock($sqlite)->makePartial();
        $connection->shouldReceive('getDriverName')->andReturn('mysql');
        DB::partialMock()->shouldReceive('connection')->andReturn($connection);

        Product::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'onec_guid' => (string) Str::uuid(),
            'sku' => '100200',
            'name' => 'Numeric',
            'is_active' => true,
        ]);

        DB::flushQueryLog();
        DB::enableQueryLog();

        RemoteCatalogImportSkuIndex::build($this->workspace, ['100200']);

        $bindings = [];
        foreach (DB::getQueryLog() as $query) {
            foreach ($query['bindings'] as $binding) {
                $bindings[] = $binding;
            }
        }

        DB::disableQueryLog();

        $this->assertContains('100200', $bindings, '', true);
        $this->assertNotContains(100200, $bindings, '', true);
    }
}
