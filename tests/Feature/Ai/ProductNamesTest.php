<?php

namespace Tests\Feature\Ai;

use App\Enums\AiNameProblem;
use App\Enums\AiProcessVersionStatus;
use App\Filament\Pages\Ai\ManageAi;
use App\Filament\Pages\Ai\ManageNames;
use App\Models\Brand;
use App\Models\Product;
use App\Models\Workspace;
use App\Services\Ai\Names\DemoNames;
use App\Services\Ai\Names\NameComposer;
use App\Services\Ai\Names\NameProduct;
use App\Services\Ai\Names\NameResult;
use App\Services\Ai\Names\NameSettings;
use App\Services\Ai\Process\ProcessVersions;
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
        $result = $this->compose(new NameProduct('1', 'Коляска Cybex Priam', 'Cybex', 'Priam', ['Чорний']));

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
        yield 'unknown colour' => [new NameProduct('1', 'Коляска Priam', 'Cybex', 'Priam', ['Хакі']), [AiNameProblem::ColorUntranslated]];
        yield 'two colours disagree' => [new NameProduct('1', 'Коляска Priam, біла', 'Cybex', 'Priam', ['Чорний']), [AiNameProblem::ColorConflict]];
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
            foreach (['settings', 'dictionary', 'products', 'versions'] as $tab) {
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
