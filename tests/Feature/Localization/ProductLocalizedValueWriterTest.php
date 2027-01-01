<?php

namespace Tests\Feature\Localization;

use App\Enums\LocalizedProductField;
use App\Enums\LocalizedValueOrigin;
use App\Models\Product;
use App\Models\ProductLocalizedValueProvenance;
use App\Models\User;
use App\Services\Localization\Exceptions\LocalizedValueException;
use App\Services\Localization\LocalizedValueWriteResult;
use App\Services\Localization\LocalizedWriteContext;
use App\Services\Localization\ProductLocalizedValueWriter;
use App\Support\Localization\TextFingerprint;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\CreatesLocalizedProductFixtures;
use Tests\TestCase;

class ProductLocalizedValueWriterTest extends TestCase
{
    use CreatesLocalizedProductFixtures;
    use RefreshDatabase;

    private function writer(): ProductLocalizedValueWriter
    {
        return app(ProductLocalizedValueWriter::class);
    }

    private function assertRejected(string $reason, callable $operation): void
    {
        try {
            $operation();
        } catch (LocalizedValueException $exception) {
            $this->assertSame($reason, $exception->reason, $exception->getMessage());

            return;
        }

        $this->fail("Expected a LocalizedValueException with reason [{$reason}].");
    }

    // ---------------------------------------------------------------
    // Invariant 1: only supported locale keys, only non-empty strings
    // ---------------------------------------------------------------

    #[Test]
    public function set_stores_one_locale_and_keeps_the_others(): void
    {
        $product = $this->localizedProduct($this->localizedWorkspace());

        $result = $this->writer()->set($product, 'name', 'ru', 'Коляска RU', LocalizedValueOrigin::Manual);
        $this->writer()->set($product, LocalizedProductField::Name, 'de', 'Kinderwagen', LocalizedValueOrigin::Manual);

        $this->assertSame(LocalizedValueWriteResult::Created, $result->status);
        $this->assertSameMap(
            ['uk' => 'Коляска', 'ru' => 'Коляска RU', 'de' => 'Kinderwagen'],
            $this->storedTranslations($product, 'name'),
        );
    }

    #[Test]
    public function an_unsupported_locale_is_rejected_and_nothing_is_written(): void
    {
        $product = $this->localizedProduct($this->localizedWorkspace());

        $this->assertRejected(LocalizedValueException::UNSUPPORTED_LOCALE, fn () => $this->writer()->set($product, 'name', 'ua', 'X', LocalizedValueOrigin::Manual));
        $this->assertRejected(LocalizedValueException::UNSUPPORTED_LOCALE, fn () => $this->writer()->set($product, 'name', 'uk_UA', 'X', LocalizedValueOrigin::Manual));

        $this->assertSameMap(['uk' => 'Коляска'], $this->storedTranslations($product, 'name'));
        $this->assertSame(1, $this->provenanceCount($product));
    }

    #[Test]
    public function a_supported_but_not_enabled_locale_is_rejected_for_this_workspace(): void
    {
        $product = $this->localizedProduct($this->localizedWorkspace(['uk', 'ru']));

        $this->assertRejected(LocalizedValueException::LOCALE_NOT_ENABLED, fn () => $this->writer()->set($product, 'name', 'de', 'Kinderwagen', LocalizedValueOrigin::Manual));

        $this->assertSameMap(['uk' => 'Коляска'], $this->storedTranslations($product, 'name'));
    }

    #[Test]
    public function an_empty_or_whitespace_text_deletes_the_key_and_its_provenance(): void
    {
        $product = $this->localizedProduct($this->localizedWorkspace());
        $this->writer()->set($product, 'name', 'ru', 'Коляска RU', LocalizedValueOrigin::Manual);
        $this->writer()->set($product, 'name', 'en', 'Stroller', LocalizedValueOrigin::Manual);
        $this->assertNotNull($this->provenanceRow($product, 'name', 'ru'));

        $this->writer()->set($product, 'name', 'ru', '', LocalizedValueOrigin::Manual);
        $this->writer()->set($product, 'name', 'en', "  \n\t ", LocalizedValueOrigin::Manual);

        $this->assertSameMap(['uk' => 'Коляска'], $this->storedTranslations($product, 'name'));
        $this->assertNull($this->provenanceRow($product, 'name', 'ru'));
        $this->assertNull($this->provenanceRow($product, 'name', 'en'));
    }

