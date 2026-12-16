<?php

namespace Tests\Feature\Console;

use App\Models\Product;
use App\Models\Workspace;
use Database\Seeders\WorkspaceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\InteractsWithWorkspaceRbac;
use Tests\TestCase;

final class RepairDoubleEncodedProductImagesCommandTest extends TestCase
{
    use InteractsWithWorkspaceRbac;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(WorkspaceSeeder::class);
    }

    #[Test]
    public function dry_run_counts_only_double_encoded_rows_and_does_not_mutate(): void
    {
        $workspace = $this->defaultWorkspace();
        $otherWorkspace = Workspace::query()->create([
            'name' => 'Other workspace',
            'is_default' => false,
        ]);

        $double = $this->createProduct($workspace->id, 'BP-DBL');
        $this->storeDoubleEncodedImages($double->id, ['https://a/1.jpg', 'https://a/2.jpg']);
        $this->skipUnlessStoredValueIsRepairable($double->id);

        $valid = $this->createProduct($workspace->id, 'BP-OK', ['https://cdn.test/b.jpg']);
        $nullImages = $this->createProduct($workspace->id, 'BP-NULL', null);
        $garbage = $this->createProduct($workspace->id, 'BP-GARBAGE', null);
        $garbageRaw = json_encode(json_encode('broken', JSON_THROW_ON_ERROR), JSON_THROW_ON_ERROR);
        DB::table('products')->whereKey($garbage->id)->update(['images' => $garbageRaw]);

        $foreignDouble = $this->createProduct($otherWorkspace->id, 'BP-OTHER');
        $this->storeDoubleEncodedImages($foreignDouble->id, ['https://a/3.jpg']);

        Artisan::call('products:repair-double-encoded-images', [
            '--workspace' => $workspace->id,
            '--sample' => 20,
        ]);

        $this->assertStringContainsString('Repairable rows: 1', Artisan::output());
        $this->assertStringContainsString('BP-DBL', Artisan::output());
        $this->assertStringNotContainsString('BP-OK', Artisan::output());
        $this->assertStillDoubleEncoded($double->id);
        $this->assertSame(['https://cdn.test/b.jpg'], $valid->fresh()->images);
        $this->assertNull($nullImages->fresh()->images);
        if (DB::connection()->getDriverName() === 'mysql') {
            $this->assertSame($garbageRaw, DB::table('products')->whereKey($garbage->id)->value('images'));
        }
        $this->assertStillDoubleEncoded($foreignDouble->id);
    }

    #[Test]
    public function apply_repairs_double_encoding_and_second_run_finds_zero(): void
    {
        $workspace = $this->defaultWorkspace();
        $product = $this->createProduct($workspace->id, 'BP-FIX');
        $this->storeDoubleEncodedImages($product->id, ['https://cdn.test/c.jpg', 'https://cdn.test/d.jpg']);
        $this->skipUnlessStoredValueIsRepairable($product->id);

        Artisan::call('products:repair-double-encoded-images', ['--apply' => true]);
        $this->assertStringContainsString('Repaired rows: 1', Artisan::output());

        $decoded = json_decode((string) DB::table('products')->whereKey($product->id)->value('images'), true);
        $this->assertIsArray($decoded);
        $this->assertSame(['https://cdn.test/c.jpg', 'https://cdn.test/d.jpg'], $decoded);

        Artisan::call('products:repair-double-encoded-images', ['--sample' => 5]);
        $this->assertStringContainsString('Repairable rows: 0', Artisan::output());
    }

    #[Test]
    public function apply_does_not_touch_valid_null_or_invalid_string_rows(): void
    {
        $workspace = $this->defaultWorkspace();
        $valid = $this->createProduct($workspace->id, 'BP-VALID', ['https://cdn.test/e.jpg']);
        $nullImages = $this->createProduct($workspace->id, 'BP-NULL2', null);
        $garbage = $this->createProduct($workspace->id, 'BP-BAD', null);
        $garbageRaw = json_encode(json_encode('broken', JSON_THROW_ON_ERROR), JSON_THROW_ON_ERROR);
        DB::table('products')->whereKey($garbage->id)->update(['images' => $garbageRaw]);

        Artisan::call('products:repair-double-encoded-images', ['--apply' => true]);
        $this->assertStringContainsString('Repaired rows: 0', Artisan::output());
        $this->assertSame(['https://cdn.test/e.jpg'], $valid->fresh()->images);
        $this->assertNull($nullImages->fresh()->images);
        $garbageAfter = DB::table('products')->whereKey($garbage->id)->value('images');
        if (DB::connection()->getDriverName() === 'mysql') {
            $this->assertSame($garbageRaw, $garbageAfter);
        } else {
            $this->assertNotSame(['https://cdn.test/e.jpg'], $garbageAfter);
        }
    }

    /**
     * @param  list<string>  $urls
     */
    private function storeDoubleEncodedImages(int $productId, array $urls): void
    {
        $doubleEncoded = json_encode(
            json_encode($urls, JSON_THROW_ON_ERROR),
            JSON_THROW_ON_ERROR,
        );

        DB::table('products')->whereKey($productId)->update(['images' => $doubleEncoded]);
    }

    private function skipUnlessStoredValueIsRepairable(int $productId): void
    {
        $raw = DB::table('products')->whereKey($productId)->value('images');

        if (! is_string($raw)) {
            $this->markTestSkipped('Driver does not preserve double-encoded JSON documents as strings.');
        }

        $outer = json_decode($raw, true);

        if (! is_string($outer ?? null)) {
            $this->markTestSkipped('Driver decodes JSON before repair detection can run.');
        }
    }

    private function assertStillDoubleEncoded(int $productId): void
    {
        $raw = DB::table('products')->whereKey($productId)->value('images');
        $this->assertIsString($raw);
        $outer = json_decode($raw, true);
        $this->assertIsString($outer);
        $inner = json_decode($outer, true);
        $this->assertIsArray($inner);
    }

    private function createProduct(string $workspaceId, string $sku, mixed $images = null): Product
    {
        return Product::withoutWorkspaceScope()->create([
            'workspace_id' => $workspaceId,
            'onec_guid' => (string) Str::uuid(),
            'sku' => $sku,
            'name' => 'Repair test '.$sku,
            'images' => $images,
            'is_active' => true,
        ]);
    }
}
