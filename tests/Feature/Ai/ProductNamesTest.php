<?php

namespace Tests\Feature\Ai;

use App\Enums\AiNameAction;
use App\Enums\AiNameBlock;
use App\Enums\AiNameProblem;
use App\Enums\AiNameScope;
use App\Enums\AiNameSeparator;
use App\Enums\AiNameWordKind;
use App\Enums\AiProcessVersionStatus;
use App\Enums\AttributeDataType;
use App\Enums\AttributeScope;
use App\Enums\FieldObjectType;
use App\Enums\LocalizedProductField;
use App\Enums\LocalizedValueOrigin;
use App\Enums\TranslationState;
use App\Filament\Pages\Ai\ManageAi;
use App\Filament\Pages\Ai\ManageNames;
use App\Models\Brand;
use App\Models\DataSource;
use App\Models\FieldBinding;
use App\Models\FieldDefinition;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\ProductVariantAxis;
use App\Models\SourceRecord;
use App\Models\Workspace;
use App\Services\Ai\Names\DemoNames;
use App\Services\Ai\Names\NameCatalog;
use App\Services\Ai\Names\NameComposer;
use App\Services\Ai\Names\NameLanguage;
use App\Services\Ai\Names\NameProduct;
use App\Services\Ai\Names\NameResult;
use App\Services\Ai\Names\NameSettings;
use App\Services\Ai\Names\NameValue;
use App\Services\Ai\Names\WordList;
use App\Services\Ai\Process\ProcessVersions;
use App\Services\Fields\CreateFieldData;
use App\Services\Fields\FieldDefinitionMutationService;
use App\Services\Fields\GovernedDynamicFieldValueWriter;
use App\Services\Localization\ProductLocalizedValueWriter;
use App\Support\Fields\FieldAssignmentLevel;
use Database\Seeders\FieldDefinitionSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Str;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

final class ProductNamesTest extends AiTestCase
{
    /** @param array<string, mixed> $settings */
    private function compose(NameProduct $product, array $settings = []): NameResult
    {
        return (new NameComposer(app(DemoNames::class)->settings(NameSettings::normalize($settings))))->compose($product);
    }

    /** @return list<string> */
    private static function problems(NameResult $result): array
    {
        return array_map(static fn (array $item): string => $item['problem']->value, $result->problems);
    }

    private function product(string $name, ?Workspace $workspace = null, string $brand = 'Cybex'): Product
    {
        $workspace ??= $this->workspace;
        $brand = Brand::withoutWorkspaceScope()->firstOrCreate(['workspace_id' => $workspace->id, 'name' => $brand]);

        return Product::query()->create(['workspace_id' => $workspace->id, 'sku' => Str::random(12), 'name' => $name, 'brand_id' => $brand->id]);
    }

    #[Test]
    public function every_language_has_its_own_order_and_words(): void
    {
        $result = $this->compose(new NameProduct('1', 'Коляска Cybex Priam, чорна', 'Cybex', 'Priam', ['Чорний']));

        $this->assertSame([], $result->problems);
        $this->assertEquals([
            'uk' => 'Коляска Cybex Priam, чорна',
            'ru' => 'Коляска Cybex Priam, чёрная',
            'en' => 'Cybex Priam stroller, black',
            'de' => 'Cybex Kinderwagen Priam, schwarz',
        ], $result->names);
    }

    #[Test]
    public function a_supplier_name_is_taken_apart_and_the_model_waits_for_a_person(): void
    {
        $result = $this->compose(new NameProduct('1', 'Коляска модель AIR-X AX-08/L, BLACK, 3 в 1, 120×60 см, т.м. Anex', 'Anex'));

        $this->assertSame('Коляска Anex AIR-X AX-08/L, чорна, 3 в 1, 120 × 60 см', $result->names['uk']);
        $this->assertSame('Anex Kinderwagen AIR-X AX-08/L, schwarz, 3-in-1, 120 × 60 cm', $result->names['de']);
        $this->assertSame(['model_from_name'], self::problems($result));
        $this->assertFalse($result->isReady());
        $this->assertFalse($result->lacksData());
    }

    #[Test]
    public function only_a_brand_the_shop_already_has_is_read_from_the_name(): void
    {
        $settings = app(DemoNames::class)->settings(NameSettings::defaults());
        $product = new NameProduct('1', 'Коляска модель AIR-X RED (SG), т.м. Anex');

        $known = (new NameComposer($settings, ['X', 'Anex']))->compose($product);
        $this->assertSame('Коляска Anex AIR-X (SG), червона', $known->names['uk']);
        $this->assertSame(['brand_from_name', 'model_from_name'], self::problems($known));

        $unknown = (new NameComposer($settings, ['Cybex']))->compose($product);
        $this->assertContains('no_brand', self::problems($unknown));
        $this->assertSame([], array_filter($unknown->names));
    }

    /** @return iterable<string, array{NameProduct, list<AiNameProblem>}> */
    public static function incomplete(): iterable
    {
        yield 'model' => [new NameProduct('1', 'Коляска', 'Cybex'), [AiNameProblem::NoModel]];
        yield 'brand' => [new NameProduct('1', 'Коляска Priam', null, 'Priam'), [AiNameProblem::NoBrand]];
        yield 'type is not in the dictionary' => [new NameProduct('1', 'Люлька Priam', 'Cybex', 'Priam'), [AiNameProblem::NoType]];
        yield 'type inside a longer word' => [new NameProduct('1', 'Коляска-трансформер Priam', 'Cybex', 'Priam'), [AiNameProblem::NoType]];
        yield 'type of another thing' => [new NameProduct('1', 'Сумка на коляска Priam', 'Cybex', 'Priam'), [AiNameProblem::NoType, AiNameProblem::ExtraWords]];
        yield 'colour in Cyrillic is not in the dictionary' => [new NameProduct('1', 'Коляска Priam, колір лавандовий', 'Cybex', 'Priam'), [AiNameProblem::ColorUntranslated]];
        yield 'only a name composed earlier is left' => [
            new NameProduct('1', 'Коляска Cybex Priam', 'Cybex', 'Priam', values: ['uk' => new NameValue('Коляска Cybex Priam', origin: LocalizedValueOrigin::AiAccepted)]),
            [AiNameProblem::NoSource],
        ];
    }

    /** @param list<AiNameProblem> $problems */
    #[Test]
    #[DataProvider('incomplete')]
    public function a_name_is_never_invented(NameProduct $product, array $problems): void
    {
        $result = $this->compose($product);

        $this->assertSame(array_column($problems, 'value'), self::problems($result));
        $this->assertTrue($result->lacksData());
        $this->assertSame([], array_filter($result->names));
    }

