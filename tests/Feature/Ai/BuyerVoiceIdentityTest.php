<?php

namespace Tests\Feature\Ai;

use App\Enums\BuyerVoiceSearch;
use App\Enums\BuyerVoiceState;
use App\Enums\FieldObjectType;
use App\Filament\Pages\Ai\ManageNames;
use App\Jobs\Ai\SettleBuyerVoiceJob;
use App\Models\Brand;
use App\Models\BuyerVoiceLookup;
use App\Models\BuyerVoiceRecord;
use App\Models\FieldBinding;
use App\Models\Product;
use App\Services\Ai\BuyerVoice\BuyerVoiceCollector;
use App\Services\Ai\BuyerVoice\SavedReviews;
use App\Services\Ai\BuyerVoice\ShoppingAnswer;
use App\Services\Ai\BuyerVoice\TitleMatch;
use App\Services\Ai\BuyerVoice\TitleWords;
use App\Services\Ai\BuyerVoice\VoiceModel;
use App\Services\Ai\Names\NameProduct;
use App\Services\Ai\Names\NameSettings;
use App\Services\Ai\Process\ProcessVersions;
use App\Services\Fields\GovernedDynamicFieldValueWriter;
use Database\Seeders\FieldDefinitionSeeder;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/** Whose reviews they are, in shops of several trades. No foreign review comes first, more found ones second. */
final class BuyerVoiceIdentityTest extends AiTestCase
{
    /** Words of several shops: only types of goods, no brand and no model. */
    private const TYPES = [
        ['drill', 'дриль', 'drill, bohrmaschine, wiertarka', 1], ['battery', 'акумулятор', 'battery', 1], ['case', 'кейс', 'carrying case', 1],
        ['phone', 'смартфон', 'smartphone', 2], ['cover', 'чохол', 'case cover, etui', 2], ['glass', 'захисне скло', 'screen protector', 2], ['headphones', 'навушники', 'headphones, kopfhörer', 2],
        ['perfume', 'парфумована вода', 'eau de parfum, edp', 3], ['toilet_water', 'туалетна вода', 'eau de toilette, edt', 3], ['shampoo', 'шампунь', 'shampoo', 3],
        ['bike', 'велосипед', 'bicycle, fahrrad', 4], ['ebike', 'електровелосипед', 'e-bike', 4], ['helmet', 'шолом', 'helmet', 4],
        ['chair', 'крісло', 'armchair, fotel', 5], ['stool', 'пуф', 'ottoman', 5],
        ['pads', 'гальмівні колодки', 'brake pads', 6], ['disc', 'гальмівний диск', 'brake disc', 6],
        ['stroller', 'коляска', 'wózek', 7], ['trolley', 'візок для покупок', 'wózek', 8], ['rain', 'дощовик', '', 7], ['carrycot', 'люлька', '', 7],
    ];

    /**
     * @param  list<string>  $titles  all titles of one product of the service
     * @param  list<string>  $colors  colours in the data of our card
     */
    #[Test]
    #[DataProvider('trades')]
    public function a_product_is_ours_only_when_its_titles_prove_it(string $brand, string $model, string $name, array $titles, bool $expected, array $colors = []): void
    {
        $match = new TitleMatch(self::settings());
        $ours = $match->model(new NameProduct('1', $name, $brand, $model, $colors), $brand, $model, null);
        $offers = array_map(static fn (string $title): array => ['id' => '71', 'title' => $title, 'reviews' => 900], $titles);

        foreach (BuyerVoiceSearch::cases() as $by) {
            $this->assertSame($expected, ShoppingAnswer::choose($offers, $ours, $by, $match)['is_sure'] ?? false);
            $this->assertSame($expected, ShoppingAnswer::choose(array_reverse($offers), $ours, $by, $match)['is_sure'] ?? false, 'The order of titles decides nothing.');
        }
    }

