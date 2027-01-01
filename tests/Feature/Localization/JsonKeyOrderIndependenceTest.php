<?php

namespace Tests\Feature\Localization;

use App\Enums\LocalizedValueOrigin;
use App\Models\Product;
use App\Services\Localization\LocalizedValueWriteResult;
use App\Services\Localization\ProductLocalizedValueWriter;
use App\Services\Localization\ProductTranslationsBackfill;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\CreatesLocalizedProductFixtures;
use Tests\Concerns\EmulatesMysqlJsonNormalization;
use Tests\TestCase;

/**
 * The key order of a stored JSON object belongs to the database (MySQL: shorter keys first, then
 * alphabetical; SQLite: as written). Nothing in the localized content code may depend on it. These
 * tests run with the MySQL normalisation emulated on SQLite and aim at the places where an order
 * dependence would show: the fallback projection, change detection, legacy saves, the backfill.
 *
 * The whole writer / audit / editor / backfill suites are also run under the same emulation
 * (see tests/Feature/Localization/MysqlJsonOrder).
 */
final class JsonKeyOrderIndependenceTest extends TestCase
{
    use CreatesLocalizedProductFixtures;
    use EmulatesMysqlJsonNormalization;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->emulateMysqlJsonNormalization();
    }

    private function writer(): ProductLocalizedValueWriter
    {
        return app(ProductLocalizedValueWriter::class);
    }

    private function rawName(Product $product): mixed
    {
        return DB::table('products')->where('id', $product->id)->value('name_translations');
    }

    #[Test]
    public function the_emulation_hands_objects_back_in_mysql_order_and_format(): void
    {
        $product = $this->localizedProduct($this->localizedWorkspace());
        $this->writer()->set($product, 'name', 'ru', 'Русский', LocalizedValueOrigin::Manual);
        $this->writer()->set($product, 'name', 'de', 'Kinderwagen', LocalizedValueOrigin::Manual);

        // Written as uk, ru, de - stored as de, ru, uk, with MySQL's spacing.
        $this->assertSame('{"de": "Kinderwagen", "ru": "Русский", "uk": "Коляска"}', $this->rawName($product));
        $this->assertSame('{}', DB::table('products')->where('id', $product->id)->value('description_translations'));
    }

    #[Test]
    public function the_fallback_projection_follows_the_workspace_order_not_the_stored_order(): void
    {
        $product = $this->localizedProduct($this->localizedWorkspace(['uk', 'ru', 'en', 'de']));
        $this->writer()->set($product, 'name', 'de', 'Kinderwagen', LocalizedValueOrigin::Manual);
        $this->writer()->set($product, 'name', 'ru', 'Русский', LocalizedValueOrigin::Manual);
        $this->assertSame(['de', 'ru', 'uk'], array_keys((array) json_decode((string) $this->rawName($product), true)), 'premise: the database stores de first');

        $this->writer()->clear($product, 'name', 'uk');

        // Workspace order is uk, ru, en, de: after uk the next one is ru, although de is stored first.
        $this->assertSame('Русский', $this->storedProjection($product, 'name'));
        $this->assertSameMap(['ru' => 'Русский', 'de' => 'Kinderwagen'], $this->storedTranslations($product, 'name'));
    }

    #[Test]
    public function an_identical_write_is_a_no_op_although_the_database_reordered_the_keys(): void
    {
        $product = $this->localizedProduct($this->localizedWorkspace());
        $this->writer()->set($product, 'name', 'ru', 'Русский', LocalizedValueOrigin::Manual);
        $rawBefore = $this->rawName($product);
        $updatedAtBefore = DB::table('products')->where('id', $product->id)->value('updated_at');
        $this->travel(10)->minutes(); // any UPDATE of the row would now stamp a different updated_at

        $result = $this->writer()->set(Product::withoutWorkspaceScope()->findOrFail($product->id), 'name', 'ru', 'Русский', LocalizedValueOrigin::Manual);

        $this->assertSame(LocalizedValueWriteResult::NoOp, $result->status);
        $this->assertSame($rawBefore, $this->rawName($product));
        $this->assertSame($updatedAtBefore, DB::table('products')->where('id', $product->id)->value('updated_at'));
    }

    #[Test]
    public function a_legacy_save_keeps_every_other_locale_when_the_objects_are_stored_in_database_order(): void
    {
        $product = $this->localizedProduct($this->localizedWorkspace());
        $this->writer()->set($product, 'name', 'ru', 'Русский', LocalizedValueOrigin::Manual);
        $this->writer()->set($product, 'name', 'de', 'Kinderwagen', LocalizedValueOrigin::Manual);

        $stale = Product::withoutWorkspaceScope()->findOrFail($product->id);
        $stale->name = 'Нова назва';
        $stale->save();

        $this->assertSameMap(
            ['uk' => 'Нова назва', 'ru' => 'Русский', 'de' => 'Kinderwagen'],
            $this->storedTranslations($product, 'name'),
        );
        $this->assertSame('Нова назва', $this->storedProjection($product, 'name'));
    }

    #[Test]
    public function the_backfill_leaves_objects_alone_that_the_database_reordered(): void
    {
        $product = $this->localizedProduct($this->localizedWorkspace());
        $this->writer()->set($product, 'name', 'ru', 'Русский', LocalizedValueOrigin::Manual);
        $rawBefore = $this->rawName($product);

        $stats = app(ProductTranslationsBackfill::class)->run();

        $this->assertSame(0, $stats['values_copied']);
        $this->assertSame(0, $stats['products_updated']);
        $this->assertSame($rawBefore, $this->rawName($product));
    }
}
