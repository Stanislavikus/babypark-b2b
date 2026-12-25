<?php

namespace Tests\Feature\Ai;

use App\Enums\FieldObjectType;
use App\Enums\LocalizedProductField;
use App\Enums\LocalizedValueOrigin;
use App\Models\Brand;
use App\Models\Category;
use App\Models\FieldBinding;
use App\Models\Product;
use App\Models\ProductPreparation;
use App\Services\Ai\AiCallFailed;
use App\Services\Ai\Texts\ProductTextWriter;
use App\Services\Catalog\Preparation\ProductPreparationService;
use App\Services\Fields\GovernedDynamicFieldValueWriter;
use App\Services\Localization\ProductLocalizedValueWriter;
use Database\Seeders\FieldDefinitionSeeder;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;

/** A furniture shop on purpose: nothing here may depend on the trade of the first client. */
final class ProductTextsTest extends AiTestCase
{
    private Product $product;

    private ProductTextWriter $writer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(FieldDefinitionSeeder::class);
        $this->budget('10');
        $this->product = Product::query()->create([
            'workspace_id' => $this->workspace->id, 'sku' => 'T-1', 'name' => 'Стіл Nordo Oak 140',
            'brand_id' => Brand::query()->create(['workspace_id' => $this->workspace->id, 'name' => 'Nordo', 'is_active' => true])->id,
            'category_id' => Category::query()->create(['workspace_id' => $this->workspace->id, 'name' => 'Столи'])->id,
        ]);
        $this->writer = app(ProductTextWriter::class);
    }

    /** @param array<string, string> $values */
    private function facts(array $values = ['material' => 'дуб', 'style' => 'лофт', 'pattern' => 'смуга 4 мм']): void
    {
        foreach ($values as $code => $value) {
            $binding = FieldBinding::withoutWorkspaceScope()->where('object_type', FieldObjectType::Product)
                ->whereHas('fieldDefinition', static fn ($query) => $query->where('code', $code))->sole();
            app(GovernedDynamicFieldValueWriter::class)->set((string) $this->workspace->id, FieldObjectType::Product, $this->product->id, $binding->id, $value);
        }
    }

    /** @param array<string, mixed> $change changes of the Ukrainian texts */
    private function answer(array $change = []): void
    {
        $texts = [
            'description_paragraphs' => ['Стіл із дуба в стилі лофт.'], 'description_points' => ['Матеріал: дуб', 'Смуга 4 мм'],
            'meta_title' => 'Стіл Nordo Oak 140', 'meta_description' => 'Стіл Nordo Oak 140 із дуба.',
        ];
        $this->aiModel();
        Http::fake([self::ANTHROPIC => Http::response($this->anthropicAnswer(json_encode([
            'uk' => [...$texts, ...$change], 'ru' => $texts, 'en' => $texts, 'de' => $texts,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)))]);
    }

    #[Test]
    public function missing_texts_are_written_in_every_language_and_can_be_taken_back(): void
    {
        $this->facts();
        $this->answer();
        $draft = $this->writer->draft($this->workspace, $this->product);

        $this->assertSame([], $draft->rejected);
        $this->assertNull($this->product->refresh()->description);
        Http::assertSentCount(1);
        Http::assertSent(static fn (Request $request): bool => str_contains($text = json_encode($request->data(), JSON_UNESCAPED_UNICODE), 'дуб') && str_contains($text, 'Столи'));

        $this->assertGreaterThan(0, $this->writer->apply($this->workspace, $draft, $this->manager));
        $this->product->refresh();
        $this->assertSame('<p>Стіл із дуба в стилі лофт.</p><ul><li>Матеріал: дуб</li><li>Смуга 4 мм</li></ul>', $this->product->description);
        $this->assertSame('Стіл Nordo Oak 140', $this->product->meta_title);
        $this->assertSame([], $this->writer->missing($this->workspace, $this->product));

        // The second run has nothing to pay for.
        $this->writer->draft($this->workspace, $this->product);
        Http::assertSentCount(1);

        app(ProductPreparationService::class)->undo($this->workspace, ProductPreparation::query()->sole(), $this->manager);
        $this->product->refresh();
        $this->assertNull($this->product->description);
        $this->assertNull($this->product->meta_title);
        $this->assertSame('Стіл Nordo Oak 140', $this->product->name);
    }

    #[Test]
    public function a_text_of_a_person_is_neither_ordered_nor_replaced(): void
    {
        $this->facts();
        $this->answer();
        $values = app(ProductLocalizedValueWriter::class);
        $values->set($this->product, LocalizedProductField::MetaTitle, 'uk', 'Мій заголовок', LocalizedValueOrigin::Manual);
        $this->product->refresh();
        $this->assertNotContains('uk', $this->writer->missing($this->workspace, $this->product)['meta_title'] ?? []);

        $draft = $this->writer->draft($this->workspace, $this->product);
        // Written while the model was working.
        $values->set($this->product, LocalizedProductField::MetaDescription, 'uk', 'Мій опис', LocalizedValueOrigin::Manual);
        $this->writer->apply($this->workspace, $draft, $this->manager);
        $this->product->refresh();
        $this->assertSame('Мій заголовок', $this->product->meta_title);
        $this->assertSame('Мій опис', $this->product->meta_description);
    }

    #[Test]
    public function an_invented_number_a_long_title_and_foreign_markup_do_not_pass(): void
    {
        $this->facts();
        $this->answer([
            'meta_description' => 'Витримує 80 кг.', 'meta_title' => str_repeat('Стіл ', 20),
            'description_paragraphs' => ['Стіл <script>alert()</script> & лава'],
        ]);
        $draft = $this->writer->draft($this->workspace, $this->product);

        $reasons = array_column(array_filter($draft->rejected, static fn (array $item): bool => $item['locale'] === 'uk'), 'reason', 'field');
        $this->assertSame(['meta_title' => 'too_long', 'meta_description' => 'unknown_number'], $reasons);
        $this->assertStringStartsWith('<p>Стіл alert() &amp; лава</p>', $draft->texts['description']['uk']);
    }

    #[Test]
    public function without_characteristics_no_description_is_ordered(): void
    {
        $this->facts(['material' => 'дуб']);

        $this->assertSame(['meta_title', 'meta_description'], array_keys($this->writer->missing($this->workspace, $this->product)));
    }

    #[Test]
    public function the_command_pays_only_when_it_is_told_to(): void
    {
        $this->facts();
        $this->answer();

        $this->artisan('products:write-texts', ['ids' => [$this->product->id]])->expectsOutputToContain('Highest cost')->assertSuccessful();
        $this->artisan('products:write-texts', ['ids' => [$this->product->id], '--apply' => $this->manager->id])->assertFailed();
        Http::assertNothingSent();

        $this->artisan('products:write-texts', ['ids' => [$this->product->id], '--pay' => true, '--apply' => $this->manager->id])->assertSuccessful();
        $this->assertSame('Стіл Nordo Oak 140', $this->product->refresh()->meta_title);
    }

    #[Test]
    public function nothing_is_sent_without_a_model_or_over_the_limit(): void
    {
        $this->facts();
        Http::fake();
        try {
            $this->writer->draft($this->workspace, $this->product);
            $this->fail('A model is needed.');
        } catch (AiCallFailed) {
        }

        $this->budget('0.000001');
        $this->aiModel();
        $this->expectException(AiCallFailed::class);
        try {
            $this->writer->draft($this->workspace, $this->product);
        } finally {
            Http::assertNothingSent();
        }
    }
}