    /** @return iterable<string, array{string, list<string>, list<string>, string, list<string>}> */
    public static function supplierColors(): iterable
    {
        yield 'field is not used without the supplier name' => ['Коляска Cybex Priam', ['Синій'], [], 'Коляска Cybex Priam', ['color_unconfirmed']];
        yield 'supplier name wins over the field' => ['Коляска Cybex Priam - кавовий', ['Синій'], [], 'Коляска Cybex Priam, кавова', ['color_field_differs']];
        yield 'shade agrees with its filter colour' => ['Коляска Cybex Priam, антрацит', ['Сірий'], [], 'Коляска Cybex Priam антрацит', ['color_unconfirmed', 'words_untranslated', 'extra_words']];
        yield 'commercial name' => ['Коляска Cybex Priam – Petrol Blue', ['Синій'], [], 'Коляска Cybex Priam, Petrol Blue', ['color_kept']];
        yield 'commercial name of two words without a dash' => ['Коляска Cybex Priam Grey Lime', ['Синій'], [], 'Коляска Cybex Priam, Grey Lime', ['color_kept']];
        yield 'after the article number' => ['Коляска Cybex Priam MD-01 SHEA, 4006381333931', [], ['MD-01', '4006381333931'], 'Коляска Cybex Priam, SHEA', ['color_kept']];
        yield 'sizes and months between dashes' => ['Коляска Cybex Priam - чорний - M – 9-12 місяці', [], [], 'Коляска Cybex Priam, чорна, розмір M, 9–12 місяців', []];
        yield 'dark shade' => ['Коляска Cybex Priam MD-01 DARK BROWN', ['Коричневий'], ['MD-01'], 'Коляска Cybex Priam, темно-коричнева', []];
    }

