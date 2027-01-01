<?php

namespace Tests\Feature\Catalog;

use App\Enums\AttributeDataType;
use App\Enums\LocalizedProductField;
use App\Enums\LocalizedValueOrigin;
use App\Enums\ProductLifecycleStatus;
use App\Filament\Pages\Ai\ManageNames;
use App\Models\Brand;
use App\Models\Category;
use App\Models\DataSource;
use App\Models\FieldDefinition;
use App\Models\Product;
use App\Models\ProductFieldValue;
use App\Models\ProductPreparation;
use App\Models\ProductVariant;
use App\Models\SourceRecord;
use App\Models\VariantFieldValue;
use App\Services\Ai\Names\NameSettings;
use App\Services\Ai\Process\ProcessVersions;
use App\Services\Catalog\Preparation\ProductPreparationService;
use App\Services\Localization\LocalizedWriteContext;
use App\Services\Localization\ProductLocalizedValueWriter;
use Database\Seeders\FieldDefinitionSeeder;
use Illuminate\Support\Str;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Ai\AiTestCase;

/** A tool shop on purpose: nothing here may depend on the trade of the first client. */
final class ProductPreparationTest extends AiTestCase
{
    private DataSource $source;

    private Category $drills;

    private Brand $bosch;

    protected function setUp(): void
    {
        parent::setUp();
        $this->source = DataSource::query()->create(['workspace_id' => $this->workspace->id, 'code' => 'erp', 'type' => 'odoo', 'name' => 'ERP', 'is_active' => true]);
        $this->drills = Category::query()->create(['workspace_id' => $this->workspace->id, 'name' => 'Дрилі']);
        $this->bosch = Brand::query()->create(['workspace_id' => $this->workspace->id, 'name' => 'Bosch', 'is_active' => true]);
    }

    /** @return array<string, mixed> */
    private function settings(array $settings = [], ?int $category = null): array
    {
        return [
            'types' => [[
                ...NameSettings::newWord('дриль'), 'id' => 'drill', 'category' => $category ?? $this->drills->id,
                'words' => ['uk' => 'дриль', 'ru' => 'дрель', 'en' => 'drill', 'de' => 'Bohrmaschine'],
            ]],
            ...$settings,
        ];
    }

    private function publish(array $settings): void
    {
        $versions = ProcessVersions::of(NameSettings::class);
        $versions->activate($this->manager, $this->workspace, $versions->saveDraft($this->manager, $this->workspace, $settings)->id);
    }

    private function card(string $name, array $attributes = []): Product
    {
        $product = LocalizedWriteContext::withOrigin(LocalizedValueOrigin::Import, fn (): Product => Product::query()->create([
            'workspace_id' => $this->workspace->id, 'sku' => Str::random(10), 'name' => $name,
            'data_source_id' => $this->source->id, 'lifecycle_status' => ProductLifecycleStatus::Draft, ...$attributes,
        ]));
        SourceRecord::query()->create([
            'workspace_id' => $this->workspace->id, 'data_source_id' => $this->source->id, 'external_model' => 'product.template',
            'external_id' => (string) $product->id, 'product_id' => $product->id, 'source_state' => 'active', 'intake_state' => 'queued',
            'source_hash' => Str::random(20), 'source_snapshot' => ['origin_supplier_name' => $name], 'first_seen_at' => now(), 'last_seen_at' => now(),
        ]);

        return $product;
    }

    private function prepare(): int
    {
        return app(ProductPreparationService::class)->prepareNew($this->workspace, (string) $this->source->id);
    }

    #[Test]
    public function a_new_card_gets_its_category_brand_and_name(): void
    {
        $this->publish($this->settings(['prepare_since' => now()->subMinute()->toIso8601String()]));
        $product = $this->card('Дриль модель GSB-13, т.м. Bosch');

        $this->assertSame(1, $this->prepare());
        $product->refresh();
        $this->assertSame($this->drills->id, $product->category_id);
        $this->assertSame($this->bosch->id, $product->brand_id);
        $this->assertSame('Дриль Bosch GSB-13', $product->name);
        $this->assertSame(0, $this->prepare());
    }

    #[Test]
    public function nothing_happens_until_it_is_switched_on_and_older_cards_stay(): void
    {
        $product = $this->card('Дриль модель GSB-13, т.м. Bosch');
        $this->publish($this->settings());
        $this->assertSame(0, $this->prepare());

        $this->publish($this->settings(['prepare_since' => now()->addMinute()->toIso8601String()]));
        $this->assertSame(0, $this->prepare());
        $this->assertNull($product->refresh()->category_id);
    }

