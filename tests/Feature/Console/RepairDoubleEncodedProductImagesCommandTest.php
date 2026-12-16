<?php

namespace Tests\Feature\Console;

use App\Models\Product;
use Database\Seeders\WorkspaceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
    public function dry_run_does_not_mutate_double_encoded_or_valid_rows(): void
    {
        $workspace = $this->defaultWorkspace();
        $double = $this->createProduct($workspace->id, 'BP-DBL', null);
        Product::withoutWorkspaceScope()->whereKey($double->id)->update([
            'images' => json_encode(['https://cdn.test/a.jpg'], JSON_THROW_ON_ERROR),
        ]);
        $valid = $this->createProduct($workspace->id, 'BP-OK', ['https://cdn.test/b.jpg']);

        $this->artisan('products:repair-double-encoded-images', ['--sample' => 5])
            ->assertExitCode(0);

        $this->assertIsString($double->fresh()->getRawOriginal('images'));
        $this->assertSame(['https://cdn.test/b.jpg'], $valid->fresh()->images);
    }

    #[Test]
    public function apply_repairs_double_encoding_and_is_idempotent(): void
    {
        $workspace = $this->defaultWorkspace();
        $product = $this->createProduct($workspace->id, 'BP-FIX', null);
        Product::withoutWorkspaceScope()->whereKey($product->id)->update([
            'images' => json_encode(['https://cdn.test/c.jpg'], JSON_THROW_ON_ERROR),
        ]);

        $this->artisan('products:repair-double-encoded-images', ['--apply' => true])
            ->assertExitCode(0);

        $this->assertSame(['https://cdn.test/c.jpg'], $product->fresh()->images);

        $this->artisan('products:repair-double-encoded-images', ['--apply' => true, '--sample' => 5])
            ->assertExitCode(0);

        $this->assertSame(['https://cdn.test/c.jpg'], $product->fresh()->images);
    }

    private function createProduct(string $workspaceId, string $sku, mixed $images): Product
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