    /** @return iterable<string, array{0: string, 1: string, 2: string, 3: list<string>, 4: bool, 5?: list<string>}> */
    public static function trades(): iterable
    {
        yield 'tool' => ['Bosch', 'GSR 12V-15', 'Дриль Bosch GSR 12V-15', ['Дриль Bosch GSR 12V-15'], true];
        yield 'tool in another language' => ['Bosch', 'GSR 12V-15', 'Дриль Bosch GSR 12V-15', ['Wiertarka Bosch GSR 12V-15'], true];
        yield 'tool: another set' => ['Bosch', 'GSR 12V-15', 'Дриль Bosch GSR 12V-15', ['Дриль Bosch GSR 12V-15 FC'], false];
        yield 'tool: its battery' => ['Bosch', 'GSR 12V-15', 'Дриль Bosch GSR 12V-15', ['Акумулятор Bosch GSR 12V-15'], false];
        yield 'tool: with two batteries' => ['Bosch', 'GSR 12V-15', 'Дриль Bosch GSR 12V-15', ['Дриль Bosch GSR 12V-15 + 2 акумулятори'], false];
        yield 'battery of a tool and the bare tool' => ['Bosch', 'GSR 12V-15', 'Акумулятор Bosch GSR 12V-15', ['Bosch GSR 12V-15'], false];
        yield 'battery for a tool and the bare tool' => ['Bosch', 'GSR 12V-15', 'Акумулятор для Bosch GSR 12V-15', ['Bosch GSR 12V-15'], false];
        yield 'battery itself' => ['Bosch', 'GSR 12V-15', 'Акумулятор Bosch GSR 12V-15', ['Акумулятор Bosch GSR 12V-15'], true];

        yield 'phone' => ['Samsung', 'Galaxy S24', 'Смартфон Samsung Galaxy S24 128GB', ['Смартфон Samsung Galaxy S24 128GB Black'], true, ['Білий']];
        yield 'phone: more memory' => ['Samsung', 'Galaxy S24', 'Смартфон Samsung Galaxy S24 128GB', ['Смартфон Samsung Galaxy S24 256GB'], false];
        yield 'phone: a bigger model' => ['Samsung', 'Galaxy S24', 'Смартфон Samsung Galaxy S24', ['Смартфон Samsung Galaxy S24 Ultra'], false];
        yield 'phone: a cheaper model' => ['Samsung', 'Galaxy S24', 'Смартфон Samsung Galaxy S24', ['Samsung Galaxy S24 FE Smartphone'], false];
        yield 'phone: its cover' => ['Samsung', 'Galaxy S24', 'Смартфон Samsung Galaxy S24', ['Etui Samsung Galaxy S24'], false];
        yield 'phone: the bare model is not enough' => ['Samsung', 'Galaxy S24', 'Смартфон Samsung Galaxy S24', ['Samsung Galaxy S24'], false];
        yield 'phone: another country names the goods' => ['Samsung', 'Galaxy S24', 'Смартфон Samsung Galaxy S24', ['Samsung Galaxy S24', 'Samsung Galaxy S24 smartphone'], true];
        yield 'cover and the bare phone' => ['Samsung', 'Galaxy S24', 'Чохол Samsung Galaxy S24', ['Samsung Galaxy S24'], false];
        yield 'cover and the glass' => ['Samsung', 'Galaxy S24', 'Чохол Samsung Galaxy S24', ['Захисне скло Samsung Galaxy S24'], false];
        yield 'headphones of the next generation' => ['Sony', 'WH-1000XM4', 'Навушники Sony WH-1000XM4', ['Навушники Sony WH-1000XM5'], false];
        yield 'headphones by a generation in words' => ['Apple', 'AirPods Pro', 'Навушники Apple AirPods Pro', ['Навушники Apple AirPods Pro 2nd generation'], false];
        yield 'one product, a generation only in one country' => ['Apple', 'AirPods Pro', 'Навушники Apple AirPods Pro', ['Навушники Apple AirPods Pro', 'Apple AirPods Pro Gen 2'], false];

        yield 'perfume' => ['Dior', 'Sauvage', 'Парфумована вода Dior Sauvage 100 мл', ['Eau de Parfum Dior Sauvage 100 ml'], true];
        yield 'perfume: a toilet water of the same name' => ['Dior', 'Sauvage', 'Парфумована вода Dior Sauvage 100 мл', ['Туалетна вода Dior Sauvage 100 мл'], false];
        yield 'perfume: another volume' => ['Dior', 'Sauvage', 'Парфумована вода Dior Sauvage 100 мл', ['Парфумована вода Dior Sauvage 60 мл'], false];
        yield 'perfume: a flanker' => ['Dior', 'Sauvage', 'Парфумована вода Dior Sauvage', ['Парфумована вода Dior Sauvage Elixir'], false];

        yield 'bicycle in a colour' => ['Trek', 'FX 2', 'Велосипед Trek FX 2, синій', ['Велосипед Trek FX 2, червоний'], true, ['Синій']];
        yield 'bicycle with a motor' => ['Trek', 'FX 2', 'Велосипед Trek FX 2', ['Електровелосипед Trek FX 2'], false];
        yield 'bicycle of a year' => ['Trek', 'FX 2', 'Велосипед Trek FX 2', ['Велосипед Trek FX 2 2025'], false];
        yield 'bicycle with better parts' => ['Trek', 'FX 2', 'Велосипед Trek FX 2', ['Велосипед Trek FX 2 Disc'], false];

        yield 'armchair' => ['Ikea', 'Strandmon', 'Крісло Ikea Strandmon', ['Fotel Ikea Strandmon'], true];
        yield 'armchair: its footstool' => ['Ikea', 'Strandmon', 'Крісло Ikea Strandmon', ['Пуф Ikea Strandmon'], false];
        yield 'armchair: a kids one' => ['Ikea', 'Strandmon', 'Крісло Ikea Strandmon', ['Крісло Ikea Strandmon дитяче'], false];

        yield 'brake pads' => ['Brembo', 'P 85 020', 'Гальмівні колодки Brembo P 85 020', ['Brembo P85020 brake pads'], true];
        yield 'brake pads and a disc' => ['Brembo', 'P 85 020', 'Гальмівні колодки Brembo P 85 020', ['Гальмівний диск Brembo P 85 020'], false];

        yield 'rain cover without «for»' => ['Anex', 'Air-Z', 'Дощовик Anex Air-Z', ['Anex Air-Z'], false];
        yield 'rain cover with «for»' => ['Anex', 'Air-Z', 'Дощовик для Anex Air-Z', ['Anex Air-Z'], false];
        yield 'a word of two categories is ours when one of them is' => ['Anex', 'Air-Z', 'Коляска Anex Air-Z', ['Wózek Anex Air-Z'], true];

        yield 'whisky: a colour is the name' => ['Johnnie Walker', 'Label', 'Віскі Johnnie Walker Label Black', ['Віскі Johnnie Walker Label Red'], false];
        yield 'whisky itself, the colour in another language' => ['Johnnie Walker', 'Label', 'Віскі Johnnie Walker Label чорний', ['Віскі Johnnie Walker Label Black'], true];
        yield 'perfume: a colour is the name' => ['Boss', 'Bottled', 'Парфумована вода Boss Bottled', ['Eau de Parfum Boss Bottled Orange'], false];

        yield 'numbers: 4.2 is not 42' => ['Epson', 'Beam 4.2', 'Смартфон Epson Beam 4.2', ['Смартфон Epson Beam 42'], false];
        yield 'numbers: a comma of another country' => ['Epson', 'Beam 4.2', 'Смартфон Epson Beam 4.2', ['Смартфон Epson Beam 4,2'], true];
        yield 'numbers: a model of one digit' => ['Fiio', '5', 'Навушники Fiio 5', ['Навушники Fiio 5.5'], false];
        yield 'numbers: the digit twice' => ['Fiio', '5', 'Навушники Fiio 5', ['Навушники Fiio 5 5'], false];
        yield 'numbers: 5 litres and 5,5' => ['Tefal', 'Duo', 'Каструля Tefal Duo 5 л', ['Каструля Tefal Duo 5,5 л'], false];
        yield 'numbers: 1,5 litres and 5,1' => ['Tefal', 'Duo', 'Каструля Tefal Duo 1,5 л', ['Каструля Tefal Duo 5,1 л'], false];
        yield 'numbers: a width of 55 and 55 by 55' => ['Ikea', 'Lack', 'Крісло Ikea Lack 55', ['Крісло Ikea Lack 55x55'], false];
        yield 'numbers: thousands are not taken for their parts' => ['Anker', 'Core', 'Акумулятор Anker Core 5 мАг', ['Акумулятор Anker Core 5 000 мАг'], false];
        yield 'numbers: 1-2 is not 12' => ['Trek', 'FX 1-2', 'Велосипед Trek FX 1-2', ['Велосипед Trek FX 12'], false];

        yield 'a card that does not say what it is' => ['Medivon', 'Lift', 'Medivon Lift', ['Medivon Lift 1 кс'], true];
        yield 'and other countries say more than it does' => ['Medivon', 'Lift', 'Medivon Lift', ['Medivon Lift', 'Masażer Medivon Lift', 'Medivon Lift Massagegerät'], false];
        yield 'covers of it in two languages' => ['Medivon', 'Lift', 'Medivon Lift', ['Medivon Lift', 'Etui Medivon Lift', 'Medivon Lift Hülle'], false];
        yield 'two versions are not two translations' => ['Anex', 'Air-Z', 'Коляска Anex Air-Z', ['Коляска Anex Air-Z', 'Коляска Anex Air-Z Plus', 'Коляска Anex Air-Z Pro'], false];
        yield 'a version beside a translation' => ['Anex', 'Air-Z', 'Коляска Anex Air-Z', ['Коляска Anex Air-Z', 'Коляска Anex Air-Z Plus', 'Stroller Anex Air-Z'], false];
        yield 'a version in a title without the brand' => ['Anex', 'Air-Z', 'Коляска Anex Air-Z', ['Коляска Anex Air-Z', 'Коляска Air-Z Plus'], false];
        yield 'words of the dictionary in every country' => ['Anex', 'Air-Z', 'Коляска Anex Air-Z', ['Anex Air-Z', 'Wózek Anex Air-Z', 'Коляска Air-Z'], true];
        yield 'one unknown word may be a version' => ['Medivon', 'Lift', 'Medivon Lift', ['Medivon Lift', 'Medivon Lift Adventure'], false];
        yield 'a version among translations' => ['Medivon', 'Lift', 'Medivon Lift', ['Medivon Lift', 'Masażer Medivon Lift Plus', 'Medivon Lift Plus Massagegerät'], false];
        yield 'a number among translations' => ['Medivon', 'Lift', 'Medivon Lift', ['Medivon Lift', 'Masażer Medivon Lift', 'Medivon Lift X200 Massagegerät'], false];
    }