    #[Test]
    public function what_a_person_filled_or_corrected_is_kept(): void
    {
        $this->publish($this->settings(['prepare_since' => now()->subMinute()->toIso8601String()]));
        $own = Category::query()->create(['workspace_id' => $this->workspace->id, 'name' => 'Акції']);
        $product = $this->card('Дриль модель GSB-13, т.м. Bosch', ['category_id' => $own->id]);
        app(ProductLocalizedValueWriter::class)->set($product, LocalizedProductField::Name, 'uk', 'Моя назва', LocalizedValueOrigin::Manual);

        $this->prepare();
        $product->refresh();
        $this->assertSame($own->id, $product->category_id);
        $this->assertSame('Моя назва', $product->name);
    }

    #[Test]
    public function a_doubtful_name_waits_for_a_person_but_the_category_is_filled(): void
    {
        $this->publish($this->settings(['prepare_since' => now()->subMinute()->toIso8601String()]));
        $product = $this->card('Дриль GSB-13, невідоме слово, т.м. Bosch');

        $this->prepare();
        $product->refresh();
        $this->assertSame($this->drills->id, $product->category_id);
        $this->assertSame('Дриль GSB-13, невідоме слово, т.м. Bosch', $product->name);
    }

    #[Test]
    public function a_model_that_may_hold_a_colour_is_written_into_the_name_only(): void
    {
        $this->seed(FieldDefinitionSeeder::class);
        $this->publish($this->settings(['prepare_since' => now()->subMinute()->toIso8601String()]));
        $unclear = $this->card('Дриль Flex Ruby Red, т.м. Bosch');
        $clear = [$this->card('Дриль Max Pro White, т.м. Bosch'), $this->card('Дриль Max Pro Black, т.м. Bosch')];

        $this->prepare();
        $this->assertSame('Дриль Bosch Flex Ruby Red', $unclear->refresh()->name);
        $this->assertNull($this->productValue($unclear, 'model'));
        $this->assertSame('Дриль Bosch Max Pro, білий', $clear[0]->refresh()->name);
        $this->assertSame('Max Pro', $this->productValue($clear[0], 'model'));
    }

    #[Test]
    public function an_undo_returns_the_values_and_they_are_not_filled_again(): void
    {
        $this->publish($this->settings(['prepare_since' => now()->subMinute()->toIso8601String()]));
        $product = $this->card('Дриль модель GSB-13, т.м. Bosch');
        $this->prepare();
        $product->refresh()->update(['brand_id' => null]);

        app(ProductPreparationService::class)->undo($this->workspace, ProductPreparation::query()->sole(), $this->manager);
        $product->refresh();
        $this->assertNull($product->category_id);
        $this->assertSame('Дриль модель GSB-13, т.м. Bosch', $product->name);
        $this->assertSame(0, $this->prepare());
        $this->assertTrue(app(ProductPreparationService::class)->plan($this->workspace, [$product->id], NameSettings::normalize($this->settings()))[0]->isEmpty());
    }

    #[Test]
    public function a_category_of_another_company_is_never_used(): void
    {
        $foreign = Category::withoutWorkspaceScope()->create(['workspace_id' => $this->otherWorkspace()->id, 'name' => 'Чужа']);
        $this->publish($this->settings(['prepare_since' => now()->subMinute()->toIso8601String()], $foreign->id));
        $product = $this->card('Дриль модель GSB-13, т.м. Bosch');

        $this->prepare();
        $this->assertNull($product->refresh()->category_id);
    }