    #[Test]
    public function stray_keys_and_empty_values_are_dropped_from_the_object_on_the_next_write(): void
    {
        $product = $this->localizedProduct($this->localizedWorkspace());
        DB::table('products')->where('id', $product->id)->update([
            'name_translations' => json_encode(['uk' => 'Коляска', 'ua' => 'stray', 'en' => '', 'ru' => 12], JSON_UNESCAPED_UNICODE),
        ]);

        $this->writer()->set($product->fresh(), 'name', 'de', 'Kinderwagen', LocalizedValueOrigin::Manual);

        $this->assertSameMap(['uk' => 'Коляска', 'de' => 'Kinderwagen'], $this->storedTranslations($product, 'name'));
    }

    #[Test]
    public function a_new_product_never_has_null_translation_columns(): void
    {
        $product = $this->localizedProduct($this->localizedWorkspace());

        $row = DB::table('products')->where('id', $product->id)->first();

        // MySQL normalises the stored text of a JSON column (`{"uk": "…"}`), so the shape is checked on
        // the decoded value: always a JSON OBJECT (never NULL, never `[]`), with exactly these keys.
        $this->assertSameJsonObject(['uk' => 'Коляска'], $row->name_translations);
        $this->assertSameJsonObject([], $row->description_translations);
        $this->assertSameJsonObject([], $row->meta_title_translations);
        $this->assertSameJsonObject([], $row->meta_description_translations);
    }

    // ---------------------------------------------------------------
    // Invariant 2: projection computed in the same transaction
    // ---------------------------------------------------------------

    #[Test]
    public function writing_the_primary_locale_updates_the_projection(): void
    {
        $product = $this->localizedProduct($this->localizedWorkspace());

        $this->writer()->set($product, 'name', 'uk', 'Нова назва', LocalizedValueOrigin::Manual);

        $this->assertSame('Нова назва', $this->storedProjection($product, 'name'));
        $this->assertSame('Нова назва', $product->name);
    }

    #[Test]
    public function writing_a_secondary_locale_leaves_the_projection_alone_while_the_primary_exists(): void
    {
        $product = $this->localizedProduct($this->localizedWorkspace());

        $result = $this->writer()->set($product, 'name', 'ru', 'Коляска RU', LocalizedValueOrigin::Manual);

        $this->assertFalse($result->projectionChanged);
        $this->assertSame('Коляска', $this->storedProjection($product, 'name'));
    }

    #[Test]
    public function writing_ru_while_uk_is_empty_projects_the_first_non_empty_locale(): void
    {
        $product = $this->localizedProduct($this->localizedWorkspace(), ['description' => null]);
        $this->assertNull($this->storedProjection($product, 'description'));

        $result = $this->writer()->set($product, 'description', 'ru', '<p>Описание</p>', LocalizedValueOrigin::Manual);

        $this->assertTrue($result->projectionChanged);
        $this->assertSameMap(['ru' => '<p>Описание</p>'], $this->storedTranslations($product, 'description'));
        $this->assertSame('<p>Описание</p>', $this->storedProjection($product, 'description'));
    }

    #[Test]
    public function clearing_the_primary_locale_while_ru_exists_projects_ru_and_keeps_name_not_null(): void
    {
        $product = $this->localizedProduct($this->localizedWorkspace());
        $this->writer()->set($product, 'name', 'ru', 'Коляска RU', LocalizedValueOrigin::Manual);

        $result = $this->writer()->clear($product, 'name', 'uk');

        $this->assertSame(LocalizedValueWriteResult::Deleted, $result->status);
        $this->assertTrue($result->projectionChanged);
        $this->assertSameMap(['ru' => 'Коляска RU'], $this->storedTranslations($product, 'name'));
        $this->assertSame('Коляска RU', $this->storedProjection($product, 'name'));
        $this->assertNull($this->provenanceRow($product, 'name', 'uk'));
    }