    /** One more title may refuse a product or prove one that had only bare titles. It never takes a refusal back. */
    #[Test]
    public function one_more_title_never_takes_a_refusal_back(): void
    {
        $match = new TitleMatch(self::settings());
        $clean = ['Коляска Anex Air-Z', 'Anex Air-Z', 'Wózek Anex Air-Z', 'Air-Z'];
        $doubtful = ['Коляска Anex Air-Z Plus', 'Anex Air-Z Pro', 'Stroller Anex Air-Z', 'Anex Air-Z G2', 'Дощовик Anex Air-Z', 'Коляска Air-Z Max', 'Коляска Anex Air-Z 2 шт', 'Anex Air-Z Kinderwagen'];
        $titles = [...$clean, ...$doubtful];
        foreach (['Коляска Anex Air-Z', 'Anex Air-Z'] as $name) {
            $ours = $match->model(new NameProduct('1', $name, 'Anex', 'Air-Z'), 'Anex', 'Air-Z', null);
            for ($set = 1; $set < 2 ** count($titles); $set++) {
                $of = array_values(array_filter($titles, static fn (int $place): bool => ($set >> $place & 1) === 1, ARRAY_FILTER_USE_KEY));
                if ($match->owns($ours, $of)) {
                    $this->assertSame([], array_values(array_intersect($of, $doubtful)), $name.': '.implode(' | ', $of));
                }
            }
            $this->assertTrue($match->owns($ours, [$name]));
        }
    }