    #[Test]
    public function a_new_card_gets_the_characteristics_its_name_states(): void
    {
        $this->seed(FieldDefinitionSeeder::class);
        $this->publish($this->settings([
            'prepare_since' => now()->subMinute()->toIso8601String(),
            'values' => [[
                ...NameSettings::newWord('ударний'), 'id' => 'impact', 'field' => 'style',
                'words' => ['uk' => 'ударний', 'ru' => 'ударный', 'en' => 'impact', 'de' => 'Schlag'],
            ]],
        ]));
        $product = $this->card('Дриль модель GSB-13 RED ударний, т.м. Bosch');
        $other = $this->card('Дриль модель GSB-14 RED, т.м. Bosch');
        $variants = [];
        foreach ([$product, $other, $other] as $owner) {
            $variants[] = ProductVariant::query()->create(['workspace_id' => $this->workspace->id, 'product_id' => $owner->id, 'sku' => Str::random(10)]);
        }

        $this->prepare();
        $this->assertSame('GSB-13', $this->productValue($product, 'model'));
        $this->assertSame('ударний', $this->productValue($product, 'style'));
        $this->assertSame(['red'], VariantFieldValue::query()->pluck('value_text')->all());
        $this->assertSame($variants[0]->id, VariantFieldValue::query()->sole()->variant_id);
        // Of which variant the name speaks is unknown.
        $this->assertSame('GSB-14', $this->productValue($other, 'model'));

        // A value a person has changed since is kept by an undo.
        ProductFieldValue::query()->where('product_id', $product->id)->where('value_text', 'GSB-13')->update(['value_text' => 'GSB 13 RE']);
        app(ProductPreparationService::class)->undo($this->workspace, ProductPreparation::query()->where('product_id', $product->id)->sole(), $this->manager);
        $this->assertSame('GSB 13 RE', $this->productValue($product, 'model'));
        $this->assertNull($this->productValue($product, 'style'));
        $this->assertSame(0, VariantFieldValue::query()->count());
        $this->assertSame(0, $this->prepare());
    }

    #[Test]
    public function a_doubtful_name_fills_no_characteristics(): void
    {
        $this->seed(FieldDefinitionSeeder::class);
        $this->publish($this->settings(['prepare_since' => now()->subMinute()->toIso8601String()]));
        $product = $this->card('Дриль GSB-13, невідоме слово, т.м. Bosch');

        $this->prepare();
        $this->assertNull($this->productValue($product, 'model'));
    }

    #[Test]
    public function a_value_the_field_refuses_does_not_stop_the_other_values(): void
    {
        $this->seed(FieldDefinitionSeeder::class);
        FieldDefinition::withoutWorkspaceScope()->where('code', 'style')->sole()->update(['data_type' => AttributeDataType::Number]);
        $this->publish($this->settings([
            'prepare_since' => now()->subMinute()->toIso8601String(),
            'values' => [[...NameSettings::newWord('01'), 'id' => 'series', 'field' => 'style', 'kind' => 'keep']],
        ]));
        $product = $this->card('Дриль модель GSB-13 01, т.м. Bosch');
        $next = $this->card('Дриль модель GSB-14, т.м. Bosch');

        $plan = app(ProductPreparationService::class)->plan($this->workspace, [$product->id], NameSettings::normalize(ProcessVersions::of(NameSettings::class)->settings($this->workspace)))[0];
        $this->assertArrayHasKey('field.style', $plan->fields);
        $this->assertSame(2, $this->prepare());
        $this->assertSame($this->drills->id, $product->refresh()->category_id);
        $this->assertSame('GSB-13', $this->productValue($product, 'model'));
        $this->assertNull($this->productValue($product, 'style'));
        $this->assertSame($this->drills->id, $next->refresh()->category_id);
    }

    private function productValue(Product $product, string $code): ?string
    {
        return ProductFieldValue::query()->where('product_id', $product->id)
            ->whereHas('fieldBinding.fieldDefinition', static fn ($query) => $query->where('code', $code))->value('value_text');
    }

    #[Test]
    public function the_command_shows_fills_and_takes_back(): void
    {
        $this->publish($this->settings());
        $product = $this->card('Дриль модель GSB-13, т.м. Bosch');

        $this->artisan('products:prepare', ['ids' => [$product->id]])->expectsOutputToContain('Дриль Bosch GSB-13')->assertSuccessful();
        $this->assertNull($product->refresh()->category_id);
        $this->artisan('products:prepare', ['ids' => [$product->id], '--apply' => $this->manager->id])->assertSuccessful();
        $this->assertSame($this->drills->id, $product->refresh()->category_id);
        $this->artisan('products:prepare', ['ids' => [$product->id], '--undo' => $this->manager->id])->assertSuccessful();
        $this->assertNull($product->refresh()->category_id);
    }

    #[Test]
    public function the_screen_links_a_type_to_a_category_and_switches_the_filling_on(): void
    {
        $this->publish($this->settings());
        $this->actingAs($this->manager);

        Livewire::test(ManageNames::class)
            ->set('tab', 'dictionary')->assertSee('Дрилі')
            ->set('tab', 'settings')->assertSee(__('ai.names.fields.prepare_since'))
            ->call('togglePreparation')
            ->assertSet('data.prepare_since', static fn (string $since): bool => $since !== '')
            ->call('togglePreparation')
            ->assertSet('data.prepare_since', '');
    }
}