    #[Test]
    public function clearing_the_only_name_value_is_rejected_without_any_change(): void
    {
        $product = $this->localizedProduct($this->localizedWorkspace());

        $this->assertRejected(LocalizedValueException::PROJECTION_WOULD_BE_EMPTY, fn () => $this->writer()->clear($product, 'name', 'uk'));
        $this->assertRejected(LocalizedValueException::PROJECTION_WOULD_BE_EMPTY, fn () => $this->writer()->set($product, 'name', 'uk', '   ', LocalizedValueOrigin::Manual));

        $this->assertSameMap(['uk' => 'Коляска'], $this->storedTranslations($product, 'name'));
        $this->assertSame('Коляска', $this->storedProjection($product, 'name'));
        $this->assertNotNull($this->provenanceRow($product, 'name', 'uk'));
    }

    #[Test]
    public function clearing_the_last_value_of_an_optional_field_empties_its_projection(): void
    {
        $product = $this->localizedProduct($this->localizedWorkspace(), ['meta_title' => 'SEO']);

        $this->writer()->clear($product, 'meta_title', 'uk');

        $this->assertSameMap([], $this->storedTranslations($product, 'meta_title'));
        $this->assertNull($this->storedProjection($product, 'meta_title'));
    }

    #[Test]
    public function the_order_of_content_locales_decides_the_fallback_projection(): void
    {
        $productA = $this->localizedProduct($this->localizedWorkspace(['uk', 'ru', 'en', 'de']), ['description' => null]);
        $this->writer()->set($productA, 'description', 'en', 'English', LocalizedValueOrigin::Manual);
        $this->writer()->set($productA, 'description', 'ru', 'Русский', LocalizedValueOrigin::Manual);
        $this->assertSame('Русский', $this->storedProjection($productA, 'description'));

        $productB = $this->localizedProduct($this->localizedWorkspace(['uk', 'en', 'ru', 'de']), ['description' => null]);
        $this->writer()->set($productB, 'description', 'ru', 'Русский', LocalizedValueOrigin::Manual);
        $this->writer()->set($productB, 'description', 'en', 'English', LocalizedValueOrigin::Manual);
        $this->assertSame('English', $this->storedProjection($productB, 'description'));

        // Re-ordering the workspace takes effect on the next write.
        $productB->workspace->update(['content_locales' => ['uk', 'de', 'ru', 'en']]);
        $this->writer()->set($productB, 'description', 'de', 'Deutsch', LocalizedValueOrigin::Manual);
        $this->assertSame('Deutsch', $this->storedProjection($productB, 'description'));
    }

    #[Test]
    public function a_failed_provenance_write_rolls_back_the_value_and_the_projection(): void
    {
        $product = $this->localizedProduct($this->localizedWorkspace());

        try {
            // Unknown user id: the foreign key on confirmed_by_user_id rejects the provenance row.
            $this->writer()->set($product, 'name', 'uk', 'Не збережеться', LocalizedValueOrigin::Manual, actorId: 999_999);
            $this->fail('Expected the provenance foreign key to reject the write.');
        } catch (QueryException) {
            // expected
        }

        $this->assertSameMap(['uk' => 'Коляска'], $this->storedTranslations($product, 'name'));
        $this->assertSame('Коляска', $this->storedProjection($product, 'name'));
    }

    // ---------------------------------------------------------------
    // Invariant 3: row lock, two locales of one field never lose each other
    // ---------------------------------------------------------------

