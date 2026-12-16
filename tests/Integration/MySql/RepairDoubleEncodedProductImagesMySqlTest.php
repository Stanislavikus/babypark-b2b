<?php

namespace Tests\Integration\MySql;

use App\Models\Product;
use Database\Seeders\WorkspaceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\InteractsWithWorkspaceRbac;
use Tests\TestCase;

final class RepairDoubleEncodedProductImagesMySqlTest extends TestCase
{
    use InteractsWithWorkspaceRbac;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::connection()->getDriverName() !== 'mysql') {
            $this->markTestSkipped('MySQL-only integration test.');
        }

        $this->seed(WorkspaceSeeder::class);
    }

    #[Test]
    public function mysql_json_column_stores_double_encoding_as_json_string(): void
    {
        $workspace = $this->defaultWorkspace();
        $product = Product::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'onec_guid' => (string) Str::uuid(),
            'sku' => 'BP-MYSQL-DBL',
            'name' => 'MySQL double encoding',
            'is_active' => true,
        ]);

        $doubleEncoded = json_encode(
            json_encode(['https://a/1.jpg'], JSON_THROW_ON_ERROR),
            JSON_THROW_ON_ERROR,
        );
        DB::table('products')->where('id', $product->id)->update(['images' => $doubleEncoded]);

        $jsonType = DB::selectOne(
            'select JSON_TYPE(images) as images_type from products where id = ?',
            [$product->id],
        );

        $this->assertSame('STRING', $jsonType->images_type ?? null);

        Artisan::call('products:repair-double-encoded-images', ['--apply' => true]);

        $jsonTypeAfter = DB::selectOne(
            'select JSON_TYPE(images) as images_type from products where id = ?',
            [$product->id],
        );

        $this->assertSame('ARRAY', $jsonTypeAfter->images_type ?? null);
        $this->assertSame(['https://a/1.jpg'], $product->fresh()->images);
    }
}