    #[Test]
    public function what_the_goods_are_may_stand_only_in_our_prepared_name(): void
    {
        $match = new TitleMatch(self::settings());
        $model = static fn (string $name): VoiceModel => $match->model(new NameProduct('1', $name, 'Medivon', 'Lift', source: 'Medivon Lift'), 'Medivon', 'Lift', null);

        $this->assertTrue($match->owns($model('Крісло Medivon Lift'), ['Medivon Lift', 'Fotel Medivon Lift']));
        $this->assertFalse($match->owns($model('Крісло Medivon Lift'), ['Medivon Lift', 'Чохол Medivon Lift']));
        $this->assertFalse($match->owns($model('Прилад Medivon Lift'), ['Medivon Lift', 'Fotel Medivon Lift']), 'Our card does not say it.');
    }

    /** @param list<string> $titles */
    #[Test]
    #[DataProvider('twoNames')]
    public function nothing_our_card_says_is_lost_behind_a_short_name_of_the_supplier(string $supplier, string $prepared, array $titles, bool $expected): void
    {
        $match = new TitleMatch(self::settings());
        foreach ([[$supplier, $prepared], [$prepared, $supplier]] as [$source, $name]) {
            $ours = $match->model(new NameProduct('1', $name, 'Anex', 'Air-Z', source: $source), 'Anex', 'Air-Z', null);
            $this->assertSame($expected, $ours !== null && $match->owns($ours, $titles), $source.' / '.$name);
            $plain = $match->model(new NameProduct('2', 'Коляска Anex Air-Z', 'Anex', 'Air-Z'), 'Anex', 'Air-Z', null);
            $this->assertSame($expected && $titles === ['Коляска Anex Air-Z'], $ours?->key === $plain->key);
        }
    }