    #[Test]
    public function two_locales_written_through_stale_instances_are_both_kept(): void
    {
        $product = $this->localizedProduct($this->localizedWorkspace());
        $first = Product::withoutWorkspaceScope()->findOrFail($product->id);
        $second = Product::withoutWorkspaceScope()->findOrFail($product->id);

        // Both instances were loaded before either write: a writer that merged into the instance's
        // own copy of the object would lose ru.
        $this->writer()->set($first, 'name', 'ru', 'Русский', LocalizedValueOrigin::Manual);
        $this->writer()->set($second, 'name', 'en', 'English', LocalizedValueOrigin::Manual);

        $this->assertSameMap(
            ['uk' => 'Коляска', 'ru' => 'Русский', 'en' => 'English'],
            $this->storedTranslations($product, 'name'),
        );
        $this->assertSameMap(['uk' => 'Коляска', 'ru' => 'Русский', 'en' => 'English'], $second->name_translations);
        $this->assertSame(1, $this->provenanceCountFor($product, 'name', 'ru'));
        $this->assertSame(1, $this->provenanceCountFor($product, 'name', 'en'));
    }

    private function provenanceCountFor(Product $product, string $field, string $locale): int
    {
        return ProductLocalizedValueProvenance::withoutWorkspaceScope()
            ->where('product_id', $product->id)->where('field', $field)->where('locale', $locale)->count();
    }

    #[Test]
    public function the_writer_re_reads_the_row_it_locked_not_the_callers_copy(): void
    {
        $product = $this->localizedProduct($this->localizedWorkspace());
        $stale = Product::withoutWorkspaceScope()->findOrFail($product->id);

        DB::table('products')->where('id', $product->id)->update([
            'name_translations' => json_encode(['uk' => 'Коляска', 'de' => 'Von woanders'], JSON_UNESCAPED_UNICODE),
        ]);

        $this->writer()->set($stale, 'name', 'ru', 'Русский', LocalizedValueOrigin::Manual);

        $this->assertSameMap(['uk' => 'Коляска', 'ru' => 'Русский', 'de' => 'Von woanders'], $this->storedTranslations($product, 'name'));
    }

    // ---------------------------------------------------------------
    // Invariant 4: provenance
    // ---------------------------------------------------------------

    #[Test]
    public function every_write_creates_one_provenance_row_and_a_rewrite_updates_it(): void
    {
        $product = $this->localizedProduct($this->localizedWorkspace());

        $this->writer()->set($product, 'name', 'ru', 'Русский', LocalizedValueOrigin::Import);
        $row = $this->provenanceRow($product, 'name', 'ru');
        $this->assertSame(LocalizedValueOrigin::Import, $row->origin);
        $this->assertNull($row->source_locale);
        $this->assertNull($row->source_hash);
        $this->assertNull($row->confirmed_by_user_id);
        $this->assertNull($row->confirmed_at);

        $this->writer()->set($product, 'name', 'ru', 'Русский 2', LocalizedValueOrigin::Manual);

        $this->assertSame(1, $this->provenanceCountFor($product, 'name', 'ru'));
        $this->assertSame(LocalizedValueOrigin::Manual, $this->provenanceRow($product, 'name', 'ru')->origin);
    }

    #[Test]
    public function an_identical_rewrite_is_a_no_op_and_keeps_the_confirmation_time(): void
    {
        $product = $this->localizedProduct($this->localizedWorkspace());
        $user = User::factory()->create();

        $this->writer()->set($product, 'name', 'ru', 'Русский', LocalizedValueOrigin::Manual, actorId: $user->id);
        $confirmedAt = $this->provenanceRow($product, 'name', 'ru')->confirmed_at;

        $this->travel(5)->minutes();
        $result = $this->writer()->set($product, 'name', 'ru', 'Русский', LocalizedValueOrigin::Manual, actorId: $user->id);

        $this->assertSame(LocalizedValueWriteResult::NoOp, $result->status);
        $this->assertEquals($confirmedAt, $this->provenanceRow($product, 'name', 'ru')->confirmed_at);
    }

    #[Test]
    public function source_hash_is_the_sha256_of_the_normalized_source_text(): void
    {
        $product = $this->localizedProduct($this->localizedWorkspace(), ['name' => "  Коляска   дитяча \n синя  "]);

        $this->writer()->set($product, 'name', 'ru', 'Коляска детская синяя', LocalizedValueOrigin::Manual, sourceLocale: 'uk');

        $row = $this->provenanceRow($product, 'name', 'ru');
        $this->assertSame('uk', $row->source_locale);
        $this->assertSame(hash('sha256', 'Коляска дитяча синя'), $row->source_hash);
        $this->assertSame(TextFingerprint::hash("Коляска\tдитяча синя"), $row->source_hash);
    }