    /**
     * @param  list<string>  $field
     * @param  list<string>  $codes
     * @param  list<string>  $problems
     */
    #[Test]
    #[DataProvider('supplierColors')]
    public function a_colour_is_taken_as_the_supplier_wrote_it(string $name, array $field, array $codes, string $expected, array $problems): void
    {
        $result = $this->compose(new NameProduct('1', $name, 'Cybex', 'Priam', $field, codes: $codes));

        $this->assertSame($expected, $result->names['uk']);
        $this->assertSame($problems, self::problems($result));
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function supplierSpellings(): iterable
    {
        yield 'two colours are one value' => ['Коляска Cybex Priam Orange/Silber', 'Коляска Cybex Priam, Orange/Silber', 'Orange/Silber'];
        yield 'a Latin word with one Cyrillic letter' => ['Коляска Cybex Сruiser Pro', 'Коляска Cybex Cruiser Pro', ''];
        yield 'a word of a colour is no size' => ['Коляска Cybex Priam i-Size Lime Green', 'Коляска Cybex Priam i-Size Lime Green', ''];
        yield 'a letter size' => ['Коляска Cybex Priam розмір XL', 'Коляска Cybex Priam, розмір XL', ''];
        yield 'parts of a set are no double size' => ['Коляска Cybex Priam 180 2/2', 'Коляска Cybex Priam 180 2/2', ''];
        yield 'an article number is no voltage' => ['Коляска Cybex GSB 18V-50', 'Коляска Cybex GSB 18V-50', ''];
        yield 'inches are no quotes' => ['Коляска Cybex Priam 24" Full 27"', 'Коляска Cybex Priam 24" Full 27"', ''];
    }

    #[Test]
    #[DataProvider('supplierSpellings')]
    public function a_part_of_a_name_is_not_torn_out_of_its_word(string $original, string $expected, string $color): void
    {
        $result = $this->compose(new NameProduct('1', $original, 'Cybex'));

        $this->assertSame([$expected, $color], [$result->names['uk'], (string) $result->facts->originalColor]);
    }

    #[Test]
    public function other_products_of_the_brand_show_where_a_model_ends(): void
    {
        $product = static fn (string $name, ?string $model = null): NameProduct => new NameProduct($name, 'Навушники '.$name, 'Sony', $model);
        $compose = static function (string $name, array $others) use ($product): array {
            $settings = app(DemoNames::class)->settings(NameSettings::normalize([]));
            $settings['types'][] = [...NameSettings::newWord('навушники'), 'words' => array_fill_keys(NameSettings::languages(), 'навушники')];
            $result = (new NameComposer($settings, [], array_map(static fn (array|string $other): NameProduct => $product(...(array) $other), [$name, ...$others])))->compose($product($name));

            return [$result->names['uk'], $result->facts->isModelClear];
        };

        // Nobody can say whether «Flex» or «Ruby» belongs to the colour: the words stay as the supplier wrote them.
        $this->assertSame(['Навушники Sony Tune Flex Black', false], $compose('Tune Flex Black', []));
        $this->assertSame(['Навушники Sony Tune Ruby Red', false], $compose('Tune Ruby Red', ['Tune Onyx Black']));
        // One model in several colours.
        $this->assertSame(['Навушники Sony Tune Flex, чорний', true], $compose('Tune Flex Black', ['Tune Flex White']));
        // The same words after another model are no proof: «Pro Black» stands after several generations too. A person adds «Ruby Red» to the colours.
        $this->assertSame(['Навушники Sony Tune 3 Ruby Red', false], $compose('Tune 3 Ruby Red', ['Tune 3 Night Blue', 'Live 2 Ruby Red']));
        // «Flex» ends another model, so it is no colour here either.
        $this->assertSame(['Навушники Sony Live Flex Black', false], $compose('Live Flex Black', ['Live Pro Black', 'Tune Flex Black', 'Tune Flex White']));
        // A shorter model of another card is no proof either, the same model is.
        $this->assertSame(['Навушники Sony Tune Ruby Red', false], $compose('Tune Ruby Red', [['Tune White', 'Tune']]));
        $this->assertSame(['Навушники Sony Tune Flex, чорний', true], $compose('Tune Flex Black', [['Tune Flex White', 'Tune Flex']]));
        // A number never begins a colour.
        $this->assertSame(['Навушники Sony Tune 3, червоний', true], $compose('Tune 3 Red', []));
    }

    #[Test]
    public function a_doubt_about_one_language_does_not_hold_the_others(): void
    {
        $type = static fn (string $note): array => ['types' => [[
            ...NameSettings::newWord('мішок'), 'without_model' => true, 'note' => $note,
            'words' => ['uk' => 'мішок', 'ru' => 'мешок', 'en' => 'footmuff', 'de' => 'Fußsack'],
        ]]];
        $certain = static fn (NameResult $result): array => array_values(array_filter(NameSettings::languages(), $result->isCertainIn(...)));
        $compose = static fn (string $name, string $note = ''): NameResult => (new NameComposer(NameSettings::normalize($type($note))))->compose(new NameProduct('1', $name, 'Cybex'));

        $this->assertEqualsCanonicalizing(['uk', 'ru', 'de'], $certain($compose('Мішок Cybex', '«Footmuff» це конверт у коляску.')));
        $this->assertSame([], $certain($compose('Мішок Cybex', 'Правильно лише для зимового.')), 'A note without a word of a language is about the type itself.');
        $this->assertEqualsCanonicalizing(['ru', 'de'], $certain($compose('Мішок Cybex', '«Мішок» може бути конвертом, а «footmuff» ні.')));

        // A name in quotes needs no explanation, only a translation in the other languages.
        $quoted = $compose('Мішок Cybex *Теплий Ведмедик*');
        $this->assertSame('Мішок Cybex «Теплий Ведмедик»', $quoted->names['uk']);
        $this->assertSame(['uk'], $certain($quoted));
        $this->assertNull($quoted->names['de']);
        $this->assertSame([], $certain($compose('Мішок Cybex незрозуміло')));
    }

    #[Test]
    public function words_the_model_of_the_card_has_are_no_surprise(): void
    {
        $problems = fn (string $name): array => self::problems($this->compose(new NameProduct('1', $name, 'Cybex', 'AX-04/L (SG)')));

        $this->assertSame([], $problems('Коляска Cybex AX-04/L GREEN (SG)'));
        $this->assertSame(['extra_words'], $problems('Коляска Cybex AX-05/L GREEN (SG)'));
    }

    #[Test]
    public function months_agree_with_the_last_number_of_a_range(): void
    {
        $months = fn (string $age): array => array_map(
            static fn (string $name): string => trim((string) strrchr($name, ','), ', '),
            $this->compose(new NameProduct('1', 'Коляска Cybex Priam, '.$age, 'Cybex', 'Priam'))->names,
        );

        $this->assertSame('0–3 місяці', $months('0-3 місяців')['uk']);
        $this->assertSame('0–3 месяца', $months('0-3 місяці')['ru']);
        $this->assertSame('0–3 months', $months('0-3 місяці')['en']);
        $this->assertSame('20–24 місяці', $months('20-24 місяці')['uk']);
        $this->assertSame('9–12 месяцев', $months('9-12 місяці')['ru']);
        $this->assertSame('1 місяць', $months('1 міс.')['uk']);
        $this->assertSame('1 Monat', $months('1 міс')['de']);
    }

    #[Test]
    public function a_shop_with_a_reliable_colour_field_can_use_it(): void
    {
        $compose = fn (string $name, string $color): NameResult => $this->compose(new NameProduct('1', $name, 'Cybex', 'Priam', [$color]), ['trust_color_field' => true]);

        $this->assertSame('Коляска Cybex Priam, чорна', $compose('Коляска Priam', 'Чорний')->names['uk']);
        $this->assertSame(['color_untranslated'], self::problems($compose('Коляска Priam', 'Хакі')));
        $conflict = $compose('Коляска Priam, біла', 'Чорний');
        $this->assertSame(['color_conflict'], self::problems($conflict));
        $this->assertSame([], array_filter($conflict->names));
    }

    #[Test]
    public function a_colour_left_in_the_model_is_not_written_twice(): void
    {
        $compose = fn (NameProduct $product, bool $trusted = false): NameResult => $this->compose($product, ['trust_color_field' => $trusted]);
        $name = 'Коляска Tune Flex Black';

        $same = $compose(new NameProduct('1', $name, 'Cybex', colors: ['Чорний']), true);
        $this->assertSame('Коляска Cybex Tune Flex Black', $same->names['uk']);
        $this->assertFalse($same->facts->isModelClear);
        $this->assertContains('color_conflict', self::problems($compose(new NameProduct('1', $name, 'Cybex', colors: ['Білий']), true)));
        $this->assertNotContains('color_unconfirmed', self::problems($compose(new NameProduct('1', $name, 'Cybex', colors: ['Чорний']))));
        $this->assertContains('color_field_differs', self::problems($compose(new NameProduct('1', $name, 'Cybex', colors: ['Білий']))));

        // The supplier named one variant: its colour is in no other name.
        $axes = ['color' => ['Чорний', 'Білий']];
        $this->assertSame('Коляска Cybex Tune Flex', $compose(new NameProduct('1', $name, 'Cybex', colors: $axes['color'], axes: $axes))->names['uk']);
        $white = $compose(new NameProduct('1', $name, 'Cybex', colors: ['Білий'], axes: ['color' => ['Білий']], isVariant: true));
        $this->assertSame('Коляска Cybex Tune Flex, біла', $white->names['uk']);
        $this->assertFalse($white->facts->isModelClear);
    }

    #[Test]
    public function only_an_article_number_of_the_product_is_dropped(): void
    {
        $extra = fn (string $name, ?string $sku = null): string => $this->compose(new NameProduct('1', $name, 'Cybex', 'Priam', sku: $sku))->problems[0]['detail'] ?? '';

        $this->assertSame('3D', $extra('3D Коляска Cybex Priam'));
        $this->assertSame('2', $extra('2 Коляска Cybex Priam', 'X-1'));
        $this->assertSame('', $extra('X-1 Коляска Cybex Priam', 'X-1'));
    }

    #[Test]
    public function every_language_is_protected_on_its_own(): void
    {
        $result = $this->compose(new NameProduct('1', 'Коляска Cybex Priam', 'Cybex', 'Priam', values: [
            'uk' => new NameValue('Моя назва', origin: LocalizedValueOrigin::Manual),
            'ru' => new NameValue('', TranslationState::Missing),
            'en' => new NameValue('Priam', origin: LocalizedValueOrigin::AiAccepted),
            'de' => new NameValue('Priam', origin: LocalizedValueOrigin::Import),
        ]));
        $actions = static fn (bool $keep): array => array_map(static fn (string $locale): string => $result->action($locale, $keep)->value, ['uk', 'ru', 'en', 'de']);

        $this->assertSame(['keep', 'create', 'update', 'replace'], $actions(true));
        $this->assertSame(['replace', 'create', 'update', 'replace'], $actions(false));
        $included = static fn (AiNameScope $scope): array => array_values(array_map(
            static fn (AiNameAction $action): string => $action->value,
            array_filter(AiNameAction::cases(), $scope->includes(...)),
        ));
        $this->assertSame(['create'], $included(AiNameScope::Missing));
        $this->assertSame(['create', 'update'], $included(AiNameScope::Outdated));
        $this->assertSame(['create', 'update', 'replace'], $included(AiNameScope::All));
    }

    #[Test]
    public function a_language_is_named_only_when_the_text_shows_it(): void
    {
        $language = new NameLanguage(app(DemoNames::class)->settings(NameSettings::defaults()));

        foreach ([
            'Автокрісло Cybex' => 'uk', 'Детский рюкзак чёрный' => 'ru', 'Kindersitz für Babys' => 'de', 'Дождевик Anex' => 'ru',
            'Rain cover Anex' => 'en', 'Коляска Anex' => null, 'Anex Air-X' => null, 'Москітна сiтка' => 'uk',
        ] as $text => $expected) {
            $this->assertSame($expected, $language->detect($text), $text);
        }
    }

    #[Test]
    public function a_disputed_type_waits_and_a_type_without_models_does_not_ask_for_one(): void
    {
        $hat = [...NameSettings::newWord('шапка'), 'words' => ['uk' => 'зимова шапка', 'ru' => 'шапка', 'en' => 'hat', 'de' => 'Mütze'], 'gender' => ['uk' => 'f', 'ru' => 'f']];
        $compose = fn (array $type): NameResult => $this->compose(new NameProduct('1', 'Шапка чорна', 'Cybex'), ['types' => [[...$hat, ...$type]]]);

        $this->assertSame(['no_model'], self::problems($compose([])));
        $this->assertSame('Зимова шапка Cybex, чорна', $compose(['without_model' => true])->names['uk']);
        $this->assertSame(['type_disputed'], self::problems($compose(['without_model' => true, 'note' => 'cap?'])));
    }

    #[Test]
    public function the_supplier_name_is_read_instead_of_the_name_in_the_shop(): void
    {
        $product = $this->product('Коляска Priam, синя');
        $source = DataSource::factory()->create(['workspace_id' => $this->workspace->id]);
        SourceRecord::query()->create([
            'workspace_id' => $this->workspace->id, 'data_source_id' => $source->id, 'external_model' => 'product', 'external_id' => '1', 'product_id' => $product->id,
            'source_snapshot' => ['name' => 'Коляска Priam, синя', 'origin_supplier_name' => 'Коляска Cybex Priam PR-7 Shea', 'origin_supplier_code' => 'PR-7'],
        ]);
        SourceRecord::query()->create([
            'workspace_id' => $this->workspace->id, 'data_source_id' => $source->id, 'external_model' => 'variant', 'external_id' => '2', 'parent_external_id' => '1',
            'product_id' => $product->id, 'first_seen_at' => now()->subYear(), 'source_snapshot' => ['origin_supplier_name' => 'Назва варіанта'],
        ]);
        app(ProductLocalizedValueWriter::class)->set($product, LocalizedProductField::Name, 'ru', 'Коляска Прiам', LocalizedValueOrigin::Manual);

        $read = app(NameCatalog::class)->products($this->workspace, 1)[0];
        $this->assertSame('Коляска Cybex Priam PR-7 Shea', $read->original());
        $this->assertSame(['PR-7'], $read->codes);
        $this->assertSame(LocalizedValueOrigin::Manual, $read->values['ru']->origin);
        $this->assertSame(TranslationState::Missing, $read->values['de']->state);
        $this->assertSame('Коляска Cybex Priam, Shea', $this->compose($read)->names['uk']);
    }

    #[Test]
    public function translations_are_planned_for_chosen_languages_and_products_and_nothing_is_written(): void
    {
        ProcessVersions::of(NameSettings::class)->saveDraft($this->manager, $this->workspace, app(DemoNames::class)->settings(NameSettings::defaults()));
        $first = $this->product('Коляска Cybex Priam');
        $this->product('Автокресло Cybex Solution чёрное');
        $before = DB::table('products')->orderBy('id')->get()->toJson();

        Livewire::actingAs($this->manager)->withQueryParams(['tab' => 'translations'])->test(ManageNames::class)
            ->assertSet('languages', ['uk', 'ru', 'en', 'de'])
            ->assertSee('Cybex Kinderwagen Priam')
            ->assertSee(__('ai.names.doubtful.looks', ['declared' => __('ai.language.uk'), 'detected' => __('ai.language.ru')]))
            ->set('languages', ['uk', 'en', 'xx'])->assertDontSee('Cybex Kinderwagen Priam')->assertSee('Cybex Priam stroller')
            ->set('scope', 'all')->set('selected', [(string) $first->id])
            ->assertSee(__('ai.names.translations.for_selected', ['count' => 1]));
        $this->assertSame($before, DB::table('products')->orderBy('id')->get()->toJson());
    }

    #[Test]
    public function words_outside_the_rule_and_long_names_are_reported(): void
    {
        $result = $this->compose(new NameProduct('1', 'Коляска зимова Cybex Priam «Чорна зірка»', 'Cybex', 'Priam'), ['max_length' => 30]);
        $this->assertSame('Коляска Cybex Priam зимова «Чорна зірка»', $result->names['uk'], 'A colour inside quotes is a part of a title.');
        $this->assertNull($result->names['de'], 'A name without a part of its meaning is not offered.');
        $this->assertSame(['words_untranslated', 'too_long', 'extra_words'], self::problems($result));
        $this->assertFalse($result->lacksData());

        $long = $this->compose(new NameProduct('1', 'Коляска', 'Cybex', 'Priam Platinum Edition 2026'), ['max_length' => 30]);
        $this->assertContains('too_long', self::problems($long));
    }

    #[Test]
    public function colours_of_several_variants_stay_out_and_a_missing_translation_stops_one_language(): void
    {
        $this->assertSame('Коляска Cybex Priam', $this->compose(new NameProduct('1', 'Коляска', 'Cybex', 'Priam', ['Чорний', 'Білий']))->names['uk']);

        $bag = [...NameSettings::newWord('сумка'), 'id' => 'bag'];
        $bag['words']['en'] = 'bag';
        $result = $this->compose(new NameProduct('1', 'Сумка Cybex Priam', 'Cybex', 'Priam'), ['types' => [$bag]]);
        $this->assertSame('Cybex Priam bag', $result->names['en']);
        $this->assertNull($result->names['de']);
        $this->assertSame(['type_untranslated'], self::problems($result));
    }

    #[Test]
    public function browser_input_is_brought_to_one_shape(): void
    {
        $default = NameSettings::defaults();
        $this->assertSame($default, NameSettings::normalize($default));
        $this->assertSame($default, NameSettings::normalize([
            'blocks' => ['uk' => ['nonsense', ['type']], 'xx' => ['type']], 'types' => ['text', ['id' => '../x', 'words' => ['uk' => 'a']]],
            'type_blocks' => ['unknown' => []], 'max_length' => 150, 'other' => 1,
        ]));
    }

    #[Test]
    public function the_screen_opens_every_tab_and_example_without_requests(): void
    {
        Http::fake();
        $this->product('Коляска Cybex Priam');
        $this->get(ManageNames::getUrl())->assertRedirect();
        $this->actingAs($this->owner)->get(ManageAi::getUrl(['tab' => 'processes']))->assertOk()->assertSee(ManageNames::getUrl());

        foreach (['workspace', 'platform'] as $level) {
            foreach (['settings', 'dictionary', 'products', 'translations', 'versions'] as $tab) {
                Livewire::actingAs($this->owner)->withQueryParams(['tab' => $tab, 'level' => $level])->test(ManageNames::class)->assertOk();
            }
        }
        foreach (array_keys(app(DemoNames::class)->products()) as $product) {
            Livewire::actingAs($this->owner)->withQueryParams(['product' => $product])->test(ManageNames::class)->assertOk();
        }
        Http::assertNothingSent();
    }

    #[Test]
    public function an_order_is_changed_for_all_types_or_for_one_and_works_after_publishing(): void
    {
        $page = Livewire::actingAs($this->manager)->withQueryParams(['product' => 'stroller'])->test(ManageNames::class)
            ->assertSee('Cybex Kinderwagen Priam, schwarz')
            ->call('setOrder', 'de', ['type', 'brand', 'model', 'color'])
            ->assertSee('Kinderwagen Cybex Priam, schwarz')
            ->call('addWord', 'types', 'Сумка')
            ->assertSet('data.types.0.words.uk', 'сумка');
        $id = $page->get('data.types.0.id');
        $page->set('type', $id)->call('setOrder', 'uk', ['brand', 'type']);
        $this->assertNull($this->versions()->find($this->workspace, AiProcessVersionStatus::Active));

        $page->callAction('publish')->assertHasNoActionErrors();
        $settings = $this->versions()->settings($this->workspace);
        $this->assertSame(['type', 'brand', 'model', 'color'], $settings['blocks']['de']);
        $this->assertSame(['brand', 'type'], NameSettings::ordersFor($settings, $id)['uk']);
        $this->assertSame(NameSettings::defaults(), $this->versions()->settings(null), 'Other shops keep the standard.');

        $page->set('type', $id)->call('useCommonOrder')->callAction('saveDraft');
        $this->assertSame([], $this->versions()->settings($this->workspace, $this->versions()->find($this->workspace, AiProcessVersionStatus::Draft))['type_blocks']);

        $page->call('removeWord', 'types', $id)->assertSet('data.types', []);
    }

    /**
     * The platform is for any trade: a shop of laptops, tables and creams is set up on the screen, with fields it makes itself.
     */
    #[Test]
    public function shops_of_other_trades_need_only_settings(): void
    {
        foreach (['c_ram' => 'number', 'c_storage' => 'number', 'c_wood' => 'text', 'c_length' => 'decimal', 'c_width' => 'decimal', 'c_volume' => 'number'] as $code => $type) {
            $this->field($code, AttributeDataType::from($type));
        }
        $laptop = $this->product('Ноутбук ThinkPad T14', brand: 'Lenovo');
        $table = $this->product('Обідній стіл Oslo дуб', brand: 'Nordic');
        $cream = $this->product('Зволожувальний крем', brand: 'Example');
        $values = [[$laptop, ['c_ram' => 16, 'c_storage' => 512]], [$table, ['c_wood' => 'дуб', 'c_length' => '160.0', 'c_width' => '90.5']], [$cream, ['c_volume' => 50]]];
        foreach ($values as [$product, $fields]) {
            foreach ($fields as $code => $value) {
                $this->fill($product, $code, $value);
            }
        }

        $page = Livewire::actingAs($this->owner)->test(ManageNames::class);
        $page->call('addWord', 'values', 'дуб')->set('data.values.0.words', ['uk' => 'дуб', 'ru' => 'дуб', 'en' => 'oak', 'de' => 'Eiche']);
        $types = [
            ['крем', ['uk' => 'зволожувальний крем', 'ru' => 'увлажняющий крем', 'en' => 'moisturising cream', 'de' => 'Feuchtigkeitscreme'], ['type', 'brand'], ['c_volume' => ['мл', 'ml']]],
            ['стіл', ['uk' => 'обідній стіл', 'ru' => 'обеденный стол', 'en' => 'dining table', 'de' => 'Esstisch'], ['type', 'brand', 'model'], ['c_wood' => null, 'c_length' => null, 'c_width' => ['см', 'cm']]],
            ['ноутбук', ['uk' => 'ноутбук', 'ru' => 'ноутбук', 'en' => 'laptop', 'de' => 'Laptop'], ['type', 'brand', 'model'], ['c_ram' => ['ГБ', 'GB'], 'c_storage' => ['ГБ', 'GB']]],
        ];
        foreach ($types as [$word, $words, $parts, $fields]) {
            $page->call('addWord', 'types', $word)->set('data.types.0.words', $words)->set('type', $page->get('data.types.0.id'));
            foreach (['uk', 'ru', 'en', 'de'] as $locale) {
                $page->call('setOrder', $locale, $parts);
            }
            foreach ($fields as $code => $units) {
                $page->call('addField', $code);
                if ($units !== null) {
                    $page->set('data.block_options.field:'.$code.'.suffix', ['uk' => $units[0], 'ru' => $units[0], 'en' => $units[1], 'de' => $units[1]]);
                }
            }
        }
        $page->set('data.block_options.field:c_width.separator', 'times')->callAction('publish')->assertHasNoActionErrors();

        $settings = $this->versions()->settings($this->workspace);
        $codes = ['c_ram', 'c_storage', 'c_wood', 'c_length', 'c_width', 'c_volume'];
        $names = [];
        foreach (app(NameCatalog::class)->products($this->workspace, 10, codes: $codes) as $product) {
            $names[$product->key] = (new NameComposer($settings))->compose($product)->names;
        }
        $this->assertSame('Ноутбук Lenovo ThinkPad T14, 16 ГБ, 512 ГБ', $names[$laptop->id]['uk']);
        $this->assertSame('Laptop Lenovo ThinkPad T14, 16 GB, 512 GB', $names[$laptop->id]['de']);
        $this->assertSame('Обідній стіл Nordic Oslo, дуб, 160 × 90,5 см', $names[$table->id]['uk']);
        $this->assertSame('Dining table Nordic Oslo, oak, 160 × 90.5 cm', $names[$table->id]['en']);
        $this->assertSame('Зволожувальний крем Example, 50 мл', $names[$cream->id]['uk'], 'A rule without a model does not ask for one.');
        Livewire::actingAs($this->owner)->withQueryParams(['product' => (string) $table->id])->test(ManageNames::class)->assertSee('Esstisch Nordic Oslo, Eiche, 160 × 90,5 cm');
    }

    #[Test]
    public function only_a_declared_choice_tells_variants_apart(): void
    {
        $this->seed(FieldDefinitionSeeder::class);
        foreach (['c_ram', 'c_weight', 'c_country'] as $code) {
            $this->field($code, $code === 'c_country' ? AttributeDataType::Text : AttributeDataType::Number, FieldAssignmentLevel::ProductVariant);
        }
        FieldDefinition::query()->where('code', 'color')->sole()->update(['validation_rules' => ['options' => [
            ['code' => 'black', 'labels' => ['uk' => 'Чорний']], ['code' => 'white', 'labels' => ['uk' => 'Білий']],
        ]]]);
        $product = $this->product('Коляска Priam 16 ГБ, 2 кг');
        foreach ([[16, 2, 'black', 'Китай'], [32, 3, 'white', null]] as $index => [$ram, $weight, $color, $country]) {
            $variant = ProductVariant::query()->create(['workspace_id' => $this->workspace->id, 'product_id' => $product->id, 'sku' => 'V-'.$index]);
            foreach (array_filter(['c_ram' => $ram, 'c_weight' => $weight, 'color' => $color, 'c_country' => $country]) as $code => $value) {
                $this->fill($variant, $code, $value);
            }
        }
        $unit = static fn (string $text): array => ['separator' => 'comma', 'suffix' => array_fill_keys(NameSettings::languages(), $text)];
        $settings = static fn (array $blocks): array => app(DemoNames::class)->settings(NameSettings::normalize([
            'blocks' => array_fill_keys(NameSettings::languages(), ['type', 'brand', 'model', ...$blocks, 'tail']),
            'required' => ['type', 'field:c_ram'],
            'block_options' => ['field:c_ram' => $unit('ГБ'), 'field:c_weight' => $unit('кг')],
        ]));
        $blocks = ['color', 'field:c_ram', 'field:c_weight', 'field:c_country'];
        $compose = fn (array $blocks): NameResult => (new NameComposer($settings($blocks)))
            ->compose(app(NameCatalog::class)->products($this->workspace, 1, codes: ['c_ram', 'c_weight', 'c_country'])[0]);
        $differs = static fn (NameResult $result): array => array_column(array_filter(
            $result->problems, static fn (array $item): bool => $item['problem'] === AiNameProblem::FieldDiffers,
        ), 'detail');

        $undeclared = $compose($blocks);
        $this->assertSame([], $undeclared->variants, 'A difference alone makes no choice.');
        $this->assertSame('Коляска Cybex Priam', $undeclared->names['uk']);
        $this->assertEqualsCanonicalizing(['color', 'c_ram', 'c_weight', 'c_country'], $differs($undeclared));

        $this->choose($product, 'color', 'c_ram');
        $result = $compose($blocks);
        $this->assertSame('Коляска Cybex Priam', $result->names['uk']);
        $this->assertSame(
            ['Коляска Cybex Priam, чорна, 16 ГБ', 'Коляска Cybex Priam, біла, 32 ГБ'],
            array_map(static fn (NameResult $variant): ?string => $variant->names['uk'], $result->variants),
        );
        $this->assertEqualsCanonicalizing(['c_weight', 'c_country'], $differs($result));
        $this->assertNotContains('no_field', self::problems($result));
        $this->assertContains('choice_outside_rule', self::problems($compose(['color'])));

        $page = Livewire::actingAs($this->owner)->withQueryParams(['product' => (string) $product->id])->test(ManageNames::class);
        $page->call('addField', 'c_weight')->assertSee(__('ai.name_problem.field_differs').': c_weight поле');

        $third = ProductVariant::query()->create(['workspace_id' => $this->workspace->id, 'product_id' => $product->id, 'sku' => 'V-3']);
        $this->fill($third, 'c_ram', 64);
        $last = $compose($blocks)->variants[2];
        $this->assertNull($last->names['uk'], 'A variant without its colour gets no name.');
        $this->assertContains('no_field', self::problems($last));
    }

    #[Test]
    public function a_word_of_the_supplier_does_not_bring_back_a_value_that_differs(): void
    {
        $settings = [
            'blocks' => array_fill_keys(NameSettings::languages(), ['type', 'brand', 'model', 'field:c_material', 'extra']),
            'values' => [[...NameSettings::newWord('бавовна'), 'words' => array_fill_keys(NameSettings::languages(), 'бавовна'), 'also' => 'бавовняна', 'field' => 'c_material']],
        ];
        $values = ['c_material' => ['Бавовна', 'Поліестер']];
        $name = 'Коляска Priam бавовняна';

        $this->assertSame('Коляска Cybex Priam, бавовна', $this->compose(new NameProduct('1', $name, 'Cybex', 'Priam'), $settings)->names['uk']);
        $common = $this->compose(new NameProduct('1', $name, 'Cybex', 'Priam', differing: $values), $settings);
        $this->assertSame('Коляска Cybex Priam', $common->names['uk']);
        $this->assertContains('field_differs', self::problems($common));

        $variant = $this->compose(new NameProduct('1', $name, 'Cybex', 'Priam', axes: $values, isVariant: true), $settings);
        $this->assertNull($variant->names['uk'], 'The word is not the value of this variant.');
        $this->assertContains('no_field', self::problems($variant));
    }

    #[Test]
    public function words_of_the_shop_are_translated_kept_removed_or_put_into_a_field(): void
    {
        $word = static fn (string $uk, string $kind = 'translate', string $field = '', string $de = ''): array => [
            ...NameSettings::newWord($uk), 'words' => ['uk' => $uk, 'ru' => $uk, 'en' => $uk, 'de' => $de], 'kind' => $kind, 'field' => $field,
        ];
        $settings = ['values' => [
            $word('Леопард', field: 'pattern', de: 'Leopard'), $word('восьминіг', de: 'Oktopus'), $word('Аполло', 'keep'),
            $word('Немає в наявності', 'service'), $word('новинка', 'service'),
        ]];
        $name = 'Немає в наявності. Коляска Аполло Priam Леопард 92/98 "Восьминіг" НОВИНКА';
        $product = new NameProduct('1', $name, 'Cybex', 'Priam');

        $result = $this->compose($product, $settings);
        $this->assertSame([], $result->problems);
        $this->assertSame('Коляска Cybex Priam Аполло Леопард «восьминіг», 92/98', $result->names['uk'], 'A word with a field that has no place in the rule is not lost.');
        $this->assertSame('Cybex Kinderwagen Priam Аполло Leopard „Oktopus“, 92/98', $result->names['de']);
        $this->assertSame(['Немає в наявності', 'НОВИНКА'], $result->facts->removed);

        $waiting = $this->compose(new NameProduct('1', 'Коляска Priam Cotton', 'Cybex', 'Priam'), ['values' => [$word('Cotton')]]);
        $this->assertNull($waiting->names['de'], 'A word to translate is not copied, even in Latin letters.');
        $this->assertContains('words_untranslated', self::problems($waiting));

        $order = ['type', 'brand', 'extra', 'field:pattern', 'tail'];
        $placed = $this->compose($product, [...$settings, 'blocks' => array_fill_keys(NameSettings::languages(), $order)]);
        $this->assertSame('Коляска Cybex Аполло «восьминіг», Леопард, 92/98', $placed->names['uk']);
    }

    #[Test]
    public function lost_words_and_equal_names_are_reported(): void
    {
        $toy = [...NameSettings::newWord('іграшка'), 'words' => array_fill_keys(NameSettings::languages(), 'іграшка'), 'also' => 'розвиваюча іграшка', 'without_model' => true];
        $shortened = $this->compose(new NameProduct('1', 'Розвиваюча іграшка', 'Cybex'), ['types' => [$toy]]);
        $this->assertSame([['problem' => AiNameProblem::TypeShortened, 'detail' => 'розвиваюча']], $shortened->problems);

        $same = NameResult::markSameNames(array_map($this->compose(...), [
            new NameProduct('1', 'Коляска', 'Cybex', 'Priam'), new NameProduct('2', 'Коляска', 'Cybex', 'Priam'), new NameProduct('3', 'Коляска', 'Cybex', 'Balios'),
        ]));
        $this->assertSame([['same_name'], ['same_name'], []], array_map(self::problems(...), $same));
        $this->assertSame('1', $same[0]->problems[0]['detail']);
        $this->assertFalse($same[0]->isReady());
    }

    #[Test]
    public function a_field_the_platform_hides_from_buyers_is_never_offered(): void
    {
        $this->seed(FieldDefinitionSeeder::class);
        $fields = app(NameCatalog::class)->fields($this->workspace);
        $this->assertArrayHasKey('size', $fields);
        $this->assertArrayHasKey('material', $fields);
        foreach (['backorder_policy', 'credit_limit', 'net_weight', 'description', 'name', 'model', 'color'] as $code) {
            $this->assertArrayNotHasKey($code, $fields);
        }
        Livewire::actingAs($this->manager)->test(ManageNames::class)->call('addField', 'credit_limit')->assertNotFound();
    }

    private function field(string $code, AttributeDataType $type, FieldAssignmentLevel $level = FieldAssignmentLevel::Product): void
    {
        app(FieldDefinitionMutationService::class)->create($this->owner, $this->workspace, new CreateFieldData(
            AttributeScope::WorkspaceCustom, $code, ['uk' => $code.' поле'], $type, $level, 'characteristics', null, true,
        ));
    }

    private function choose(Product $product, string ...$codes): void
    {
        foreach ($codes as $order => $code) {
            $binding = FieldBinding::query()->where('object_type', FieldObjectType::ProductVariant)
                ->whereHas('fieldDefinition', static fn ($query) => $query->where('code', $code))->sole();
            ProductVariantAxis::query()->create([
                'workspace_id' => $this->workspace->id, 'product_id' => $product->id, 'field_binding_id' => $binding->id, 'sort_order' => $order,
            ]);
        }
    }

    private function fill(Product|ProductVariant $target, string $code, mixed $value): void
    {
        $type = $target instanceof Product ? FieldObjectType::Product : FieldObjectType::ProductVariant;
        $binding = FieldBinding::query()->where('object_type', $type)->whereHas('fieldDefinition', static fn ($query) => $query->where('code', $code))->sole();
        app(GovernedDynamicFieldValueWriter::class)->set($this->workspace->id, $type, $target->id, $binding->id, $value);
    }

    #[Test]
    public function the_list_shows_only_products_of_this_shop_and_changes_none(): void
    {
        $own = $this->product('Люлька Cybex Priam');
        $foreign = $this->product('Секретна коляска Priam', $this->otherWorkspace());

        Livewire::actingAs($this->manager)->withQueryParams(['tab' => 'products'])->test(ManageNames::class)
            ->assertSee('Люлька Cybex Priam')->assertSee('люлька (1)')->assertDontSee('Секретна');
        Livewire::actingAs($this->manager)->withQueryParams(['product' => (string) $foreign->id])->test(ManageNames::class)->assertDontSee('Секретна');
        Livewire::actingAs($this->owner)->withQueryParams(['level' => 'platform', 'product' => (string) $own->id])->test(ManageNames::class)
            ->assertDontSee('Люлька Cybex Priam');
        $this->assertSame('Люлька Cybex Priam', $own->refresh()->name);
    }

    #[Test]
    public function the_number_of_queries_does_not_grow_with_products(): void
    {
        $count = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            Livewire::actingAs($this->manager)->withQueryParams(['tab' => 'products'])->test(ManageNames::class)->assertOk();

            return count(DB::getQueryLog());
        };
        $this->product('Коляска Cybex Priam');
        $count();
        $one = $count();
        foreach (range(1, 10) as $number) {
            $this->product('Коляска Cybex Priam '.$number, brand: 'Brand '.$number);
        }

        $this->assertSame($one, $count());
    }

