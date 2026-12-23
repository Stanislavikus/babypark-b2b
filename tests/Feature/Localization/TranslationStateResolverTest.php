<?php

namespace Tests\Feature\Localization;

use App\Enums\LocalizedProductField;
use App\Enums\LocalizedValueOrigin;
use App\Enums\TranslationState;
use App\Models\Product;
use App\Services\Localization\ProductLocalizedValueWriter;
use App\Services\Localization\TranslationStateResolver;
use App\Support\Localization\TextFingerprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\CreatesLocalizedProductFixtures;
use Tests\TestCase;

final class TranslationStateResolverTest extends TestCase
{
    use CreatesLocalizedProductFixtures;
    use RefreshDatabase;

    private function resolver(): TranslationStateResolver
    {
        return new TranslationStateResolver;
    }

    #[Test]
    public function a_locale_without_text_is_missing_whatever_the_provenance_says(): void
    {
        $this->assertSame(TranslationState::Missing, $this->resolver()->resolve([], 'ru', null));
        $this->assertSame(TranslationState::Missing, $this->resolver()->resolve(['uk' => 'А', 'ru' => ''], 'ru', null));
        $this->assertSame(TranslationState::Missing, $this->resolver()->resolve(['uk' => 'А', 'ru' => '  '], 'ru', ['source_locale' => 'uk', 'source_hash' => TextFingerprint::hash('А')]));
    }

    #[Test]
    public function a_value_without_a_source_is_current(): void
    {
        $this->assertSame(TranslationState::Current, $this->resolver()->resolve(['uk' => 'А'], 'uk', null));
        $this->assertSame(TranslationState::Current, $this->resolver()->resolve(['uk' => 'А', 'ru' => 'Б'], 'ru', ['source_locale' => null, 'source_hash' => null]));
        $this->assertSame(TranslationState::Current, $this->resolver()->resolve(['uk' => 'А', 'ru' => 'Б'], 'ru', ['source_locale' => 'uk', 'source_hash' => null]));
    }

    #[Test]
    public function a_value_is_outdated_when_the_source_text_no_longer_matches_the_stored_hash(): void
    {
        $provenance = ['source_locale' => 'uk', 'source_hash' => TextFingerprint::hash('Коляска')];

        $this->assertSame(TranslationState::Current, $this->resolver()->resolve(['uk' => 'Коляска', 'ru' => 'Коляска RU'], 'ru', $provenance));
        $this->assertSame(TranslationState::Outdated, $this->resolver()->resolve(['uk' => 'Коляска нова', 'ru' => 'Коляска RU'], 'ru', $provenance));
        $this->assertSame(TranslationState::Outdated, $this->resolver()->resolve(['ru' => 'Коляска RU'], 'ru', $provenance), 'A removed source text also makes the translation outdated.');
    }

    #[Test]
    public function the_state_does_not_depend_on_the_key_order_of_the_translation_object(): void
    {
        $provenance = ['source_locale' => 'uk', 'source_hash' => TextFingerprint::hash('Коляска')];
        $orders = [['uk', 'ru', 'de'], ['uk', 'de', 'ru'], ['ru', 'uk', 'de'], ['ru', 'de', 'uk'], ['de', 'uk', 'ru'], ['de', 'ru', 'uk']];

        foreach ($orders as $order) {
            $texts = ['uk' => 'Коляска', 'ru' => 'Коляска RU', 'de' => 'Kinderwagen'];
            $current = array_replace(array_flip($order), $texts);
            $changedSource = array_replace(array_flip($order), $texts, ['uk' => 'Коляска нова']);
            $label = implode(',', $order);

            $this->assertSame(TranslationState::Current, $this->resolver()->resolve($current, 'ru', $provenance), $label);
            $this->assertSame(TranslationState::Outdated, $this->resolver()->resolve($changedSource, 'ru', $provenance), $label);
            $this->assertSame(TranslationState::Current, $this->resolver()->resolve($changedSource, 'de', null), $label);
            $this->assertSame(TranslationState::Missing, $this->resolver()->resolve($current, 'en', $provenance), $label);
        }
    }

    #[Test]
    public function whitespace_only_changes_of_the_source_do_not_make_a_value_outdated(): void
    {
        $provenance = ['source_locale' => 'uk', 'source_hash' => TextFingerprint::hash('Коляска дитяча')];

        $this->assertSame(TranslationState::Current, $this->resolver()->resolve(['uk' => "  Коляска \n  дитяча ", 'ru' => 'X'], 'ru', $provenance));
    }

    #[Test]
    public function the_state_follows_real_writes_end_to_end_and_is_never_stored(): void
    {
        $product = $this->localizedProduct($this->localizedWorkspace());
        $writer = app(ProductLocalizedValueWriter::class);
        $state = fn (string $locale): TranslationState => $this->resolver()->forProduct($product->fresh(), LocalizedProductField::Name, $locale);

        $this->assertSame(TranslationState::Missing, $state('ru'));

        $writer->set($product, 'name', 'ru', 'Коляска RU', LocalizedValueOrigin::Manual, sourceLocale: 'uk');
        $this->assertSame(TranslationState::Current, $state('ru'));

        // The primary text is edited the old way: the translation becomes outdated.
        $product->name = 'Коляска нова';
        $product->save();
        $this->assertSame(TranslationState::Outdated, $state('ru'));

        // Re-confirming the translation against the new source makes it current again.
        $writer->set($product, 'name', 'ru', 'Коляска RU нова', LocalizedValueOrigin::Manual, sourceLocale: 'uk');
        $this->assertSame(TranslationState::Current, $state('ru'));

        // Nothing about the state is persisted anywhere.
        $this->assertNotContains('state', DB::getSchemaBuilder()->getColumnListing('product_localized_value_provenance'));
        $this->assertNotContains('translation_state', DB::getSchemaBuilder()->getColumnListing('products'));
    }

    #[Test]
    public function resolving_a_state_writes_nothing(): void
    {
        $product = $this->localizedProduct($this->localizedWorkspace());
        app(ProductLocalizedValueWriter::class)->set($product, 'name', 'ru', 'RU', LocalizedValueOrigin::Manual, sourceLocale: 'uk');
        $before = [DB::table('products')->get()->toArray(), DB::table('product_localized_value_provenance')->get()->toArray()];

        DB::enableQueryLog();
        $this->resolver()->forProduct(Product::withoutWorkspaceScope()->findOrFail($product->id), LocalizedProductField::Name, 'ru');
        $writes = collect(DB::getQueryLog())->filter(fn (array $q): bool => preg_match('/^\s*(insert|update|delete)/i', $q['query']) === 1);
        DB::disableQueryLog();

        $this->assertCount(0, $writes);
        $this->assertEquals($before, [DB::table('products')->get()->toArray(), DB::table('product_localized_value_provenance')->get()->toArray()]);
    }
}