    /** @return iterable<string, array{string, string, list<string>, bool}> */
    public static function twoNames(): iterable
    {
        $plain = ['Коляска Anex Air-Z'];
        yield 'a version' => ['Коляска Anex Air-Z', 'Коляска Anex Air-Z Plus', $plain, false];
        yield 'a version and the type' => ['Anex Air-Z', 'Коляска Anex Air-Z Plus', $plain, false];
        yield 'the version itself' => ['Anex Air-Z', 'Коляска Anex Air-Z Plus', ['Коляска Anex Air-Z Plus'], true];
        yield 'only the type' => ['Anex Air-Z', 'Коляска Anex Air-Z', $plain, true];
        yield 'an accessory' => ['Anex Air-Z', 'Дощовик Anex Air-Z', $plain, false];
        yield 'an accessory with «for»' => ['Anex Air-Z', 'Дощовик для Anex Air-Z', $plain, false];
        yield 'an accessory nobody knows' => ['Anex Air-Z', 'Підстаканник Anex Air-Z', ['Anex Air-Z'], false];
        yield 'a set' => ['Коляска Anex Air-Z', 'Коляска Anex Air-Z 3 в 1', $plain, false];
        yield 'a number' => ['Коляска Anex Air-Z', 'Коляска Anex Air-Z 2', $plain, false];
        yield 'other goods: nobody knows which' => ['Коляска Anex Air-Z', 'Дощовик Anex Air-Z', $plain, false];
        yield 'other goods, and a title of the second' => ['Коляска Anex Air-Z', 'Дощовик Anex Air-Z', ['Дощовик Anex Air-Z'], false];
        yield 'each says its own' => ['Коляска Anex Air-Z Plus', 'Коляска Anex Air-Z 2025', ['Коляска Anex Air-Z Plus'], false];
        yield 'a shade as a noun' => ['Коляска Anex Air-Z Anthracite', 'Коляска Anex Air-Z, антрацит', ['Коляска Anex Air-Z Anthracite'], true];
    }