    #[Test]
    public function the_browser_can_call_only_what_it_needs_and_every_text_is_translated(): void
    {
        $public = array_filter(
            (new \ReflectionClass(ManageNames::class))->getMethods(\ReflectionMethod::IS_PUBLIC),
            static fn (\ReflectionMethod $method): bool => str_starts_with((string) $method->getFileName(), app_path('Filament/Pages/Ai')) && ! $method->isStatic(),
        );
        $this->assertEqualsCanonicalizing([
            'getTitle', 'getSubheading', 'getBreadcrumbs', 'mount', 'updatedLevel', 'activateVersionAction',
            'setOrder', 'addField', 'useCommonOrder', 'addWord', 'removeWord', 'acceptShopWord', 'acceptSureShopWords', 'removeSameType', 'showProduct', 'togglePreparation',
        ], array_values(array_map(static fn (\ReflectionMethod $method): string => $method->getName(), $public)));

        $keys = array_map(static fn (AiNameProblem $problem): string => 'ai.name_problem.'.$problem->value, AiNameProblem::cases());
        foreach (['action' => AiNameAction::cases(), 'scope' => AiNameScope::cases(), 'block' => AiNameBlock::cases(), 'separator' => AiNameSeparator::cases(), 'word_kind' => AiNameWordKind::cases()] as $group => $cases) {
            array_push($keys, ...array_map(static fn (\BackedEnum $case): string => 'ai.name_'.$group.'.'.$case->value, $cases));
        }
        foreach (array_keys(NameSettings::defaults()) as $setting) {
            $keys[] = 'ai.names.fields.'.$setting;
        }
        foreach (NameSettings::DICTIONARIES as $dictionary) {
            $keys[] = 'ai.names.hints.'.$dictionary;
        }
        array_push($keys, 'ai.names.unknown.types', 'ai.names.unknown.types_hint', 'ai.names.unknown.values', 'ai.names.unknown.values_hint');
        foreach (['original', 'stored', 'language', 'type', 'brand', 'model', 'color', 'filter_color', 'values', 'removed', 'field_color'] as $fact) {
            $keys[] = 'ai.names.facts.'.$fact;
        }
        foreach ([app_path('Filament/Pages/Ai/ManageNames.php'), resource_path('views/filament/pages/ai/manage-names.blade.php'), resource_path('views/filament/pages/ai/partials/name-problems.blade.php')] as $file) {
            preg_match_all("/__\\('(ai\\.[a-z_.]+[a-z_])'/", (string) file_get_contents($file), $found);
            $keys = [...$keys, ...$found[1]];
        }
        foreach (['uk', 'ru', 'en'] as $locale) {
            foreach (array_unique($keys) as $key) {
                $this->assertTrue(Lang::hasForLocale($key, $locale), $locale.' '.$key);
            }
        }
    }

