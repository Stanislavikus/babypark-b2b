<?php

namespace Tests\Feature\Ai;

use App\Enums\AiNameAction;
use App\Enums\AiNameProblem;
use App\Enums\AiNameScope;
use App\Enums\AiProcessVersionStatus;
use App\Enums\LocalizedProductField;
use App\Enums\LocalizedValueOrigin;
use App\Enums\TranslationState;
use App\Filament\Pages\Ai\ManageAi;
use App\Filament\Pages\Ai\ManageNames;
use App\Models\Brand;
use App\Models\DataSource;
use App\Models\Product;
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
use App\Services\Ai\Process\ProcessVersions;
use App\Services\Localization\ProductLocalizedValueWriter;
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

        $this->assertSame('Коляска Anex AIR-X AX-08/L, чорна, 3 в 1, 120×60 см', $result->names['uk']);
        $this->assertSame('Anex Kinderwagen AIR-X AX-08/L, schwarz, 3-in-1, 120×60 cm', $result->names['de']);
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
        yield 'shade agrees with its filter colour' => ['Коляска Cybex Priam, антрацит', ['Сірий'], [], 'Коляска Cybex Priam', ['color_unconfirmed', 'extra_words']];
        yield 'commercial name' => ['Коляска Cybex Priam – Petrol Blue', ['Синій'], [], 'Коляска Cybex Priam, Petrol Blue', ['color_unknown']];
        yield 'commercial name of two words without a dash' => ['Коляска Cybex Priam Grey Lime', ['Синій'], [], 'Коляска Cybex Priam, Grey Lime', ['color_unknown']];
        yield 'after the article number' => ['Коляска Cybex Priam MD-01 SHEA, 4006381333931', [], ['MD-01', '4006381333931'], 'Коляска Cybex Priam, SHEA', ['color_unknown']];
        yield 'sizes and months between dashes' => ['Коляска Cybex Priam - чорний - M – 9-12 місяці', [], [], 'Коляска Cybex Priam, чорна, розмір M, 9-12 місяців', []];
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

    #[Test]
    public function months_agree_with_the_last_number_of_a_range(): void
    {
        $months = fn (string $age): array => array_map(
            static fn (string $name): string => trim((string) strrchr($name, ','), ', '),
            $this->compose(new NameProduct('1', 'Коляска Cybex Priam, '.$age, 'Cybex', 'Priam'))->names,
        );

        $this->assertSame('0-3 місяці', $months('0-3 місяців')['uk']);
        $this->assertSame('0-3 месяца', $months('0-3 місяці')['ru']);
        $this->assertSame('0-3 months', $months('0-3 місяці')['en']);
        $this->assertSame('20-24 місяці', $months('20-24 місяці')['uk']);
        $this->assertSame('9-12 месяцев', $months('9-12 місяці')['ru']);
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
        $this->assertSame('зимова «Чорна зірка»', $result->problems[0]['detail']);
        $this->assertSame('Коляска Cybex Priam', $result->names['uk'], 'A colour inside quotes is a part of a title.');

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
            'setOrder', 'useCommonOrder', 'addWord', 'removeWord', 'showProduct',
        ], array_values(array_map(static fn (\ReflectionMethod $method): string => $method->getName(), $public)));

        $keys = array_map(static fn (AiNameProblem $problem): string => 'ai.name_problem.'.$problem->value, AiNameProblem::cases());
        foreach ([...AiNameAction::cases(), ...AiNameScope::cases()] as $case) {
            $keys[] = ($case instanceof AiNameAction ? 'ai.name_action.' : 'ai.name_scope.').$case->value;
        }
        foreach (['original', 'stored', 'language', 'type', 'brand', 'model', 'color', 'filter_color', 'field_color'] as $fact) {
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
}