    /** Whatever a shop adds to a title, in any place of it, the title no longer proves our model; and our own card with more words is another model. */
    #[Test]
    public function anything_added_to_a_title_is_noticed(): void
    {
        $match = new TitleMatch(self::settings());
        $added = [
            '2', '5', '100', '128', '.5', ',5', '/2', '-2', 'x2', '²', 'Ⅱ', '½', 'II', '№2', 'Ø5', '1/2', '1+1', '2 шт', '5 л', '60 Вт', 'v2', 'mk2', 'A', 'S', 'XL', 'β', '♀', '+',
            'Ultra', '(Ultra)', '[Pro]', '«Pro»', '*Pro*', 'Pro™', 'Black Edition', 'Orange', 'Carbon', 'дитячий', 'набір', 'без акумулятора', 'запчастина', 'refurbished', 'for kids', 'чохол', 'battery', 'коляска',
        ];
        $ours = [
            ['Bosch', 'GSR 12V-15', 'Дриль Bosch GSR 12V-15'], ['Samsung', 'Galaxy S24', 'Смартфон Samsung Galaxy S24 128GB'], ['Dior', 'Sauvage', 'Парфумована вода Dior Sauvage 100 мл'],
            ['Tefal', '5', 'Дриль Tefal 5 1,5 л'], ['Medivon', 'Lift', 'Medivon Lift'], ['Anex', 'Air-Z', 'Дощовик Anex Air-Z'],
        ];

        $wrong = [];
        foreach ($ours as [$brand, $model, $name]) {
            $of = static fn (string $name): VoiceModel => $match->model(new NameProduct('1', $name, $brand, $model), $brand, $model, null);
            $this->assertTrue($match->of($of($name), $name));
            $words = explode(' ', $name);
            foreach ($added as $more) {
                $titles = array_merge(...array_map(static fn (int $at): array => array_map(
                    static fn (string $gap): string => implode(' ', [...array_slice($words, 0, $at), $words[$at].$gap.$more, ...array_slice($words, $at + 1)]),
                    [' ', '', '-', ', '],
                ), array_keys($words)));
                $wrong = [...$wrong, ...array_filter([$more.' '.$name, ...$titles], static fn (string $title): bool => $match->of($of($name), $title) === true)];
                $longer = $of($name.' '.$more);
                if ($match->of($longer, $name) === true || $longer->key === $of($name)->key) {
                    $wrong[] = 'our card: '.$name.' '.$more;
                }
            }
        }
        $this->assertSame([], $wrong);
    }

    #[Test]
    public function the_same_title_gives_the_same_decision_in_a_catalogue_of_any_size_and_order(): void
    {
        $this->publish(self::settings());
        $this->seed(FieldDefinitionSeeder::class);
        $brand = Brand::query()->create(['workspace_id' => $this->workspace->id, 'name' => 'Anex']);
        $row = fn (string $name): array => ['workspace_id' => $this->workspace->id, 'brand_id' => $brand->id, 'name' => $name];
        $others = array_map(static fn (int $number): array => $row('Коляска Anex Series '.$number), range(1, 1100));

        foreach (['the carrycot is the oldest' => ['Люлька', 'Коляска'], 'the stroller is the oldest' => ['Коляска', 'Люлька']] as $order => [$first, $last]) {
            Product::query()->withoutGlobalScopes()->whereNotNull('id')->delete();
            $ids = [$first => $this->product($row($first.' Anex Modu Wagon'), 'Modu Wagon')];
            $type = Product::query()->findOrFail($ids[$first])->product_type_id;
            foreach (array_chunk($others, 200) as $portion) {
                Product::query()->insert(array_map(static fn (array $values): array => [...$values, 'sku' => fake()->unique()->uuid(), 'product_type_id' => $type], $portion));
            }
            $ids[$last] = $this->product($row($last.' Anex Modu Wagon'), 'Modu Wagon');

            $collector = app()->build(BuyerVoiceCollector::class);
            $model = array_first($collector->models($this->workspace, 1, [$ids['Коляска']])['models']);
            $this->assertFalse($collector->isProven($this->workspace, $model, null, ['Anex Modu Wagon']), $order);
            $this->assertTrue($collector->isProven($this->workspace, $model, null, ['Коляска Anex Modu Wagon']), $order);
            $this->assertFalse($collector->isProven($this->workspace, $model, null, ['Люлька Anex Modu Wagon']), $order);
        }
    }