    private function versions(): ProcessVersions
    {
        return ProcessVersions::of(NameSettings::class);
    }

    #[Test]
    public function a_name_without_a_type_of_goods_needs_it_and_nothing_else(): void
    {
        $pairs = [
            'BP-000776' => ['Medivon Revit', 'масажер для рук'],
            'BP-000775' => ['Medivon Solé Duo', 'компресійний масажер для ніг'],
            'BP-000774' => ['Medivon Travel 3', 'масажна подушка'],
            'BP-000773' => ['Medivon Lumera Plus', 'світлодіодна панель для тіла'],
        ];
        $types = [];
        foreach ($pairs as $i => [$s, $kind]) {
            $types[] = [...NameSettings::newWord($kind), 'id' => 't'.count($types), 'words' => ['uk' => $kind]];
        }
        $composer = new NameComposer(NameSettings::normalize(['types' => $types]), ['Medivon']);
        $counts = [0, 0];
        foreach ($pairs as $sku => [$s, $kind]) {
            foreach ([$s, $kind.' '.$s] as $i => $input) {
                $result = $composer->compose(new NameProduct(key: $sku, name: $s, brand: 'Medivon', source: $input));
                $counts[$i] += (int) ($result->isCertainIn('uk') && filled($result->names['uk']) && mb_strtolower($result->names['uk']) === mb_strtolower($kind.' '.$s));
            }
        }
        $this->assertSame([0, 4], $counts);
    }