    #[Test]
    public function a_source_locale_without_stored_text_or_equal_to_the_target_is_rejected(): void
    {
        $product = $this->localizedProduct($this->localizedWorkspace());

        $this->assertRejected(LocalizedValueException::SOURCE_TEXT_MISSING, fn () => $this->writer()->set($product, 'name', 'ru', 'X', LocalizedValueOrigin::Manual, sourceLocale: 'en'));
        $this->assertRejected(LocalizedValueException::INVALID_SOURCE_LOCALE, fn () => $this->writer()->set($product, 'name', 'ru', 'X', LocalizedValueOrigin::Manual, sourceLocale: 'ru'));
        $this->assertRejected(LocalizedValueException::UNSUPPORTED_LOCALE, fn () => $this->writer()->set($product, 'name', 'ru', 'X', LocalizedValueOrigin::Manual, sourceLocale: 'xx'));

        $this->assertSameMap(['uk' => 'Коляска'], $this->storedTranslations($product, 'name'));
    }

    #[Test]
    public function an_accepted_machine_text_needs_the_confirming_user_and_records_them(): void
    {
        $product = $this->localizedProduct($this->localizedWorkspace());
        $user = User::factory()->create();

        $this->assertRejected(LocalizedValueException::ACTOR_REQUIRED, fn () => $this->writer()->set($product, 'name', 'ru', 'X', LocalizedValueOrigin::AiAccepted, sourceLocale: 'uk'));

        $this->writer()->set(
            $product,
            'name',
            'ru',
            'Коляска RU',
            LocalizedValueOrigin::AiAccepted,
            sourceLocale: 'uk',
            actorId: $user->id,
            aiSuggestionId: 'suggestion-42',
        );

        $row = $this->provenanceRow($product, 'name', 'ru');
        $this->assertSame(LocalizedValueOrigin::AiAccepted, $row->origin);
        $this->assertSame($user->id, $row->confirmed_by_user_id);
        $this->assertNotNull($row->confirmed_at);
        $this->assertSame('suggestion-42', $row->ai_suggestion_id);
        $this->assertNull($this->provenanceRow($product, 'name', 'de'));
        // A machine text lands in the translation object only; the primary-locale projection is untouched.
        $this->assertSame('Коляска', $this->storedProjection($product, 'name'));
    }

    #[Test]
    public function the_provenance_table_holds_no_text_values(): void
    {
        $columns = Schema::getColumnListing('product_localized_value_provenance');

        $this->assertEqualsCanonicalizing(
            ['id', 'workspace_id', 'product_id', 'field', 'locale', 'origin', 'source_locale', 'source_hash', 'confirmed_by_user_id', 'confirmed_at', 'ai_suggestion_id', 'created_at', 'updated_at'],
            $columns,
        );
    }

    // ---------------------------------------------------------------
    // Invariant 5: workspace isolation
    // ---------------------------------------------------------------

    #[Test]
    public function provenance_always_carries_the_workspace_of_the_locked_product_row(): void
    {
        $workspace = $this->localizedWorkspace();
        $product = $this->localizedProduct($workspace);

        $this->writer()->set($product, 'name', 'ru', 'Русский', LocalizedValueOrigin::Manual);

        $this->assertSame($workspace->id, $this->provenanceRow($product, 'name', 'ru')->workspace_id);
    }