    #[Test]
    public function words_of_other_shops_are_learned_from_one_product_under_two_titles(): void
    {
        $this->lookup('sony|wh 1000 xm 4#headphones', [
            ['1', 'Навушники Sony WH-1000XM4'], ['1', 'Sony WH-1000XM4 słuchawki'], ['2', 'Навушники Sony WF-C500'], ['2', 'Słuchawki Sony WF-C500'],
            ['5', 'Навушники Sony WH-CH520'], ['5', 'Навушники WH-CH520 Sony'], ['5', 'Sony WH-CH520 cuffie'],
            ['3', 'Чохол Sony WH-1000XM4'], ['3', 'Чохол Sony WH-1000XM4 Plus'],
        ]);
        $this->lookup('bosch|gsr 12 v 15#drill', [[null, 'Trapano Bosch GSR 12V-15'], [null, 'Bosch GSR 12V-15 custodia per trapano'], [null, 'Дриль Bosch GSR 12V-15 FC'], [null, 'Bosch GSR 12V-15 Sony']]);
        $this->lookup('trek|fx 2#bike', [['4', 'Гірський велосипед Trek FX 2']]);

        $words = array_map(static fn (array $row): array => [$row['kind'], $row['type'], $row['text'], $row['products'], $row['is_sure']], app(TitleWords::class)->proposals($this->workspace, self::settings()));
        $this->assertSame([
            ['word', 'headphones', 'słuchawki', 2, true],
            ['word', 'bike', 'гірський велосипед', 1, false],
            ['word', 'drill', 'trapano', 1, false],
            ['word', 'headphones', 'cuffie', 1, false],
        ], $words, '«Plus» after a cover is proposed to nobody, a part of a drill neither.');
        $this->assertSame([], app(TitleWords::class)->proposals($this->workspace, NameSettings::defaults()), 'Without types there is nothing to call.');
    }

    #[Test]
    public function a_person_confirms_a_word_once_and_it_works_for_every_brand_without_a_new_search(): void
    {
        Queue::fake();
        Http::fake();
        $this->publish(self::settings());
        $this->seed(FieldDefinitionSeeder::class);
        $brand = Brand::query()->create(['workspace_id' => $this->workspace->id, 'name' => 'JBL']);
        $id = $this->product(['workspace_id' => $this->workspace->id, 'brand_id' => $brand->id, 'name' => 'Навушники JBL Tune 510'], 'Tune 510');
        $this->lookup('sony|wh 1000 xm 4#headphones', [['1', 'Навушники Sony WH-1000XM4'], ['1', 'Sony WH-1000XM4 słuchawki'], ['2', 'Навушники Sony WF-C500'], ['2', 'Słuchawki Sony WF-C500']]);
        $this->lookup('?jbl|tune 510', [['9', 'Słuchawki JBL Tune 510']], ['brand' => 'JBL', 'state' => BuyerVoiceState::Done, 'found_id' => '9', 'found_title' => 'Słuchawki JBL Tune 510']);
        $review = BuyerVoiceRecord::withoutWorkspaceScope()->create(['workspace_id' => $this->workspace->id, 'buyer_voice_lookup_id' => BuyerVoiceLookup::query()->where('brand', 'JBL')->sole()->id, 'text' => 'Гарний звук', 'fingerprint' => 'a']);
        $settle = fn (): array => app()->build(SavedReviews::class)->settle($this->workspace, onlyAside: true);
        $this->assertNull($settle()[0]['owner']);

        $this->actingAs($this->owner);
        Livewire::test(ManageNames::class)->set('tab', 'dictionary')->assertSee('słuchawki')
            ->call('acceptSureShopWords')->assertDontSee('Sony WH-1000XM4 słuchawki')
            ->callAction('publish')->assertHasNoErrors();
        Queue::assertPushed(SettleBuyerVoiceJob::class, 1);
        app()->call([new SettleBuyerVoiceJob($this->workspace->id), 'handle']);

        $collector = app()->build(BuyerVoiceCollector::class);
        $key = $collector->models($this->workspace, 1, [$id])['products'][$id];
        $this->assertSame([$review->id], $collector->reviews($this->workspace, $key)->pluck('id')->all());
        Http::assertNothingSent();
    }