    #[Test]
    public function a_type_in_another_language_is_read_by_the_same_dictionary(): void
    {
        $dictionary = [
            'masażer dłoni' => 'масажер для рук',
            'masażer uciskowy do nóg' => 'компресійний масажер для ніг',
            'poduszka masująca' => 'масажна подушка',
            'panel LED do ciała' => 'світлодіодна панель для тіла',
        ];
        $types = [];
        foreach ($dictionary as $alias => $term) {
            $types[] = [...NameSettings::newWord($alias), 'id' => 'k'.count($types), 'words' => ['uk' => $term]];
        }
        $cfg = NameSettings::normalize(['types' => $types]);
        $words = new WordList($cfg['types']);
        $compose = new NameComposer($cfg, ['Medivon']);
        $items = [
            ['Medivon Revit', 'Masażer dłoni', 'Масажер для рук Medivon Revit'],
            ['Medivon Travel 3', 'Poduszka masująca', 'Масажна подушка Medivon Travel 3'],
            ['Medivon Lumera Plus', 'Panel LED do ciała', 'Світлодіодна панель для тіла Medivon Lumera Plus'],
            ['Medivon Solé Duo', 'Masażer uciskowy do nóg', 'Компресійний масажер для ніг Medivon Solé Duo'],
        ];
        foreach ($items as $i => [$raw,$kind,$expected]) {
            $this->assertCount(1, $words->all($kind));
            $result = $compose->compose(new NameProduct(key: (string) $i, name: $raw, brand: 'Medivon', source: $kind.' '.$raw));
            $this->assertSame($expected, $result->names['uk']);
            $this->assertTrue($result->isCertainIn('uk'));
        }
        $this->assertCount(0, $words->all('Higiena'));
    }