    #[Test]
    public function a_product_instance_that_claims_another_workspace_is_rejected(): void
    {
        $workspace = $this->localizedWorkspace();
        $other = $this->localizedWorkspace(name: 'Other');
        $product = $this->localizedProduct($workspace);

        $forged = Product::withoutWorkspaceScope()->findOrFail($product->id);
        $forged->workspace_id = $other->id;

        $this->assertRejected(LocalizedValueException::WORKSPACE_MISMATCH, fn () => $this->writer()->set($forged, 'name', 'ru', 'Русский', LocalizedValueOrigin::Manual));
        $this->assertRejected(LocalizedValueException::WORKSPACE_MISMATCH, fn () => $this->writer()->set($product, 'name', 'ru', 'Русский', LocalizedValueOrigin::Manual, workspaceId: $other->id));
        $this->assertRejected(LocalizedValueException::WORKSPACE_MISMATCH, fn () => $this->writer()->clear($product, 'name', 'uk', workspaceId: $other->id));

        $this->assertSameMap(['uk' => 'Коляска'], $this->storedTranslations($product, 'name'));
        $this->assertSame(0, ProductLocalizedValueProvenance::withoutWorkspaceScope()->where('workspace_id', $other->id)->count());
    }

    #[Test]
    public function the_database_refuses_provenance_whose_workspace_differs_from_the_products(): void
    {
        $workspace = $this->localizedWorkspace();
        $other = $this->localizedWorkspace(name: 'Other');
        $product = $this->localizedProduct($workspace);

        $this->expectException(QueryException::class);

        DB::table('product_localized_value_provenance')->insert([
            'workspace_id' => $other->id,
            'product_id' => $product->id,
            'field' => 'name',
            'locale' => 'ru',
            'origin' => 'manual',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    #[Test]
    public function a_locale_enabled_in_another_workspace_does_not_leak_into_this_one(): void
    {
        $ruEnabled = $this->localizedWorkspace(['uk', 'ru']);
        $ukOnly = $this->localizedWorkspace(['uk']);
        $productUkOnly = $this->localizedProduct($ukOnly);
        $productRu = $this->localizedProduct($ruEnabled);

        $this->writer()->set($productRu, 'name', 'ru', 'Русский', LocalizedValueOrigin::Manual);
        $this->assertRejected(LocalizedValueException::LOCALE_NOT_ENABLED, fn () => $this->writer()->set($productUkOnly, 'name', 'ru', 'Русский', LocalizedValueOrigin::Manual));
    }

    // ---------------------------------------------------------------
    // Invariant 6: F-1 limits
    // ---------------------------------------------------------------

    #[Test]
    public function the_existing_hard_limits_apply_per_character_not_per_byte(): void
    {
        $product = $this->localizedProduct($this->localizedWorkspace());
        $writer = $this->writer();

        $writer->set($product, 'name', 'ru', str_repeat('я', 255), LocalizedValueOrigin::Manual);
        $this->assertRejected(LocalizedValueException::VALUE_TOO_LONG, fn () => $writer->set($product, 'name', 'ru', str_repeat('я', 256), LocalizedValueOrigin::Manual));

        $writer->set($product, 'meta_title', 'ru', str_repeat('я', 70), LocalizedValueOrigin::Manual);
        $this->assertRejected(LocalizedValueException::VALUE_TOO_LONG, fn () => $writer->set($product, 'meta_title', 'ru', str_repeat('я', 71), LocalizedValueOrigin::Manual));

        $writer->set($product, 'meta_description', 'ru', str_repeat('я', 255), LocalizedValueOrigin::Manual);
        $this->assertRejected(LocalizedValueException::VALUE_TOO_LONG, fn () => $writer->set($product, 'meta_description', 'ru', str_repeat('я', 256), LocalizedValueOrigin::Manual));

        // Description has no hard limit in F-1.
        $writer->set($product, 'description', 'ru', str_repeat('<p>я</p>', 5_000), LocalizedValueOrigin::Manual);

        $this->assertSame(str_repeat('я', 255), $this->storedTranslations($product, 'name')['ru']);
        $this->assertSame(str_repeat('я', 70), $this->storedTranslations($product, 'meta_title')['ru']);
        $this->assertSame(str_repeat('я', 255), $this->storedTranslations($product, 'meta_description')['ru']);
        $this->assertSame(str_repeat('<p>я</p>', 5_000), $this->storedTranslations($product, 'description')['ru']);
    }

    #[Test]
    public function the_limits_come_from_field_limits_and_no_second_copy_of_the_numbers_exists(): void
    {
        $source = (string) file_get_contents(base_path('app/Services/Localization/ProductLocalizedValueWriter.php'));

        $this->assertStringContainsString('FieldLimits::hard(', $source);
        $this->assertDoesNotMatchRegularExpression('/\b(?:255|70|160)\b/', preg_replace('/^\s*(\*|\/\/).*$/m', '', $source));
    }

    #[Test]
    public function text_is_stored_exactly_as_given_like_the_manual_editor_does(): void
    {
        $product = $this->localizedProduct($this->localizedWorkspace());
        $html = '<h2>Заголовок</h2><p>Текст <strong>жирний</strong></p>';

        $this->writer()->set($product, 'description', 'ru', $html, LocalizedValueOrigin::Manual);

        $this->assertSame($html, $this->storedTranslations($product, 'description')['ru']);
    }

    // ---------------------------------------------------------------
    // Invariant 7: legacy write to the scalar column only
    // ---------------------------------------------------------------

    #[Test]
    public function creating_a_product_with_scalar_columns_fills_the_primary_locale_with_manual_provenance(): void
    {
        $workspace = $this->localizedWorkspace();
        $product = $this->localizedProduct($workspace, [
            'description' => '<p>Опис</p>',
            'meta_title' => 'SEO title',
            'meta_description' => 'SEO description',
        ]);

        $this->assertSameMap(['uk' => 'Коляска'], $this->storedTranslations($product, 'name'));
        $this->assertSameMap(['uk' => '<p>Опис</p>'], $this->storedTranslations($product, 'description'));
        $this->assertSameMap(['uk' => 'SEO title'], $this->storedTranslations($product, 'meta_title'));
        $this->assertSameMap(['uk' => 'SEO description'], $this->storedTranslations($product, 'meta_description'));

        foreach (['name', 'description', 'meta_title', 'meta_description'] as $field) {
            $row = $this->provenanceRow($product, $field, 'uk');
            $this->assertSame(LocalizedValueOrigin::Manual, $row->origin, $field);
            $this->assertSame($workspace->id, $row->workspace_id);
        }

        $this->assertSame(4, $this->provenanceCount($product));
    }

    #[Test]
    public function a_legacy_save_of_the_column_updates_only_the_primary_locale(): void
    {
        $product = $this->localizedProduct($this->localizedWorkspace());
        $this->writer()->set($product, 'name', 'ru', 'Русский', LocalizedValueOrigin::Manual);

        $product->name = 'Переписана назва';
        $product->save();

        $this->assertSameMap(['uk' => 'Переписана назва', 'ru' => 'Русский'], $this->storedTranslations($product, 'name'));
        $this->assertSame('Переписана назва', $this->storedProjection($product, 'name'));
        $this->assertSame(LocalizedValueOrigin::Manual, $this->provenanceRow($product, 'name', 'uk')->origin);
    }

    #[Test]
    public function a_legacy_save_through_a_stale_instance_does_not_wipe_other_locales(): void
    {
        $product = $this->localizedProduct($this->localizedWorkspace());
        $stale = Product::withoutWorkspaceScope()->findOrFail($product->id);

        $this->writer()->set($product, 'name', 'ru', 'Русский', LocalizedValueOrigin::Manual);

        $stale->name = 'З застарілої копії';
        $stale->save();

        $this->assertSameMap(['uk' => 'З застарілої копії', 'ru' => 'Русский'], $this->storedTranslations($product, 'name'));
    }

    #[Test]
    public function a_legacy_clear_of_the_column_removes_the_primary_key_and_provenance(): void
    {
        $product = $this->localizedProduct($this->localizedWorkspace(), ['description' => '<p>Опис</p>']);
        $this->writer()->set($product, 'description', 'ru', '<p>Описание</p>', LocalizedValueOrigin::Manual);

        $product->description = null;
        $product->save();

        $this->assertSameMap(['ru' => '<p>Описание</p>'], $this->storedTranslations($product, 'description'));
        $this->assertNull($this->provenanceRow($product, 'description', 'uk'));
        // The projection falls back to the first non-empty locale, as for any other write.
        $this->assertSame('<p>Описание</p>', $this->storedProjection($product, 'description'));

        $other = $this->localizedProduct($this->localizedWorkspace(), ['description' => '<p>Опис</p>']);
        $other->description = null;
        $other->save();

        $this->assertSameMap([], $this->storedTranslations($other, 'description'));
        $this->assertNull($this->storedProjection($other, 'description'));
    }

    #[Test]
    public function a_legacy_save_of_other_columns_does_not_touch_translations_or_provenance(): void
    {
        $product = $this->localizedProduct($this->localizedWorkspace());
        $this->writer()->set($product, 'name', 'ru', 'Русский', LocalizedValueOrigin::Manual);
        $before = DB::table('product_localized_value_provenance')->orderBy('id')->get()->toArray();

        $product->unit = 'кг';
        $product->save();

        $this->assertSameMap(['uk' => 'Коляска', 'ru' => 'Русский'], $this->storedTranslations($product, 'name'));
        $this->assertEquals($before, DB::table('product_localized_value_provenance')->orderBy('id')->get()->toArray());
    }

    #[Test]
    public function the_calling_code_can_state_a_more_precise_origin_for_legacy_writes(): void
    {
        $product = $this->localizedProduct($this->localizedWorkspace());

        LocalizedWriteContext::withOrigin(LocalizedValueOrigin::Import, function () use ($product): void {
            $product->name = 'З імпорту';
            $product->save();
        });

        $this->assertSame(LocalizedValueOrigin::Import, $this->provenanceRow($product, 'name', 'uk')->origin);

        $product->name = 'Знову вручну';
        $product->save();

        $this->assertSame(LocalizedValueOrigin::Manual, $this->provenanceRow($product, 'name', 'uk')->origin);
    }

    #[Test]
    public function a_legacy_save_by_a_signed_in_staff_user_records_who_confirmed_it(): void
    {
        $product = $this->localizedProduct($this->localizedWorkspace());
        $user = User::factory()->create();
        Auth::login($user);

        $product->name = 'Зміна від користувача';
        $product->save();

        $this->assertSame($user->id, $this->provenanceRow($product, 'name', 'uk')->confirmed_by_user_id);
    }

    #[Test]
    public function the_writers_own_save_is_not_reprocessed_as_a_legacy_write(): void
    {
        $product = $this->localizedProduct($this->localizedWorkspace());
        $user = User::factory()->create();

        $this->writer()->set($product, 'name', 'uk', 'Від ШІ', LocalizedValueOrigin::AiAccepted, actorId: $user->id);

        $row = $this->provenanceRow($product, 'name', 'uk');
        $this->assertSame(LocalizedValueOrigin::AiAccepted, $row->origin);
        $this->assertSame($user->id, $row->confirmed_by_user_id);
        $this->assertFalse(LocalizedWriteContext::isSuppressed());
    }

    #[Test]
    public function the_suppression_switch_is_released_when_the_writer_fails(): void
    {
        $product = $this->localizedProduct($this->localizedWorkspace());

        try {
            $this->writer()->set($product, 'name', 'uk', 'X', LocalizedValueOrigin::Manual, actorId: 999_999);
        } catch (QueryException) {
        }

        $this->assertFalse(LocalizedWriteContext::isSuppressed());

        $product->name = 'Після помилки';
        $product->save();

        $this->assertSameMap(['uk' => 'Після помилки'], $this->storedTranslations($product, 'name'));
    }

    #[Test]
    public function deleting_a_product_removes_its_provenance(): void
    {
        $product = $this->localizedProduct($this->localizedWorkspace());
        $this->assertGreaterThan(0, $this->provenanceCount($product));

        $product->delete();

        $this->assertSame(0, ProductLocalizedValueProvenance::withoutWorkspaceScope()->where('product_id', $product->id)->count());
    }
}