    #[Test]
    public function the_whole_check_reads_reviews_set_aside_too(): void
    {
        $this->seed(FieldDefinitionSeeder::class);
        $this->publish(self::settings());
        $brand = Brand::query()->create(['workspace_id' => $this->workspace->id, 'name' => 'Trek']);
        foreach (['FX 2', 'FX 4'] as $model) {
            $this->product(['workspace_id' => $this->workspace->id, 'brand_id' => $brand->id, 'name' => 'Велосипед Trek '.$model], $model);
        }
        $done = static fn (string $title): array => ['brand' => 'Trek', 'state' => BuyerVoiceState::Done, 'found_id' => 'g-'.$title, 'found_title' => $title];
        $this->lookup('?trek|fx 2#bike', [], $done('Велосипед Trek FX 2'));
        $this->lookup('trek|fx 4#bike', [], $done('Велосипед Trek FX 4 Disc'));
        $this->lookup('?trek|fx 4#bike', [], $done('Велосипед Trek FX 4 Carbon'));

        $this->artisan('buyer-voice:aside', ['--all' => true])->assertSuccessful();

        $this->assertSame([
            'Велосипед Trek FX 2' => 'trek|fx 2#bike', 'Велосипед Trek FX 4 Carbon' => '?trek|fx 4#bike', 'Велосипед Trek FX 4 Disc' => '??trek|fx 4#bike',
        ], BuyerVoiceLookup::query()->orderBy('found_title')->pluck('model_key', 'found_title')->all());
    }

    /** @return iterable<string, array{string}> */
    public static function newWords(): iterable
    {
        yield 'it stood in front as the kind of goods' => ['Дриль Bosch GSR 12V-15'];
        yield 'it was taken for a word of the model' => ['Drill Bosch GSR 12V-15'];
    }

    #[Test]
    #[DataProvider('newWords')]
    public function a_type_added_to_the_dictionary_does_not_leave_paid_reviews_behind(string $name): void
    {
        $this->seed(FieldDefinitionSeeder::class);
        $brand = Brand::query()->create(['workspace_id' => $this->workspace->id, 'name' => 'Bosch']);
        $id = $this->product(['workspace_id' => $this->workspace->id, 'brand_id' => $brand->id, 'name' => $name], 'GSR 12V-15');
        $key = fn (): string => app()->build(BuyerVoiceCollector::class)->models($this->workspace, 1, [$id])['products'][$id];
        $before = $key();
        $this->lookup($before, [['9', $name]], ['brand' => 'Bosch', 'state' => BuyerVoiceState::Done, 'found_id' => '9', 'found_title' => $name]);

        $this->publish(self::settings());
        $this->assertNotSame($before, $key());
        app()->call([new SettleBuyerVoiceJob($this->workspace->id), 'handle']);
        $this->assertSame($key(), BuyerVoiceLookup::query()->sole()->model_key);
    }

    /** @return array<string, mixed> */
    private static function settings(): array
    {
        return NameSettings::normalize([...NameSettings::defaults(), 'types' => array_map(static fn (array $type): array => [
            ...NameSettings::newWord($type[1]), 'id' => $type[0], 'also' => $type[2], 'category' => $type[3],
        ], self::TYPES)]);
    }

    /** @param array<string, mixed> $settings */
    private function publish(array $settings): void
    {
        $versions = ProcessVersions::of(NameSettings::class);
        $owner = $this->owner;
        $versions->activate($owner, $this->workspace, $versions->saveDraft($owner, $this->workspace, $settings)->id);
    }

    /** @param array<string, mixed> $values */
    private function product(array $values, string $model): int
    {
        $product = Product::query()->create($values);
        $binding = FieldBinding::query()->where('object_type', FieldObjectType::Product)->whereHas('fieldDefinition', static fn ($query) => $query->where('code', 'model'))->sole();
        app(GovernedDynamicFieldValueWriter::class)->set($this->workspace->id, FieldObjectType::Product, $product->id, $binding->id, $model);

        return $product->id;
    }

    /**
     * @param  list<array{?string, string}>  $offers
     * @param  array<string, mixed>  $values
     */
    private function lookup(string $key, array $offers, array $values = []): void
    {
        BuyerVoiceLookup::query()->create([
            'workspace_id' => $this->workspace->id, 'search_by' => BuyerVoiceSearch::Name, 'model_key' => $key, 'brand' => 'x', 'model' => 'x', 'country' => 'UA', 'state' => BuyerVoiceState::NotFound,
            'offers' => array_map(static fn (array $offer): array => ['id' => $offer[0], 'title' => $offer[1], 'reviews' => 5], $offers), ...$values,
        ]);
    }
}