    #[Test]
    public function the_screen_counts_every_language_as_a_run_would(): void
    {
        $settings = NameSettings::normalize(['types' => [[
            ...NameSettings::newWord('мішок'), 'without_model' => true, 'note' => '«Footmuff» це конверт у коляску.',
            'words' => ['uk' => 'мішок', 'ru' => 'мешок', 'en' => 'footmuff', 'de' => 'Fußsack'],
        ]]]);
        $result = (new NameComposer($settings))->compose(new NameProduct('1', 'Мішок Cybex', 'Cybex'));
        $this->assertTrue($result->isCertainIn('uk'));
        $this->assertFalse($result->isCertainIn('en'));
        $screen = Livewire::actingAs($this->manager)->withQueryParams(['tab' => 'translations'])->test(ManageNames::class)->set('scope', 'all')->instance();
        $plan = (new \ReflectionMethod(ManageNames::class, 'plan'))->invoke($screen, [$result]);
        $this->assertSame([1, 1], [$plan['uk']['ready'], $plan['en']['check']]);
    }

    #[Test]
    public function a_shorter_model_of_another_card_proves_no_colour(): void
    {
        $settings = app(DemoNames::class)->settings(NameSettings::normalize([]));
        $settings['types'][] = [...NameSettings::newWord('смартфон'), 'words' => array_fill_keys(NameSettings::languages(), 'смартфон')];
        $brand = 'Google';
        $product = new NameProduct('1', 'Смартфон Google Pixel 8 Pro Black', $brand);
        $sibling = new NameProduct('2', 'Смартфон Google Pixel 8 White', $brand, 'Pixel 8');
        $results = [];
        foreach ([[$product], [$product, $sibling]] as $catalogue) {
            $r = (new NameComposer($settings, [], $catalogue))->compose($product);
            $results[] = [$r->facts->model, $r->facts->originalColor, $r->facts->isModelClear, $r->names['uk'], $r->isCertainIn('uk')];
        }
        $this->assertFalse($r->facts->isModelClear && $r->facts->model === 'Pixel 8');
    }

    #[Test]
    public function a_version_and_a_colour_repeated_in_two_generations_prove_no_colour(): void
    {
        $settings = app(DemoNames::class)->settings(NameSettings::normalize([]));
        $settings['types'][] = [...NameSettings::newWord('смартфон'), 'words' => array_fill_keys(NameSettings::languages(), 'смартфон')];
        $products = [];
        foreach (['Pixel 8 Pro Black', 'Pixel 8 White', 'Pixel 9 Pro Black'] as $name) {
            $products[] = new NameProduct($name, 'Смартфон Google '.$name, 'Google');
        }
        $r = (new NameComposer($settings, [], $products))->compose($products[0]);
        $this->assertFalse($r->facts->isModelClear && $r->facts->model === 'Pixel 8');
    }

    #[Test]
    public function a_shade_of_the_dictionary_is_always_told_from_the_model(): void
    {
        $settings = app(DemoNames::class)->settings(NameSettings::normalize([]));
        $settings['types'][] = [...NameSettings::newWord('навушники'), 'words' => array_fill_keys(NameSettings::languages(), 'навушники')];
        $settings['colors'][] = [...NameSettings::newWord('Ruby Red'), 'id' => 'shade', 'words' => array_fill_keys(NameSettings::languages(), 'Ruby Red'), 'base' => 'red'];
        $settings = NameSettings::normalize($settings);
        $product = static fn (string $name, ?string $model = null): NameProduct => new NameProduct($name, 'Навушники '.$name, 'Sony', $model);
        foreach ([
            ['Tune 3 Ruby Red', ['Tune 3 Night Blue', 'Live 2 Ruby Red'], 'Tune 3'],
            ['Tune Ruby Red', [['Tune White', 'Tune']], 'Tune'],
        ] as [$name,$others,$expected]) {
            $result = (new NameComposer($settings, [], array_map(static fn (array|string $o): NameProduct => $product(...(array) $o), [$name, ...$others])))->compose($product($name));
            $out = [$result->names['uk'], $result->facts->model, $result->facts->originalColor, $result->facts->isModelClear];
            $this->assertSame(['Навушники Sony '.$expected.', Ruby Red', $expected, 'Ruby Red', true], $out);
        }
    }
}
