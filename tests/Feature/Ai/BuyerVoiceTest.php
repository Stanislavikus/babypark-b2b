<?php

namespace Tests\Feature\Ai;

use App\Enums\AiFailure;
use App\Enums\AiUsageOutcome;
use App\Enums\AttributeDataType;
use App\Enums\AttributeScope;
use App\Enums\BuyerVoiceDoubt;
use App\Enums\BuyerVoiceSearch;
use App\Enums\BuyerVoiceState;
use App\Enums\BuyerVoiceStatus;
use App\Enums\BuyerVoiceStep;
use App\Enums\FieldObjectType;
use App\Enums\LocalizedValueOrigin;
use App\Filament\Resources\ProductResource\Pages\EditProduct;
use App\Jobs\Ai\PrepareBuyerVoiceJob;
use App\Livewire\BuyerVoice\BuyerFaqPanel;
use App\Livewire\BuyerVoice\BuyerSummaryPanel;
use App\Models\AiConnection;
use App\Models\AiUsageEntry;
use App\Models\Brand;
use App\Models\BuyerVoiceDecision;
use App\Models\BuyerVoiceInsight;
use App\Models\BuyerVoiceLookup;
use App\Models\BuyerVoiceQuestions;
use App\Models\BuyerVoiceRecord;
use App\Models\FieldBinding;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Services\Ai\AiCallFailed;
use App\Services\Ai\AiGateway;
use App\Services\Ai\BuyerVoice\BuyerVoiceCollector;
use App\Services\Ai\BuyerVoice\BuyerVoiceDecisions;
use App\Services\Ai\BuyerVoice\BuyerVoicePlan;
use App\Services\Ai\BuyerVoice\BuyerVoiceReader;
use App\Services\Ai\BuyerVoice\BuyerVoiceReport;
use App\Services\Ai\BuyerVoice\BuyerVoiceTexts;
use App\Services\Ai\BuyerVoice\BuyerVoiceWork;
use App\Services\Ai\BuyerVoice\ContentScript;
use App\Services\Ai\BuyerVoice\ProductQuestions;
use App\Services\Ai\BuyerVoice\ReviewSettings;
use App\Services\Ai\BuyerVoice\ReviewSummary;
use App\Services\Ai\BuyerVoice\ReviewText;
use App\Services\Ai\BuyerVoice\ShoppingAnswer;
use App\Services\Ai\BuyerVoice\TitleMatch;
use App\Services\Ai\BuyerVoice\VoiceMarket;
use App\Services\Ai\BuyerVoice\VoiceModel;
use App\Services\Ai\DataCall;
use App\Services\Ai\DataEndpoint;
use App\Services\Ai\Names\NameProduct;
use App\Services\Ai\Names\NameSettings;
use App\Services\Fields\CreateFieldData;
use App\Services\Fields\FieldDefinitionMutationService;
use App\Services\Fields\GovernedDynamicFieldValueWriter;
use App\Support\Fields\FieldAssignmentLevel;
use App\Support\Workspace\WorkspacePermissions;
use Closure;
use Database\Seeders\FieldDefinitionSeeder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/** A shop of tools: the search for reviews knows nothing about one trade. */
final class BuyerVoiceTest extends AiTestCase
{
    private const SEARCH = 'api.dataforseo.com/v3/merchant/google/products/task_post';

    private const FOUND = 'api.dataforseo.com/v3/merchant/google/products/task_get/advanced/*';

    private const REVIEWS = 'api.dataforseo.com/v3/merchant/google/reviews/task_post';

    private const READ = 'api.dataforseo.com/v3/merchant/google/reviews/task_get/advanced/*';

    /** A valid barcode registered in Germany. */
    private const GERMAN = '4006381333931';

    private const NO_TEXT = ['uk' => '', 'en' => '', 'de' => ''];

    private const DRILL = ['title' => 'Дриль Makita DHP 486', 'gid' => 'g-2', 'reviews_count' => 7];

    /** @var array<string, mixed> what the model answers about the questions */
    private array $answers = [];

    /** @var array<int, array<string, mixed>> what the second look says about a question in another way, by its place */
    private array $checks = [];

    /** What a person does while the model is thinking about the questions. */
    private ?Closure $meanwhile = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->budget('10');
        AiConnection::query()->create(['driver' => 'dataforseo', 'label' => 'd', 'credentials' => ['login' => 'l', 'password' => 'p'], 'is_enabled' => true]);
        $this->workspace->update(['content_primary_locale' => 'uk', 'content_locales' => ['uk', 'en']]);
    }

    #[Test]
    public function reviews_are_collected_with_sources_and_nothing_missing_is_made_up(): void
    {
        $this->fakeServices();
        $this->assertSame([1, 1, 0], [$this->advance(), $this->advance(), $this->advance()], 'Found, then ordered, then read.');

        $lookup = $this->lookup();
        $this->assertSame([BuyerVoiceState::Done, 'g-2', 7, 'UA'], [$lookup->state, $lookup->found_id, $lookup->found_reviews, $lookup->country]);
        $records = $lookup->records()->orderBy('source_name')->get();
        $this->assertSame(['Bad battery, returned it.', 'Strong drill'], $records->pluck('text')->all(), 'A complaint is kept, an empty text and a repeat are not.');
        $this->assertSame(['1.00', null], $records->pluck('rating')->all(), 'A missing rating stays missing.');
        $this->assertStringNotContainsString('Ivan', $records->toJson(), 'Names of reviewers are not stored.');

        Http::assertSent(static fn (Request $request): bool => str_ends_with($request->url(), 'products/task_post')
            && $request[0]['keyword'] === 'Makita DHP 486' && $request[0]['location_code'] === 2804 && $request[0]['language_code'] === 'uk');
        Http::assertSent(static fn (Request $request): bool => str_ends_with($request->url(), 'reviews/task_post')
            && $request[0]['gid'] === 'g-2' && $request[0]['depth'] === 50);
        $this->assertSame(
            ['shopping_reviews' => '0.001500', 'shopping_search' => '0.001000'],
            AiUsageEntry::withoutWorkspaceScope()->orderBy('model_id')->pluck('cost_usd', 'model_id')->map(strval(...))->all(),
        );

        $sent = count(Http::recorded());
        $this->advance();
        $this->assertCount($sent, Http::recorded(), 'A model is paid for once.');
    }

    #[Test]
    public function the_search_goes_on_by_barcode_and_in_one_more_country_only_while_nothing_is_found(): void
    {
        $this->fakeServices([]);
        $model = VoiceModel::of('Makita', 'DHP 486', self::GERMAN);
        for ($run = 0; $run < 6; $run++) {
            $this->advance($model);
        }

        $this->assertSame(
            ['DE barcode', 'DE name', 'UA barcode', 'UA name'],
            $this->asked(),
        );
        $this->assertSame(['Makita DHP 486', self::GERMAN, 'Makita DHP 486', self::GERMAN], $this->sentWords());
    }

    #[Test]
    public function without_a_hint_no_other_country_is_paid_for(): void
    {
        $this->fakeServices([]);
        $this->assertSame([1, 0], [$this->advance(), $this->advance()]);
        $this->assertSame(['UA name'], $this->asked());
    }

    #[Test]
    public function the_second_country_is_where_the_brand_was_found_before(): void
    {
        $this->fakeServices([]);
        BuyerVoiceLookup::query()->create(['search_by' => BuyerVoiceSearch::Name, 'model_key' => 'makita|other', 'brand' => 'Makita', 'model' => 'Other', 'country' => 'PL', 'state' => BuyerVoiceState::Done, 'found_id' => 'g-0']);
        $model = VoiceModel::of('Makita', 'DHP 486', self::GERMAN);
        for ($run = 0; $run < 6; $run++) {
            $this->advance($model);
        }

        $this->assertSame(['PL barcode', 'PL name', 'UA barcode', 'UA name'], $this->asked('makita|dhp 486'));
    }

    #[Test]
    public function reviews_of_a_product_paid_for_under_another_model_are_not_ordered_again(): void
    {
        $this->fakeServices();
        $this->advance();
        $this->advance();
        $this->advance();
        $same = VoiceModel::of('Makita', 'DHP 486', null, 'Дриль Makita DHP 486')->with([], null, ['дриль']);
        Http::swap(new Factory);
        $this->fakeServices();

        $this->advance($same);
        $this->assertSame(0, $this->advance($same));

        Http::assertNotSent(static fn (Request $request): bool => str_ends_with($request->url(), 'reviews/task_post'));
        $this->assertCount(2, $this->collector()->reviews($this->workspace, $same->key));
    }

    #[Test]
    public function reviews_already_ordered_under_another_model_are_waited_for(): void
    {
        $this->fakeServices();
        $this->advance();
        $this->advance();
        $same = VoiceModel::of('Makita', 'DHP 486', null, 'Дриль Makita DHP 486')->with([], null, ['дриль']);
        $this->advance($same);
        $this->assertSame(1, $this->advance($same));
        $orders = static fn (): int => Http::recorded(static fn (Request $request): bool => str_ends_with($request->url(), 'reviews/task_post'))->count();
        $this->assertSame(1, $orders());

        $this->advance();
        $this->assertSame(0, $this->advance($same));
        $this->assertSame(1, $orders());
        $this->assertCount(2, $this->collector()->reviews($this->workspace, $same->key));
    }

    #[Test]
    public function an_accessory_is_searched_by_its_barcode_only(): void
    {
        $cover = VoiceModel::of('Makita', 'DHP 486', self::GERMAN, 'Чохол для Makita DHP 486');
        $drill = VoiceModel::of('Makita', 'DHP 486', self::GERMAN, 'Дриль Makita DHP 486');
        $this->assertNotSame($drill->key, $cover->key);
        $this->fakeServices([]);
        $this->advance($cover);
        $this->assertSame([self::GERMAN], $this->sentWords());

        $this->assertFalse($drill->isOfBrand('Bezug für Makita DHP 486'));
        $this->assertTrue($cover->isOfBrand('Bezug für Makita DHP 486'));
        foreach ([
            'Runner (2026 model)' => true, 'adapters for Runner and Runner 2' => true, 'Runner: 1.8' => true, 'Runner – 2,3 (good)' => true,
            'Runner 2 adapters' => false, 'RunnerPro' => false, 'Runner+' => false, 'Forerunner' => false,
            'Runner G2' => false, 'Runner Gen 2' => false, 'Runner (2nd generation)' => false, 'Runner, 2nd gen: 1.8' => false, 'Runner Mk II' => false,
        ] as $text => $named) {
            $this->assertSame($named, VoiceModel::namesExactly($text, 'Runner'), $text);
        }
        $this->assertTrue(VoiceModel::namesExactly('T14 G2: 1.8', 'T14 G2'));
        $this->assertTrue(VoiceModel::namesExactly('Truck 1:18, 2 parts', 'Truck 1:18'));
        $this->assertFalse(VoiceModel::namesExactly('anything', ''));
        $this->assertFalse(VoiceModel::namesExactly('Bag for Runner Carbon', 'Runner', ['carbon']));
        $this->assertTrue(VoiceModel::namesExactly('Bag for Runner black', 'Runner', ['carbon']));
        $this->assertSame(['carbon', 'kid', null, null], [
            VoiceModel::wordBehind('Acme Runner Carbon, black', 'Runner'), VoiceModel::wordBehind('T14 Kid', 'T14'),
            VoiceModel::wordBehind('Runner 2026', 'Runner'), VoiceModel::wordBehind('Acme Runner', 'Runner'),
        ]);
        $this->assertTrue($drill->isOfBrand('Makita Akku-Schlagbohrschrauber'));
    }

    #[Test]
    public function only_a_worldwide_barcode_is_used(): void
    {
        $this->assertSame(self::GERMAN, VoiceMarket::barcode('4006381-333931'));
        $this->assertSame('DE', VoiceMarket::ofBarcode(self::GERMAN));
        $this->assertNull(VoiceMarket::barcode('4006381333932'), 'Mistyped.');
        $this->assertNull(VoiceMarket::barcode('2000000000008'), 'Given out inside a shop.');
        $this->assertNull(VoiceMarket::barcode('ART-486'));
    }

    #[Test]
    public function a_request_without_an_answer_stays_counted_and_is_not_repeated(): void
    {
        Http::fake([self::SEARCH => static fn () => throw new ConnectionException('timeout')]);
        try {
            $this->advance();
            $this->fail('The failure must be reported.');
        } catch (AiCallFailed) {
        }

        $entry = AiUsageEntry::withoutWorkspaceScope()->sole();
        $this->assertSame([AiUsageOutcome::Timeout, '0.001000'], [$entry->outcome, (string) $entry->cost_usd]);
        $this->assertSame(BuyerVoiceState::Failed, $this->lookup()->state);
    }

    #[Test]
    public function reviews_ordered_by_another_run_are_not_paid_for_twice(): void
    {
        $this->fakeServices();
        $this->advance();
        // The other run takes the lookup while this one is still reading the found product.
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake([self::FOUND => function () {
            BuyerVoiceLookup::withoutWorkspaceScope()->update(['state' => BuyerVoiceState::Reading, 'task_id' => 'other']);

            return Http::response(self::ready([self::DRILL]));
        }]);
        $this->advance();

        $this->assertSame([BuyerVoiceState::Reading, 'other'], [$this->lookup()->state, $this->lookup()->task_id]);
        Http::assertSentCount(1);
    }

    #[Test]
    public function work_refused_by_the_limit_can_go_on_later(): void
    {
        $this->fakeServices();
        $this->budget('0.0005');
        $this->assertRefused();
        Http::assertNothingSent();
        $this->assertSame(0, BuyerVoiceLookup::withoutWorkspaceScope()->count());

        $this->budget('0.002');
        $this->advance();
        $this->assertRefused();
        $this->assertSame(BuyerVoiceState::Searching, $this->lookup()->state);

        $this->budget('1');
        $this->advance();
        $this->assertSame(BuyerVoiceState::Reading, $this->lookup()->state);
    }

    #[Test]
    public function another_model_is_not_taken_for_ours(): void
    {
        $this->fakeServices([['type' => 'google_shopping_serp', 'title' => 'Makita DHP 487', 'gid' => 'g-9', 'reviews_count' => 900]]);
        $this->advance();
        $this->assertSame(0, $this->advance());

        $this->assertSame(BuyerVoiceState::NotFound, $this->lookup()->state);
        $this->assertSame(0, BuyerVoiceRecord::withoutWorkspaceScope()->count());
    }

    #[Test]
    #[DataProvider('neighbours')]
    public function a_title_is_ours_only_when_every_word_is_explained(string $brand, string $model, string $title, ?bool $expected, ?string $name = null): void
    {
        $this->assertSame($expected, self::titles_of_a_shop()->of(VoiceModel::of($brand, $model, null, $name, ['8885020503784', 'AZ-17'], ['Синій']), $title));
    }

    /** @return iterable<string, array{0: string, 1: string, 2: string, 3: bool|null, 4?: string|null}> */
    public static function neighbours(): iterable
    {
        yield 'the same' => ['Anex', 'Air-Z', 'Anex AirZ', true];
        yield 'our type and model' => ['Anex', 'Air-Z', 'Коляска Anex Air-Z', true, 'Коляска Anex Air-Z'];
        yield 'a title that does not say what it is' => ['Anex', 'Air-Z', 'Anex Air-Z', null, 'Коляска Anex Air-Z'];
        yield 'the model is not our accessory, with «for» or without' => ['Anex', 'Air-Z', 'Anex Air-Z', null, 'Дощовик Anex Air-Z'];
        yield 'an accessory named by its type' => ['Anex', 'Air-Z', 'Дощовик Anex Air-Z', true, 'Дощовик Anex Air-Z'];
        yield 'an accessory nobody has put into the dictionary' => ['Bosch', 'GSR 12V-15', 'Bosch GSR 12V-15', null, 'Кейс Bosch GSR 12V-15'];
        yield 'a colour' => ['Anex', 'Air-Z', 'Anex Air-Z Black', true];
        yield 'our own numbers' => ['Anex', 'Air-Z', 'Anex Air-Z AZ-17 (8885020503784)', true];
        yield 'one piece' => ['Medivon', 'Gun Tytan Pro', 'Medivon Gun Tytan Pro 1 кс', true];

        foreach (['Plus', '+', 'Adventure', '(Adventure)', '- Adventure', 'Престиж', 'Преміум Плюс', '/ Air-Z Plus', '2.0', 'Black 2025', 'чорна Plus', 'Black Plus', '– Plus Black', '«Plus»', '*Plus*', '«Air-Z Plus»', 'G2',
            '3 in 1', '- дощовик', '– дощовик', 'Rain Cover', '(2328524)', 'AZ-18'] as $addition) {
            yield 'an addition nobody explained: '.$addition => ['Anex', 'Air-Z', 'Anex Air-Z '.$addition, in_array($addition, ['G2', 'Black 2025'], true) ? false : null, 'Коляска Anex Air-Z'];
        }
        foreach (['Дощовик Anex Air-Z', 'Rain Cover Anex Air-Z', 'Pro Anex Air-Z', 'Anex Pro Air-Z', 'Коляска Anex Air-Z з дощовиком'] as $title) {
            yield 'in front of it: '.$title => ['Anex', 'Air-Z', $title, $title === 'Pro Anex Air-Z' ? false : null, 'Коляска Anex Air-Z'];
        }
        yield 'a kind of goods the dictionary does not know' => ['Makita', 'DHP 486', 'Акумуляторний дриль Makita DHP 486', true, 'Акумуляторний дриль Makita DHP 486'];
        yield 'and a title that does not name it' => ['Makita', 'DHP 486', 'Makita DHP 486', null, 'Акумуляторний дриль Makita DHP 486'];
        yield 'another kind of goods' => ['Makita', 'DHP 486', 'Чохол Makita DHP 486', null, 'Дриль Makita DHP 486'];
        yield 'goods for our model' => ['Anex', 'Air-Z', 'Сумка для Anex Air-Z', false, 'Коляска Anex Air-Z'];
        yield 'our accessory is not the model' => ['Anex', 'Air-Z', 'Anex Air-Z', null, 'Дощовик для Anex Air-Z'];
        yield 'our accessory' => ['Anex', 'Air-Z', 'Дощовик для Anex Air-Z', true, 'Дощовик для Anex Air-Z'];

        yield 'our own name has the word' => ['Anex', 'Air-Z', 'Коляска Anex Air-Z Adventure', true, 'Коляска Anex Air-Z Adventure'];
        yield 'our own name says more' => ['Anex', 'Air-Z', 'Anex Air-Z', null, 'Коляска Anex Air-Z Plus'];
        yield 'and says it all' => ['Anex', 'Air-Z', 'Anex Air-Z Plus Adventure', null, 'Коляска Anex Air-Z Plus'];
        yield 'every word of a version' => ['Apple', 'iPhone 15', 'Apple iPhone 15 Pro Max', null, 'Apple iPhone 15 Pro'];
        yield 'a part of a version' => ['Apple', 'iPhone 15', 'Apple iPhone 15 Pro', null, 'Apple iPhone 15 Pro Max'];
        yield 'the whole version' => ['Apple', 'iPhone 15', 'Apple iPhone 15 Pro Max', true, 'Apple iPhone 15 Pro Max'];
        yield 'the version in the field' => ['Apple', 'iPhone 15 Pro Max', 'Apple iPhone 15 Pro Max', true, 'Apple iPhone 15 Pro Max'];
        yield 'another memory' => ['Samsung', 'Galaxy S24', 'Samsung Galaxy S24 256GB', null, 'Samsung Galaxy S24 128GB'];
        yield 'a shorter model' => ['Anex', 'Air-Z Plus', 'Anex Air-Z', null];
        yield 'a laptop of the next year' => ['Lenovo', 'ThinkPad T14', 'Lenovo ThinkPad T14 G2 Core i7-1165G7', false];
        yield 'a longer number' => ['Overmax', 'Camspot 4', 'Overmax Camspot 4.7', null];
        yield 'a next number' => ['Medivon', 'Travel', 'Medivon Travel 3', null];
        yield 'a tool with a letter' => ['Makita', 'DHP486', 'Makita DHP486Z', null];
        yield 'a set of a tool' => ['Bosch', 'GSR 12V-15', 'Bosch GSR 12V-15 FC', null];
        yield 'the tool itself' => ['Bosch', 'GSR 12V-15', 'Bosch GSR 12V-15', true];
        yield 'words of an advertisement' => ['Overmax', 'Multipic 5.2', 'Overmax Multipic 5.2 купити. Акції та знижки!', null];
        yield 'another brand' => ['Anex', 'Air-Z', 'Cybex Air-Z', false];
    }

    #[Test]
    public function different_goods_with_one_short_model_are_never_joined_in_any_order(): void
    {
        $match = self::titles_of_a_shop();
        $key = static fn (string $name, string $model = 'Air-Z', array $colors = []): string => $match->model(new NameProduct('1', $name, 'Anex', $model, $colors), 'Anex', $model, null)->key;

        $this->assertNotSame($key('Anex Air-Z'), $key('Anex Air-Z Plus'));
        $this->assertSame($key('Anex Air-Z Plus', 'Air-Z Plus'), $key('Anex Air-Z Plus'), 'A short field says no less than the name.');
        $this->assertNotSame($key('Коляска Anex Air-Z'), $key('Дощовик Anex Air-Z'));
        $this->assertSame($key('Anex Air-Z'), $key('Anex Air-Z Black', colors: ['Чорний']));
        $this->assertNotSame($key('Anex Air-Z'), $key('Anex Air-Z Black'), 'Nothing in the data says that it comes in colours: a whisky does not.');
        $this->assertSame($key('Коляска Anex Air-Z, чорна', colors: ['Чорний']), $key('Коляска Anex Air-Z, колір Elvie'));
        $this->assertSame($key('Anex Air-Z'), $key('Anex Air-Z Elvie', colors: ['Elvie']), 'A colour of the card is a colour.');

        $products = array_map(fn (string $name): Product => $this->card($name), ['Коляска Makita DHP 486', 'Коляска Makita DHP 486 Plus', 'Коляска Makita DHP 486 Black']);
        $this->paint($products[2], 'black');
        $ids = array_map(static fn (Product $product): int => $product->id, $products);
        foreach ([$ids, array_reverse($ids)] as $order) {
            ['models' => $models, 'products' => $keys] = $this->collector()->models($this->workspace, 50, $order);
            $this->assertCount(2, $models);
            $this->assertSame($keys[$ids[0]], $keys[$ids[2]]);
            $this->assertNotSame($keys[$ids[0]], $keys[$ids[1]]);
        }
    }

    #[Test]
    public function a_model_shared_by_goods_of_two_types_is_bought_only_when_the_title_names_ours(): void
    {
        $match = self::titles_of_a_shop();
        $model = VoiceModel::of('Anex', 'Air-Z', null, 'Коляска Anex Air-Z');

        $this->assertNull($match->of($model, 'Anex Air-Z', needsType: true));
        $this->assertTrue($match->of($model, 'Коляска Anex Air-Z', needsType: true));

        // Our card is a rain cover, and the answer shows that the model itself is a stroller.
        $cover = VoiceModel::of('Anex', 'Air-Z', null, 'Дощовик Anex Air-Z');
        $answer = self::ready([['title' => 'Anex Air-Z', 'gid' => 'g-1', 'reviews_count' => 9], ['title' => 'Коляска Anex Air-Z', 'gid' => 'g-2', 'reviews_count' => 90]]);
        $this->assertFalse(ShoppingAnswer::choose(ShoppingAnswer::offers($answer), $cover, BuyerVoiceSearch::Name, $match)['is_sure']);
        $this->assertSame('g-2', ShoppingAnswer::choose(ShoppingAnswer::offers($answer), $model, BuyerVoiceSearch::Name, $match)['id']);
    }

    #[Test]
    public function other_goods_of_our_shop_with_the_same_model_stop_the_order(): void
    {
        $this->fakeServices([['title' => 'Makita DHP 486', 'gid' => 'g-1', 'reviews_count' => 900]]);
        $products = [$this->card('Дриль Makita DHP 486'), $this->card('Чохол Makita DHP 486')];
        $this->work($products);

        $this->assertSame(0, BuyerVoiceLookup::withoutWorkspaceScope()->whereNotNull('found_id')->count());
        Http::assertNotSent(static fn (Request $request): bool => str_ends_with($request->url(), 'reviews/task_post'));
    }

    /** Dictionary of a shop that knows two types of goods. */
    private static function titles_of_a_shop(): TitleMatch
    {
        $type = static fn (string $id, string $word): array => ['id' => $id, 'words' => array_fill_keys(NameSettings::languages(), $word), 'also' => ''];

        return new TitleMatch([...NameSettings::defaults(), 'types' => [$type('stroller', 'коляска'), $type('cover', 'дощовик')]]);
    }

    #[Test]
    #[DataProvider('searches')]
    public function the_proven_model_wins_over_a_neighbour_with_more_reviews(BuyerVoiceSearch $by): void
    {
        $match = new TitleMatch(NameSettings::defaults());
        $answer = static fn (string ...$titles): array => self::ready(array_map(static fn (string $title, int $place): array => ['title' => $title, 'gid' => 'g-'.$place, 'reviews_count' => 10 ** ($place + 1)], $titles, array_keys($titles)));
        $short = VoiceModel::of('Anex', 'Air-Z', colors: ['Синій']);
        $long = VoiceModel::of('Anex', 'Air-Z Plus');

        $this->assertSame('Anex Air-Z', ShoppingAnswer::choose(ShoppingAnswer::offers($answer('Anex Air-Z', 'Anex Air-Z Plus')), $short, $by, $match)['title']);
        $this->assertSame('Anex Air-Z Plus', ShoppingAnswer::choose(ShoppingAnswer::offers($answer('Anex Air-Z Plus', 'Anex Air-Z')), $long, $by, $match)['title']);
        $this->assertSame('Anex Air-Z Black', ShoppingAnswer::choose(ShoppingAnswer::offers($answer('Anex Air-Z', 'Anex Air-Z Black', 'Anex Air-Z Plus')), $short, $by, $match)['title'], 'Among colours of our model the most reviews win.');
        foreach ([['Anex Air-Z Plus'], ['Anex Air-Z Adventure', 'Bosch X1 Adventure'], ['Anex Air-Z Rain Cover', 'Cybex Rain Cover'], ['Anex Air-Z (Adventure)']] as $doubtful) {
            $this->assertFalse(ShoppingAnswer::choose(ShoppingAnswer::offers($answer(...$doubtful)), $short, $by, $match)['is_sure'], $doubtful[0]);
            $this->assertSame('Anex Air-Z', ShoppingAnswer::choose(ShoppingAnswer::offers($answer('Anex Air-Z', ...$doubtful)), $short, $by, $match)['title'], 'Whatever else the answer holds.');
        }
    }

    /** @return list<array{BuyerVoiceSearch}> */
    public static function searches(): array
    {
        return [[BuyerVoiceSearch::Name], [BuyerVoiceSearch::Barcode]];
    }

    #[Test]
    public function reviews_of_a_model_that_is_not_proven_are_not_ordered_and_its_title_is_shown(): void
    {
        $this->fakeServices([['title' => 'Makita DHP 486 Pro', 'gid' => 'g-9', 'reviews_count' => 900]]);
        $product = $this->drill('T-1');
        $this->work([$product]);

        $this->assertSame([BuyerVoiceState::NotFound, null], [$this->lookup()->state, $this->lookup()->found_id]);
        Http::assertNotSent(static fn (Request $request): bool => str_ends_with($request->url(), 'reviews/task_post'));
        $this->assertSame('similar', BuyerVoiceReport::of($this->workspace, $product->id)->emptyReason());
        $this->actingAs($this->staff([WorkspacePermissions::MANAGE_PRODUCTS]));
        Livewire::test(BuyerSummaryPanel::class, ['productId' => $product->id])->assertSee('Makita DHP 486 Pro');
    }

    #[Test]
    public function what_is_shown_as_free_asks_no_model_and_old_answers_have_a_price(): void
    {
        $product = $this->drill('T-1');
        $this->aiModel();
        $this->fakeWork(['ignored' => [], 'themes' => [self::theme(true, [1, 2, 3], 'Потужний', 'Який момент?')]], ['items' => [self::item('Який момент?', [], 'Момент')]]);
        $this->work([$product]);
        $cost = fn (): string => BuyerVoicePlan::of($this->workspace, [$product->id])->costOfCollected;
        $this->assertSame(0.0, (float) $cost());

        $row = static fn (): BuyerVoiceQuestions => BuyerVoiceQuestions::withoutWorkspaceScope()->sole();
        $row()->update(['facts_hash' => 'before PR 405']);
        $this->assertGreaterThan(0, (float) $cost(), 'The price follows the same rule as the work.');
        $row()->update(['facts_hash' => null]);
        $this->assertGreaterThan(0, (float) $cost());

        // Agreed as free, and only then something has changed.
        $calls = $this->modelCalls();
        $sent = count(Http::recorded());
        foreach ([BuyerVoiceStep::Free, BuyerVoiceStep::Collect] as $step) {
            Queue::fake();
            app(BuyerVoiceWork::class)->start($this->workspace, [$product->id], step: $step);
            Queue::pushed(PrepareBuyerVoiceJob::class)->sole()->handle(app(BuyerVoiceWork::class));
            $this->assertFalse($row()->is_waiting);
        }
        $this->assertSame([$calls, $sent], [$this->modelCalls(), count(Http::recorded())]);

        // Changed in the middle of the work itself, after everything has been looked at.
        $this->work([$product]);
        $this->assertSame(0.0, (float) $cost());
        [$calls, $items] = [$this->modelCalls(), $row()->items];
        $isAsked = false;
        BuyerVoiceQuestions::retrieved(static function (BuyerVoiceQuestions $read) use (&$isAsked): void {
            $own = [['key' => 'q-1', 'question' => ['uk' => 'Яка вага?', 'en' => 'What weight?'], 'answer' => []]];
            if (! $isAsked) {
                $isAsked = true;
                BuyerVoiceQuestions::withoutEvents(static fn () => BuyerVoiceQuestions::withoutWorkspaceScope()->whereKey($read->id)->sole()->update(['edits' => ['own' => $own]]));
            }
            $read->edits = ['own' => $own];
        });
        app(BuyerVoiceWork::class)->advance($this->workspace, [$product->id], BuyerVoiceStep::Free);
        $this->assertTrue($isAsked);
        $this->assertSame($calls, $this->modelCalls(), 'Free stays free.');
        $this->assertEquals([$items, false, null], [$row()->items, $row()->is_waiting, $row()->failure]);
        $this->assertGreaterThan(0, (float) $cost(), 'The question waits for a new confirmation with its price.');
        BuyerVoiceQuestions::flushEventListeners();

        $this->work([$product]);
        $this->assertGreaterThan($calls, $this->modelCalls());
        $this->assertSame(0.0, (float) $cost());

        $this->workspace->update(['content_locales' => ['uk', 'en', 'de']]);
        $this->assertGreaterThan(0, (float) $cost(), 'A new language has a price.');
        $this->workspace->update(['content_locales' => ['uk', 'en']]);
        BuyerVoiceInsight::withoutWorkspaceScope()->sole()->update(['failure' => AiFailure::Overloaded]);
        $this->assertGreaterThan(0, (float) $cost(), 'So has a repeat of what has failed.');
    }

    #[Test]
    #[DataProvider('changesWhileWaiting')]
    public function nothing_is_paid_for_beyond_what_was_agreed(string $change): void
    {
        $products = [$this->card('Дриль Makita DHP 486'), $this->card('Дриль Makita DHP 486')];
        $this->aiModel();
        $this->fakeWork(['ignored' => [], 'themes' => [self::theme(true, [1, 2, 3], 'Потужний', 'Який момент?')]], ['items' => [self::item('Який момент?', [], 'Момент')]]);
        $this->work([$products[0]]);
        [$calls, $searches] = [$this->modelCalls(), count($this->sentWords())];

        // Agreed: only the answers of the second product, for its model has been collected and analysed.
        Queue::fake();
        app(BuyerVoiceWork::class)->start($this->workspace, array_column($products, 'id'));
        $job = Queue::pushed(PrepareBuyerVoiceJob::class)->sole();
        match ($change) {
            'nothing' => null,
            'another model' => $products[1]->update(['name' => 'Дриль Makita DHP 999 XL']),
            'another question' => BuyerVoiceQuestions::withoutWorkspaceScope()->where('product_id', $products[0]->id)->sole()
                ->update(['edits' => ['own' => [['key' => 'q-1', 'question' => ['uk' => 'Яка вага?', 'en' => 'What weight?'], 'answer' => []]]]]),
            'analysis is gone' => BuyerVoiceInsight::withoutWorkspaceScope()->delete(),
        };
        // As the queue does it: written down and read again.
        unserialize(serialize($job))->handle(app(BuyerVoiceWork::class));

        $this->assertSame($searches, count($this->sentWords()), 'No other search.');
        // An answer is one request for the questions and one for their check.
        $this->assertSame($calls + (in_array($change, ['nothing', 'another question'], true) ? 2 : 0), $this->modelCalls());
        $rows = BuyerVoiceQuestions::withoutWorkspaceScope()->orderBy('product_id')->get();
        $changed = AiFailure::ChangedSince;
        $this->assertSame(match ($change) {
            'nothing' => [null, null],
            'another model' => [null, $changed],
            'another question' => [$changed, null],
            'analysis is gone' => [$changed, $changed],
        }, $rows->pluck('failure')->all());
        $this->assertSame([false, false], $rows->pluck('is_waiting')->all());
    }

    /** @return iterable<string, array{string}> */
    public static function changesWhileWaiting(): iterable
    {
        foreach (['nothing', 'another model', 'another question', 'analysis is gone'] as $change) {
            yield $change => [$change];
        }
    }

    #[Test]
    public function only_the_analysis_never_searches(): void
    {
        $product = $this->drill('T-1');
        $this->fakeServices();
        Queue::fake();
        app(BuyerVoiceWork::class)->start($this->workspace, [$product->id], step: BuyerVoiceStep::Analyse);
        Queue::pushed(PrepareBuyerVoiceJob::class)->sole()->handle(app(BuyerVoiceWork::class));

        Http::assertNothingSent();
        $this->assertFalse(BuyerVoiceQuestions::withoutWorkspaceScope()->sole()->is_waiting);
    }

    #[Test]
    public function another_workspace_shares_neither_the_search_nor_the_reviews(): void
    {
        $this->fakeServices();
        $this->advance();
        $this->advance();
        $this->advance();
        $other = $this->otherWorkspace();

        $this->assertCount(0, $this->collector()->lookups($other));
        $this->assertCount(0, $this->collector()->reviews($other, self::model()->key));
        $this->assertCount(2, $this->collector()->reviews($this->workspace, self::model()->key));
    }

    #[Test]
    public function the_command_pays_for_nothing_without_a_confirmation(): void
    {
        Http::fake();
        $this->drill('T-1');
        $this->drill('T-2');

        $this->artisan('buyer-voice:collect')->expectsOutputToContain('Models: 1. Without a brand or a model: 0.')->expectsOutputToContain('Nothing was sent')->assertSuccessful();
        Http::assertNothingSent();
        $this->assertSame(0, BuyerVoiceQuestions::withoutWorkspaceScope()->count());
    }

    #[Test]
    public function reviews_become_themes_and_answers_that_are_checked(): void
    {
        $product = $this->drill('T-1', color: 'blue');
        $this->aiModel();
        $this->fakeWork([
            'ignored' => [12, 99],
            'themes' => [
                self::theme(true, [1, 2, 3, 12, 50], 'Потужний', 'Який крутний момент?'),
                self::theme(false, [4], 'Слабка батарея', 'Скільки тримає батарея?'),
                self::theme(true, [77], 'Вигадане', ''),
                ['evidence' => [['review' => 5, 'quote' => 'These words are not there']]] + self::theme(true, [], 'Приписане', ''),
            ],
        ], ['items' => [
            self::item('Яка вага?', ['no_such_field']),
            self::item('Скільки тримає батарея?', [], 'Час роботи'),
            self::item('Яка назва?', []),
        ]]);

        $this->work([$product]);

        $insight = BuyerVoiceInsight::withoutWorkspaceScope()->sole();
        $this->assertSame([11, 2, false], [$insight->reviews, $insight->shops, $insight->doubt !== null], 'A review about something else is not counted.');
        $this->assertSame([[0, 1, 2], [3]], array_column($insight->themes, 'reviews'), 'Numbers of reviews that do not exist are dropped, a theme without reviews too.');
        $summary = $this->summary();
        $this->assertTrue($summary->isReady());
        $this->assertSame(['Потужний'], array_column(array_column($summary->having(BuyerVoiceStatus::Shown), 'texts'), 'uk'));

        $questions = BuyerVoiceQuestions::withoutWorkspaceScope()->sole();
        $this->assertFalse($questions->is_waiting);
        $this->assertNull($questions->failure);
        $this->assertSame([], $this->questions($product)->having(BuyerVoiceStatus::Shown), 'An answer without a real characteristic is not kept.');
        $this->assertSame(['', 'Час роботи', ''], array_column($this->questions($product)->having(BuyerVoiceStatus::Missing), 'missing'));
    }

    #[Test]
    public function an_answer_shows_the_value_of_the_card_and_nothing_of_the_model(): void
    {
        $this->seed(FieldDefinitionSeeder::class);
        $product = $this->drill('T-1');
        foreach (['c_weight' => ['Вага', AttributeDataType::Decimal], 'c_length' => ['Довжина, см', AttributeDataType::Decimal], 'c_speeds' => ['Швидкостей', AttributeDataType::Number], 'c_wifi' => ['Wi-Fi', AttributeDataType::Boolean]] as $code => [$label, $type]) {
            app(FieldDefinitionMutationService::class)->create($this->owner, $this->workspace, new CreateFieldData(
                AttributeScope::WorkspaceCustom, $code, ['uk' => $label, 'en' => 'en '.$label], $type, FieldAssignmentLevel::Product, 'characteristics', null, true,
            ));
        }
        $values = ['material' => 'Сталь 3,50 мм', 'c_weight' => '1.5', 'c_length' => '20.5', 'c_speeds' => '2', 'c_wifi' => false];
        foreach ($values as $code => $value) {
            $this->fill($product, $code, $value);
        }
        $this->aiModel();
        $this->fakeWork(['ignored' => [], 'themes' => [self::theme(true, [1], 'Міцний', 'З чого корпус?')]], ['items' => [
            // Whatever a model writes, there is no place for its own value.
            ['answer' => ['uk' => 'Вага 1500 кг, Wi-Fi є.', 'en' => '']] + self::item('З чого корпус?', ['material']),
            self::item('Чи є Wi-Fi?', ['c_wifi']),
            self::item('Яка довжина і скільки швидкостей?', ['c_length', 'c_speeds']),
            self::item('Скільки важить?', ['c_weight']),
            ['is_measure' => true] + self::item('Яка швидкість?', ['c_speeds']),
        ]]);
        $this->work([$product]);

        $questions = $this->questions($product);
        $answers = array_column($questions->having(BuyerVoiceStatus::Shown), 'answer');
        $this->assertSame(['Матеріал: Сталь 3,50 мм.', 'Wi-Fi: ні.', 'Довжина, см: 20,5. Швидкостей: 2.'], array_column($answers, 'uk'));
        $this->assertSame(['en Wi-Fi: no.', 'en Довжина, см: 20.5. en Швидкостей: 2.'], array_column($answers, 'en'), 'A text without a translation is not passed off as translated.');
        $this->assertSame(
            [__('buyer_voice.no_unit', ['field' => 'Вага']), __('buyer_voice.no_unit', ['field' => 'Швидкостей'])],
            array_column($questions->having(BuyerVoiceStatus::Missing), 'missing'),
            'A measure without a unit is not an answer.',
        );

        $this->fill($product, 'material', 'Сталь');
        $this->assertSame('Матеріал: Сталь.', $this->questions($product)->having(BuyerVoiceStatus::Shown)[0]['answer']['uk']);
        $this->work([$product]);
        $this->assertSame(5, $this->modelCalls(), 'A changed characteristic changes the answer without a model.');
    }

    #[Test]
    public function a_unit_in_the_name_of_a_characteristic_is_enough_for_an_answer(): void
    {
        $this->seed(FieldDefinitionSeeder::class);
        $product = $this->drill('T-1');
        foreach (['c_weight' => 'Вага, кг', 'c_length' => 'Довжина, см', 'c_net' => 'Швидкість (макс)', 'c_age' => 'Вік, міс'] as $code => $label) {
            app(FieldDefinitionMutationService::class)->create($this->owner, $this->workspace, new CreateFieldData(
                AttributeScope::WorkspaceCustom, $code, ['uk' => $label, 'en' => 'en '.$label], AttributeDataType::Decimal, FieldAssignmentLevel::Product, 'characteristics', null, true,
            ));
            $this->fill($product, $code, '7');
        }
        $this->aiModel();
        $this->fakeWork(['ignored' => [], 'themes' => [self::theme(true, [1], 'Легкий', 'Скільки важить?')]], ['items' => [
            // The model says that there is no unit, although the name of the characteristic has it.
            ['is_measure' => true, 'sentence' => ['uk' => 'Дриль важить {c_weight} кг.', 'en' => 'The drill weighs {c_weight} kg.']] + self::item('Скільки важить?', ['c_weight']),
            ['is_measure' => true, 'sentence' => ['uk' => 'Довжина дриля {c_length}.', 'en' => 'The drill is {c_length} long.']] + self::item('Яка довжина?', ['c_length']),
            ['is_measure' => true, 'sentence' => ['uk' => 'Не швидше {c_net}.', 'en' => 'Up to {c_net}.']] + self::item('Яка найбільша швидкість?', ['c_net']),
            ['is_measure' => true, 'sentence' => ['uk' => 'Від {c_age} місяців.', 'en' => 'From {c_age} months.']] + self::item('З якого віку?', ['c_age']),
        ]]);
        $this->work([$product]);

        $questions = $this->questions($product);
        $answers = array_column($questions->having(BuyerVoiceStatus::Shown), 'answer');
        $this->assertSame(['Дриль важить 7 кг.', 'Довжина, см: 7.', 'Від 7 місяців.'], array_column($answers, 'uk'), 'A sentence without the unit gives way to the name of the characteristic, which has it.');
        $this->assertSame(['The drill weighs 7 kg.', 'en Довжина, см: 7.', 'From 7 months.'], array_column($answers, 'en'), '«Long» after a number is no unit.');
        $this->assertSame([__('buyer_voice.no_unit', ['field' => 'Швидкість (макс)'])], array_column($questions->having(BuyerVoiceStatus::Missing), 'missing'), 'Not every word in brackets is a unit.');
    }

    #[Test]
    public function a_characteristic_about_the_same_thing_is_not_an_answer(): void
    {
        $product = $this->drill('T-1');
        (new FieldDefinitionSeeder)->run();
        $this->fill($product, 'material', 'Сталь');
        $this->aiModel();
        $this->fakeWork(['ignored' => [], 'themes' => [self::theme(true, [1], 'Міцний', 'Чи міцний корпус?'), self::theme(true, [2], 'Для металу', 'Чи свердлить метал?'), self::theme(true, [3], 'Сталь', 'З чого корпус?')]], ['items' => [
            self::item('Чи міцний корпус?', ['material']),
            ['numbers' => [2]] + self::item('Чи свердлить метал?', ['material']),
            ['numbers' => [3]] + self::item('З чого корпус?', ['material']),
            ['numbers' => [3]] + self::item('Чи не іржавіє корпус?', ['material']),
        ]]);
        // The second look disagrees with the first one, and has nothing to say about the last question.
        $this->checks = [
            ['source' => 'experience', 'settles' => false, 'missing' => ''],
            ['source' => 'maker', 'settles' => false, 'missing' => 'Призначення'],
            [],
            ['number' => 99],
        ];
        $this->work([$product]);

        $questions = $this->questions($product);
        $this->assertSame(['З чого корпус?'], array_map(static fn (array $item): string => $item['question']['uk'], $questions->having(BuyerVoiceStatus::Shown)));
        $this->app->setLocale('uk');
        $this->assertSame(
            ['Про це замало згадок у відгуках: 0.', 'Потрібне підтвердження виробника: Призначення.', 'Напишіть відповідь самі: характеристики для неї немає.'],
            array_map($questions->reason(...), $questions->having(BuyerVoiceStatus::Missing)),
        );
    }

    #[Test]
    public function what_only_a_user_knows_is_answered_by_reviews_under_their_rules(): void
    {
        $product = $this->drill('T-1');
        $this->aiModel();
        $analysis = ['ignored' => [], 'themes' => [
            self::theme(true, [1, 2, 3, 4], 'Батарея тримає весь день', 'Чи надовго вистачає батареї?'),
            self::theme(false, [5, 6, 7], 'Батарея швидко сідає на морозі', 'Чи надовго вистачає батареї?'),
            self::theme(true, [8], 'Тихий', 'Чи гучно працює?'),
        ]];
        $this->fakeWork($analysis, ['items' => [
            ['numbers' => [1, 2], 'source' => 'experience'] + self::item('Чи надовго вистачає батареї?', []),
            ['numbers' => [3], 'source' => 'experience'] + self::item('Чи гучно працює?', []),
            ['numbers' => [1], 'source' => 'experience', 'is_safety' => true, 'topic' => 'heat'] + self::item('Чи безпечна батарея?', []),
        ]]);
        $this->checks = array_fill(0, 3, ['settles' => true]);
        $this->work([$product]);

        $shown = $this->questions($product)->having(BuyerVoiceStatus::Shown);
        $this->assertSame(['Чи надовго вистачає батареї?'], array_map(static fn (array $item): string => $item['question']['uk'], $shown), 'One voice is not an answer, and buyers do not vouch for safety.');
        $this->assertSame('За відгуками з інших магазинів: батарея тримає весь день (згадок: 4); батарея швидко сідає на морозі (згадок: 3).', $shown[0]['answer']['uk']);

        $complaint = array_find($this->summary()->statements, static fn (array $statement): bool => ! $statement['is_like']);
        app(BuyerVoiceDecisions::class)->decideStatement($this->workspace, 'makita|dhp 486#дриль', $complaint, false, $this->owner);
        $this->assertSame([], $this->questions($product)->having(BuyerVoiceStatus::Shown), 'Praise alone would hide the fault.');

        BuyerVoiceDecision::withoutWorkspaceScope()->delete();
        $insight = BuyerVoiceInsight::withoutWorkspaceScope()->sole();
        $insight->update(['themes' => array_map(static fn (array $theme): array => ['against' => $theme['is_like'] ? ['Сів за годину', 'Слабка'] : []] + $theme, $insight->themes)]);
        $this->assertSame('За відгуками з інших магазинів: батарея тримає весь день (думки розділилися: 4 за, 2 проти); батарея швидко сідає на морозі (згадок: 3).',
            $this->questions($product)->having(BuyerVoiceStatus::Shown)[0]['answer']['uk']);

        $insight->update(['doubt' => BuyerVoiceDoubt::OneShop]);
        $missing = $this->questions($product)->having(BuyerVoiceStatus::Missing);
        $this->assertSame(__('buyer_voice.needs_other_reviews'), $this->questions($product)->reason($missing[0]), 'Four voices are not too few: they are not believed.');
    }

    /** @param array{int, int, int} $praise  for, against and both ways */
    #[Test]
    #[DataProvider('disagreements')]
    public function praise_and_complaints_are_disputed_by_the_same_rule(array $praise, string $short): void
    {
        [$for, $against, $mixed] = $praise;
        $voices = static fn (int $count, string $words): array => $count === 0 ? [] : array_map(static fn (int $number): string => $words.' '.$number, range(1, $count));
        $statement = static fn (bool $isLike, string $text, int $for, int $against): array => [
            'is_like' => $isLike, 'texts' => ['uk' => $text], 'short' => ['uk' => mb_strtolower($text)], 'about' => ['uk' => 'рівень шуму'], 'question' => '', 'is_safety' => false, 'topic' => null,
            'reviews' => array_keys($voices($for, 'за')), 'quotes' => $voices($for, 'за'), 'against' => $voices($against, 'проти'), 'mixed' => $voices($mixed, 'і так, і так'),
        ];
        $insight = BuyerVoiceInsight::withoutWorkspaceScope()->create(['workspace_id' => $this->workspace->id, 'model_key' => 'makita|dhp 486', 'themes' => [$statement(true, 'Працює тихо', $for, $against), $statement(false, 'Сильно шумить', $against, $for)]]);

        $this->assertSame($short, ReviewSummary::of($insight, ReviewSettings::inForce($this->workspace), collect())->short('uk'));
    }

    /** @return array<string, array{array{int, int, int}, string}> */
    public static function disagreements(): array
    {
        return [
            'few complain' => [[15, 4, 0], 'Покупці найчастіше відзначають: працює тихо.'],
            'few praise' => [[4, 15, 0], 'Покупці згадують такі недоліки: сильно шумить.'],
            'more praise' => [[12, 4, 0], 'Думки покупців розділилися: рівень шуму.'],
            'more complain' => [[4, 12, 0], 'Думки покупців розділилися: рівень шуму.'],
            'many say both' => [[9, 0, 3], 'Думки покупців розділилися: рівень шуму.'],
        ];
    }

    #[Test]
    public function a_review_that_says_both_ways_is_taken_for_neither_side(): void
    {
        $product = $this->drill('T-1');
        $this->aiModel();
        $analysis = ['ignored' => [], 'themes' => [self::theme(true, [1, 2, 3], 'Зображення чітке', '')]];
        $analysis['themes'][0]['evidence'][] = ['review' => 3, 'quote' => 'Review 3', 'is_opposite' => true];
        $analysis['themes'][0]['evidence'][] = ['review' => 4, 'quote' => 'Review 4', 'is_opposite' => true];
        $this->fakeWork($analysis, ['items' => []]);
        $this->work([$product]);

        $statement = $this->summary()->statements[0];
        $this->assertSame([2, 1, 1], [$statement['count'], count($statement['against']), count($statement['mixed'])]);
        $this->assertSame(BuyerVoiceStatus::Shown, $statement['status'], 'Three buyers speak of it.');
        $this->assertSame(' (думки розділилися: 2 за, 1 проти, 1 частково)', $this->summary()->mentions($statement, 'uk'));
    }

    #[Test]
    public function a_value_left_in_another_language_is_not_an_answer(): void
    {
        $product = $this->drill('T-1');
        (new FieldDefinitionSeeder)->run();
        $this->fill($product, 'material', 'Stainless');
        $this->aiModel();
        $this->fakeWork(['ignored' => [], 'themes' => [self::theme(true, [1], 'Міцний', 'З чого корпус?')]], ['items' => [self::item('З чого корпус?', ['material'])]]);
        $this->checks = [['names' => []]];
        $this->work([$product]);
        $this->assertStringContainsString(__('buyer_voice.no_translation', ['field' => 'Матеріал']), $this->questions($product)->having(BuyerVoiceStatus::Missing)[0]['missing']);

        $this->fill($product, 'material', 'Сталь');
        $this->assertSame('Матеріал: Сталь.', $this->questions($product)->having(BuyerVoiceStatus::Shown)[0]['answer']['uk'], 'Nobody has to be asked again.');

        // A name is recognised together with its value.
        $work = BuyerVoiceQuestions::withoutWorkspaceScope()->sole();
        $work->update(['items' => [['names' => ['material' => 'Alcantara']] + $work->items[0]]]);
        $this->fill($product, 'material', 'Alcantara');
        $this->assertCount(1, $this->questions($product)->having(BuyerVoiceStatus::Shown));
        $this->fill($product, 'material', 'Leather');
        $this->assertCount(0, $this->questions($product)->having(BuyerVoiceStatus::Shown));
    }

    #[Test]
    public function letters_tell_a_foreign_value_from_a_mark(): void
    {
        foreach (['Сталь', 'ABS', 'IP65', 'USB-C', '2000 mAh', '16 GB', 'Сталь Inox', '12'] as $fits) {
            $this->assertTrue(ContentScript::fits($fits, 'uk'), $fits);
        }
        foreach (['Air-Filled', 'Yes', 'EVA/Plastic', 'Rear Wheel Foot'] as $foreign) {
            $this->assertFalse(ContentScript::fits($foreign, 'uk'), $foreign);
            $this->assertTrue(ContentScript::fits($foreign, 'en'), $foreign);
        }
        $this->assertFalse(ContentScript::fits('Сталь', 'de'));
    }

    #[Test]
    public function reviews_on_the_site_of_the_maker_are_not_independent(): void
    {
        $product = $this->drill('T-1');
        $this->aiModel();
        $sites = ['makita.example', 'www.shop.makita.example', 'makita-tools.example', 'market.example'];
        $reviews = array_map(static fn (int $number): array => ['review_text' => 'Review '.$number, 'provided_by' => $sites[$number % 4]], range(1, 12));
        $this->fakeWork(['ignored' => [], 'themes' => [self::theme(true, [2, 3, 6, 4, 5], 'Потужний', '')]], ['items' => []], $reviews);
        $this->work([$product]);
        $insight = BuyerVoiceInsight::withoutWorkspaceScope()->sole();
        $this->assertSame([6, 2, [1, 2, 5]], [$insight->reviews, $insight->shops, $insight->themes[0]['reviews']], 'A shop with a similar name is another shop.');

        // All of them from the maker: nothing is left to ask a model about.
        $insight->delete();
        BuyerVoiceRecord::withoutWorkspaceScope()->update(['source_name' => 'makita.example']);
        $calls = $this->modelCalls();
        $this->work([$product]);
        $this->assertSame([0, 'few_reviews', $calls], [BuyerVoiceInsight::withoutWorkspaceScope()->sole()->reviews, $this->summary()->obstacle(), $this->modelCalls()]);
    }

    #[Test]
    public function a_review_counts_only_when_the_check_confirms_its_words(): void
    {
        $product = $this->drill('T-1');
        $this->aiModel();
        $reviews = self::reviews(12);
        $reviews[0]['review_text'] = "The wireless\n link is lost every day.";
        $reviews[1]['review_text'] = 'Recording stops, although it is connected by a cable.';
        $reviews[2]['review_text'] = str_repeat('All was fine at first. ', 60).'After three months the wireless link is lost.';
        $this->fakeWork(
            ['ignored' => [], 'themes' => [['evidence' => [
                ['review' => 1, 'quote' => 'wireless link is lost'],
                ['review' => 2, 'quote' => 'Recording stops'],
                ['review' => 3, 'quote' => 'the wireless link is lost'],
                ['review' => 4, 'quote' => 'wireless link is lost'],
            ]] + self::theme(false, [], 'Губить бездротовий звʼязок', '')]],
            ['items' => []],
            $reviews,
            confirmed: [1, 3, 9],
        );
        $this->work([$product]);

        $theme = BuyerVoiceInsight::withoutWorkspaceScope()->sole()->themes[0];
        $this->assertSame([0, 2], $theme['reviews'], 'Another cause and words that are not in the review are not counted, the end of a long review is read.');
        $this->assertSame(['wireless link is lost', 'the wireless link is lost'], $theme['quotes']);
    }

    #[Test]
    public function a_statement_about_health_waits_for_a_person(): void
    {
        $product = $this->drill('T-1');
        $this->aiModel();
        $this->fakeWork(['ignored' => [], 'themes' => [self::theme(true, [1, 2, 3, 4], 'Зменшує біль', '')]], ['items' => []], isSafety: true);
        $this->work([$product]);

        $insight = BuyerVoiceInsight::withoutWorkspaceScope()->sole();
        $this->assertTrue($insight->themes[0]['is_safety'], 'The check is enough, also when the first reading saw nothing.');
        $this->assertSame('asks', $this->summary()->obstacle());
        $this->assertTrue($this->summary()->needsPerson());
    }

    #[Test]
    public function a_question_keeps_the_health_mark_of_its_reviews(): void
    {
        $product = $this->drill('T-1');
        $this->aiModel();
        $this->fakeWork(['ignored' => [], 'themes' => [
            self::theme(true, [1, 2, 3], 'Потужний', 'Який момент?'),
            ['is_safety' => true] + self::theme(false, [4, 5], 'Нагрівається', 'До якої температури нагрівається?'),
        ]], ['items' => [
            self::item('Який момент?', [], 'Момент'),
            // The model that writes the question sees no danger in any of them.
            ['numbers' => [1, 2]] + self::item('Яка температура?', [], 'Температура'),
            ['numbers' => [9]] + self::item('Звідки це питання?', [], 'Щось'),
        ]]);
        $this->work([$product]);

        $this->assertSame([false, true, true], array_column(BuyerVoiceQuestions::withoutWorkspaceScope()->sole()->items, 'is_safety'));
    }

    #[Test]
    public function a_decision_stays_with_its_question_when_a_new_analysis_asks_in_another_order_and_words(): void
    {
        $this->seed(FieldDefinitionSeeder::class);
        $product = $this->drill('T-1');
        $this->fill($product, 'material', 'Сталь');
        $this->aiModel();
        $analysis = ['ignored' => [], 'themes' => [self::theme(true, [1, 2, 3], 'Міцний', 'З чого корпус?')]];
        // Two questions, one characteristic.
        $this->fakeWork($analysis, ['items' => [self::item('З чого корпус?', ['material']), self::item('Чи не іржавіє корпус?', ['material']), self::item('Чи є ремінь?', [], 'Ремінь')]]);
        $this->work([$product]);
        [$body, $rust, $belt] = array_column($this->questions($product)->items, 'key');
        $decisions = app(BuyerVoiceDecisions::class);
        $decisions->changeQuestion($this->questions($product)->work, $rust, ['is_hidden' => true]);
        $decisions->changeQuestion($this->questions($product)->work, $belt, ['answer' => ['uk' => 'Так.']]);

        // Other words of the hidden question come first, the question about the belt is not asked any more.
        $this->answers = ['items' => [['same_as' => 2] + self::item('Корпус ржавіє?', ['material']), self::item('З чого корпус?', ['material']), self::item('Чи витримає падіння?', ['material'])]];
        BuyerVoiceQuestions::withoutWorkspaceScope()->sole()->update(['facts_hash' => null]);
        $this->work([$product]);

        $items = array_column($this->questions($product)->items, null, 'key');
        $this->assertCount(4, $items);
        $this->assertSame([BuyerVoiceStatus::Hidden, 'Корпус ржавіє?'], [$items[$rust]['status'], $items[$rust]['question']['uk']]);
        $this->assertSame(BuyerVoiceStatus::Shown, $items[$body]['status']);
        $this->assertSame('Так.', $items[$belt]['answer']['uk'], 'An answer of a person does not disappear with the question of the model.');
        $this->assertSame(BuyerVoiceStatus::Asks, $this->questions($product)->having(BuyerVoiceStatus::Asks)[0]['status'], 'A new question on the characteristic of a hidden one waits for a person.');
    }

    #[Test]
    public function a_model_that_takes_questions_for_each_other_moves_no_decision_of_a_person(): void
    {
        $this->seed(FieldDefinitionSeeder::class);
        $product = $this->drill('T-1');
        $this->fill($product, 'material', 'Сталь');
        $this->fill($product, 'country_of_origin', 'Японія');
        $this->aiModel();
        $analysis = ['ignored' => [], 'themes' => [self::theme(true, [1, 2, 3], 'Міцний', 'З чого корпус?')]];
        $this->fakeWork($analysis, ['items' => [self::item('З чого корпус?', ['material']), self::item('Чи не іржавіє корпус?', ['material'])]]);
        $this->work([$product]);
        [$body, $rust] = array_column($this->questions($product)->items, 'key');
        $decisions = app(BuyerVoiceDecisions::class);
        $decisions->changeQuestion($this->questions($product)->work, $body, ['answer' => ['uk' => 'Зі сталі.'], 'values' => ['uk' => ['material' => 'Сталь']]]);
        $decisions->changeQuestion($this->questions($product)->work, $rust, ['is_hidden' => true]);

        // The hidden question is not recognised, and one about the country is taken for the answered one.
        $this->answers = ['items' => [self::item('Корпус ржавіє?', ['material']), ['same_as' => 1] + self::item('Де виготовлено?', ['country_of_origin'])]];
        BuyerVoiceQuestions::withoutWorkspaceScope()->sole()->update(['facts_hash' => null]);
        $this->work([$product]);

        $questions = $this->questions($product);
        $items = array_column($questions->items, null, 'key');
        $this->assertSame(['З чого корпус?', 'Зі сталі.'], [$items[$body]['question']['uk'], $items[$body]['answer']['uk']]);
        $this->assertSame(BuyerVoiceStatus::Hidden, $items[$rust]['status']);
        $asks = $questions->having(BuyerVoiceStatus::Asks);
        $this->assertSame(['Корпус ржавіє?', 'Чи не іржавіє корпус?'], [$asks[0]['question']['uk'], $asks[0]['resembles']['uk']]);
        $this->assertStringNotContainsString('ржавіє', $questions->html('uk'));
        $this->assertStringContainsString('Де виготовлено?', $questions->html('uk'), 'Another characteristic is another question.');
        $decisions->changeQuestion($questions->work, $asks[0]['key'], ['is_shown' => true, 'is_hidden' => false]);
        $this->assertStringContainsString('ржавіє', $this->questions($product)->html('uk'));
    }

    #[Test]
    public function a_question_of_the_staff_stays_until_the_analysis_has_really_taken_it_up(): void
    {
        $this->seed(FieldDefinitionSeeder::class);
        $product = $this->drill('T-1');
        $this->fill($product, 'material', 'Сталь');
        $this->aiModel();
        $decisions = app(BuyerVoiceDecisions::class);
        $decisions->addQuestion($this->workspace, $product->id, ['uk' => 'Чи є підніжка?'], []);
        $analysis = ['ignored' => [], 'themes' => [self::theme(true, [1, 2, 3], 'Міцний', 'З чого корпус?')]];
        $this->fakeWork($analysis, ['items' => [['numbers' => [1]] + self::item('З чого корпус?', ['material'])]]);
        $this->work([$product]);
        $words = fn (): array => array_map(static fn (array $item): string => $item['question']['uk'], $this->questions($product)->items);
        $this->assertSame(['З чого корпус?', 'Чи є підніжка?'], $words(), 'The model has left it out.');

        $this->answers = ['items' => [['numbers' => [1]] + self::item('З чого корпус?', ['material']), ['numbers' => [2]] + self::item('Підніжка в комплекті?', [], 'Підніжка')]];
        BuyerVoiceQuestions::withoutWorkspaceScope()->sole()->update(['facts_hash' => null]);
        $this->work([$product]);
        $this->assertSame(['З чого корпус?', 'Чи є підніжка?'], $words(), 'Once, and in the words of the person.');
        $key = array_last($this->questions($product)->items)['key'];
        $this->assertStringStartsWith('question:', $key);

        // Left out once more: it keeps its place and does not come twice.
        $this->answers = ['items' => [['numbers' => [1]] + self::item('З чого корпус?', ['material'])]];
        BuyerVoiceQuestions::withoutWorkspaceScope()->sole()->update(['facts_hash' => null]);
        $this->work([$product]);
        $this->assertSame([$key], array_column($this->questions($product)->having(BuyerVoiceStatus::Missing), 'key'));
    }

    /**
     * @param  list<int>  $numbers  the questions the model answers with one item: 1 is of the reviews, 2 of the staff
     * @param  list<string>  $shown  what buyers read
     */
    #[Test]
    #[DataProvider('lastWords')]
    public function the_last_word_about_an_own_question_belongs_to_the_person_who_said_it_while_the_model_worked(string $does, array $numbers, array $shown): void
    {
        $this->seed(FieldDefinitionSeeder::class);
        $product = $this->drill('T-1');
        $this->fill($product, 'material', 'Сталь');
        $this->aiModel();
        $decisions = app(BuyerVoiceDecisions::class);
        $decisions->addQuestion($this->workspace, $product->id, ['uk' => 'З чого підніжка?'], []);
        $own = $this->questions($product)->items[0]['key'];
        $analysis = ['ignored' => [], 'themes' => [self::theme(true, [1, 2, 3], 'Міцний', 'З чого зроблено?')]];
        $this->fakeWork($analysis, ['items' => [['numbers' => $numbers] + self::item('Який матеріал?', ['material'])]]);
        $this->meanwhile = function () use ($does, $decisions, $product, $own): void {
            $work = $this->questions($product)->work;
            match ($does) {
                'nothing' => null,
                'hide' => $decisions->changeQuestion($work, $own, ['is_hidden' => true]),
                'delete' => $decisions->deleteQuestion($work, $own),
                'answer' => $decisions->changeQuestion($work, $own, ['answer' => ['uk' => 'З дуба.']]),
                'reword' => $decisions->changeQuestion($work, $own, ['question' => ['uk' => 'Чи складається підніжка?']]),
            };
        };
        $this->work([$product]);

        $questions = $this->questions($product);
        $this->assertSame($shown, array_map(static fn (array $item): string => $item['question']['uk'].' '.$item['answer']['uk'], $questions->having(BuyerVoiceStatus::Shown)));
        $mine = array_find($questions->items, static fn (array $item): bool => $item['key'] === $own);
        $this->assertSame(match ($does) {
            'nothing', 'delete' => null,
            'hide' => ['З чого підніжка?', BuyerVoiceStatus::Hidden],
            'answer' => ['З чого підніжка?', BuyerVoiceStatus::Shown],
            'reword' => ['Чи складається підніжка?', BuyerVoiceStatus::Missing],
        }, $mine === null ? null : [$mine['question']['uk'], $mine['status']]);
        $asks = $questions->having(BuyerVoiceStatus::Asks);
        $this->assertSame($does === 'hide' && count($numbers) === 2 ? [['uk' => 'З чого підніжка?']] : [], array_column($asks, 'resembles'), 'Reviews ask it too: a person decides.');
    }

    /** @return array<string, array{string, list<int>, list<string>}> */
    public static function lastWords(): array
    {
        return [
            'nothing' => ['nothing', [2], ['З чого підніжка? Матеріал: Сталь.']],
            'hidden' => ['hide', [2], []],
            'deleted' => ['delete', [2], []],
            'answered' => ['answer', [2], ['З чого підніжка? З дуба.']],
            'reworded' => ['reword', [2], []],
            'hidden, joined with a question of the reviews' => ['hide', [1, 2], []],
            'deleted, joined with a question of the reviews' => ['delete', [1, 2], []],
            'answered, joined with a question of the reviews' => ['answer', [1, 2], ['З чого підніжка? З дуба.']],
            'reworded, joined with a question of the reviews' => ['reword', [1, 2], ['Який матеріал? Матеріал: Сталь.']],
        ];
    }

    #[Test]
    public function a_long_list_is_compared_in_portions(): void
    {
        $product = $this->drill('T-1');
        $this->aiModel();
        $analysis = ['ignored' => [], 'themes' => [self::theme(true, [1, 2, 30], 'Потужний', '')]];
        $analysis['themes'][0]['evidence'][] = ['review' => 40, 'quote' => 'Review 40', 'is_opposite' => true];
        $this->fakeWork($analysis, ['items' => []], self::reviews(40));
        $this->work([$product]);

        $theme = BuyerVoiceInsight::withoutWorkspaceScope()->sole()->themes[0];
        $this->assertSame([0, 1, 29], $theme['reviews'], 'A long list is compared in portions.');
        $this->assertSame(['Review 40'], $theme['against'], 'The reverse is kept and is not counted for it.');
        $this->assertSame(6, $this->modelCalls(), 'One reading and five portions.');
    }

    #[Test]
    public function a_portion_too_long_for_the_model_is_asked_again_in_parts(): void
    {
        $product = $this->drill('T-1');
        $this->aiModel();
        $this->fakeWork(['ignored' => [], 'themes' => [self::theme(true, [1, 8, 12], 'Потужний', '')]], ['items' => []], tooMany: 7);
        $this->work([$product]);

        $this->assertSame([0, 7, 11], BuyerVoiceInsight::withoutWorkspaceScope()->sole()->themes[0]['reviews']);
        $this->assertSame(5, $this->modelCalls(), 'One reading, eight reviews without an answer, then three portions of four.');
    }

    #[Test]
    public function a_result_that_leaves_out_a_review_is_not_accepted(): void
    {
        $product = $this->drill('T-1');
        $this->aiModel();
        $this->fakeWork(['ignored' => [], 'themes' => [self::theme(true, [1, 2, 3], 'Потужний', '')]], ['items' => []], skipped: [7]);
        $this->work([$product]);

        $insight = BuyerVoiceInsight::withoutWorkspaceScope()->sole();
        $this->assertNull($insight->themes);
        $this->assertSame(AiFailure::InvalidOutput, $insight->failure);
        $this->assertSame(4, $this->modelCalls(), 'The missing review was asked about once more.');
    }

    #[Test]
    public function reviews_of_used_goods_or_another_generation_are_not_shown_to_buyers(): void
    {
        $product = $this->drill('T-1');
        $this->aiModel();
        $this->fakeWork(['ignored' => [], 'used' => [10, 11, 12], 'themes' => [self::theme(true, [1, 2, 3, 12], 'Як нова', '')]], ['items' => []]);
        $this->work([$product]);
        $insight = BuyerVoiceInsight::withoutWorkspaceScope()->sole();
        $this->assertSame([9, [0, 1, 2], BuyerVoiceDoubt::UsedGoods], [$insight->reviews, $insight->themes[0]['reviews'], $insight->doubt]);

        BuyerVoiceLookup::withoutWorkspaceScope()->update(['found_title' => 'Makita DHP 486 Gen 2']);
        $insight->update(['version' => 'older']);
        $this->assertSame('outdated', BuyerVoiceReport::of($this->workspace, $product->id)->obstacle());
        $this->work([$product]);
        $this->assertSame('other_version', BuyerVoiceReport::of($this->workspace, $product->id)->obstacle(), 'Results of older rules are made again.');
    }

    #[Test]
    #[DataProvider('versions')]
    public function a_title_that_names_another_version_is_noticed(string $title, string $model, bool $expected): void
    {
        $this->assertSame($expected, VoiceModel::namesAnotherVersion($title, $model));
    }

    /** @return iterable<string, array{string, string, bool}> */
    public static function versions(): iterable
    {
        yield 'short generation' => ['Lenovo ThinkPad T14 G2 Core i7-1165G7', 'lenovo|think pad t 14', true];
        yield 'a part of another number' => ['Lenovo ThinkPad T14 Core i7-1165G7', 'lenovo|think pad t 14', false];
        yield 'ours names it too' => ['Apple iPad 10th generation', 'apple|i pad gen 10', false];
        yield 'year' => ['Bosch Serie 4 (2024)', 'bosch|serie 4', true];
        yield 'a weight' => ['Protein 500 g 2 pack', 'x|protein', false];
        yield 'plain' => ['Overmax Multipic 4.2', 'overmax|multipic 4 2', false];
    }

    #[Test]
    public function one_text_in_two_shops_is_one_review(): void
    {
        $review = static fn (string $text): BuyerVoiceRecord => new BuyerVoiceRecord(['text' => $text]);
        $long = 'A very solid tool for daily work, I recommend it to all my friends and colleagues.';
        $kept = ReviewText::different(collect([
            $review($long),
            $review("A very solid tool\n\nfor daily work — I recommend it to all my friends and colleagues"),
            $review(str_replace('friends', 'good friends', $long)),
            $review('A very weak tool for rare work, I returned it to the shop after one week.'),
            $review('Good drill'),
            $review('Good drill!'),
            $review('Good battery'),
        ]));

        $this->assertSame([$long, 'A very weak tool for rare work, I returned it to the shop after one week.', 'Good drill', 'Good battery'], $kept->pluck('text')->all());
    }

    #[Test]
    public function products_of_one_model_pay_for_one_analysis_and_nothing_is_paid_again(): void
    {
        $products = [$this->drill('T-1'), $this->drill('T-2')];
        $this->aiModel();
        $this->fakeWork(['ignored' => [], 'themes' => [self::theme(true, [1, 2, 3], 'Потужний', 'Який момент?')]], ['items' => [self::item('Який момент?', [], 'Момент')]]);

        $this->work($products);
        $this->assertSame(7, $this->modelCalls(), 'One analysis of the model with its check, and answers with their check for each product.');

        $this->work($products);
        $this->assertSame(7, $this->modelCalls());
        $this->workspace->update(['content_locales' => ['uk', 'en', 'de']]);
        $this->work([$products[0]]);
        $this->assertSame(12, $this->modelCalls(), 'A new language needs new texts; the reviews are not bought again.');
        $this->assertSame(['makita|dhp 486#дриль', 'makita|dhp 486#дриль'], BuyerVoiceQuestions::withoutWorkspaceScope()->pluck('model_key')->all());
    }

    #[Test]
    public function reviews_of_one_shop_with_the_highest_rating_are_not_fit_for_buyers(): void
    {
        $product = $this->drill('T-1');
        $this->aiModel();
        $this->fakeWork(
            ['ignored' => [], 'themes' => [self::theme(true, [1, 2, 3], 'Потужний', '')]],
            ['items' => []],
            array_map(static fn (int $number): array => ['review_text' => 'Review '.$number, 'provided_by' => $number === 1 ? 'b.example' : 'a.example', 'rating' => ['value' => 5, 'rating_max' => 5]], range(1, 12)),
        );
        $this->work([$product]);

        $this->assertSame('doubtful', BuyerVoiceReport::of($this->workspace, $product->id)->obstacle());
        $this->assertSame(3, $this->modelCalls(), 'Without questions nothing is asked about the product.');
    }

    #[Test]
    public function reviews_are_collected_without_ai_and_analysed_later_without_paying_for_them_again(): void
    {
        $products = [$this->drill('T-1', 'blue'), $this->drill('T-2', 'green')];
        $this->fakeWork(['ignored' => [], 'themes' => [self::theme(true, [1, 2, 3], 'Потужний', '')]], ['items' => []]);
        Queue::fake();
        $ids = array_column($products, 'id');
        $this->assertSame(2, app(BuyerVoiceWork::class)->start($this->workspace, $ids, step: BuyerVoiceStep::Collect), 'No AI model is allowed here, and none is needed.');
        for ($run = 0; $run < 6 && Queue::pushed(PrepareBuyerVoiceJob::class)->isNotEmpty(); $run++) {
            $job = Queue::pushed(PrepareBuyerVoiceJob::class)->sole();
            Queue::fake();
            $job->handle(app(BuyerVoiceWork::class));
        }

        $this->assertSame(0, $this->modelCalls());
        $this->assertSame([0, 0], [BuyerVoiceInsight::withoutWorkspaceScope()->count(), BuyerVoiceQuestions::withoutWorkspaceScope()->where('is_waiting', true)->orWhereNotNull('failure')->count()]);
        $this->assertCount(1, $this->collector()->lookups($this->workspace), 'Two colours of one model are paid for once.');
        $this->assertSame('not_analysed', BuyerVoiceReport::of($this->workspace, $products[1]->id)->emptyReason());
        $spent = AiUsageEntry::withoutWorkspaceScope()->count();

        $this->aiModel();
        $this->work($products);
        $this->assertNotNull(BuyerVoiceInsight::withoutWorkspaceScope()->sole()->themes);
        $this->assertSame($spent + $this->modelCalls(), AiUsageEntry::withoutWorkspaceScope()->count(), 'Only the model is paid now.');

        BuyerVoiceInsight::withoutWorkspaceScope()->update(['version' => 0]);
        app(BuyerVoiceWork::class)->start($this->workspace, $ids, step: BuyerVoiceStep::Collect);
        $this->assertSame(1, BuyerVoiceInsight::withoutWorkspaceScope()->count(), 'Collecting never throws an analysis away.');
    }

    #[Test]
    public function a_failure_is_shown_and_can_be_repeated_by_a_person(): void
    {
        $product = $this->drill('T-1');
        $this->fakeWork(['ignored' => [], 'themes' => []], ['items' => []]);
        $this->work([$product]);
        $this->assertSame(AiFailure::ModelDisabled, BuyerVoiceQuestions::withoutWorkspaceScope()->sole()->failure);

        $this->aiModel();
        $this->work([$product]);
        $this->assertNull(BuyerVoiceQuestions::withoutWorkspaceScope()->sole()->failure);
        $this->assertNotNull(BuyerVoiceInsight::withoutWorkspaceScope()->sole()->themes);
    }

    #[Test]
    public function a_slow_model_does_not_hold_the_queue(): void
    {
        $products = [$this->drill('T-1'), $this->drill('T-2')];
        $this->aiModel();
        $this->fakeWork(['ignored' => [], 'themes' => [self::theme(true, [1, 2, 3], 'Потужний', 'Який момент?')]], ['items' => [self::item('Який момент?', [], 'Момент')]], seconds: 20);
        Queue::fake();
        app(BuyerVoiceWork::class)->start($this->workspace, array_column($products, 'id'));
        $ids = array_column($products, 'id');
        app(BuyerVoiceWork::class)->advance($this->workspace, $ids);
        app(BuyerVoiceWork::class)->advance($this->workspace, $ids);

        $calls = [];
        for ($run = 0; $run < 5 && $ids !== []; $run++) {
            $before = $this->modelCalls();
            Queue::fake();
            (new PrepareBuyerVoiceJob((string) $this->workspace->id, $ids, 40))->handle(app(BuyerVoiceWork::class));
            $calls[] = $this->modelCalls() - $before;
            $next = Queue::pushed(PrepareBuyerVoiceJob::class);
            $this->assertNull($next->first()?->delay, 'What is ready goes on without a pause.');
            $ids = BuyerVoiceQuestions::withoutWorkspaceScope()->where('is_waiting', true)->pluck('product_id')->all();
            $this->assertCount($ids === [] ? 0 : 1, $next, 'Steps of our own do not use up the runs left for the search service.');
        }

        $this->assertSame([3, 2, 2], $calls, 'The model, then each product.');
        $this->assertSame(0, BuyerVoiceQuestions::withoutWorkspaceScope()->whereNotNull('failure')->count());
    }

    #[Test]
    public function a_product_in_work_is_not_taken_twice(): void
    {
        Queue::fake();
        $product = $this->drill('T-1');
        $work = app(BuyerVoiceWork::class);

        $this->assertSame([1, 0], [$work->start($this->workspace, [$product->id]), $work->start($this->workspace, [$product->id])]);
        Queue::assertPushedOn('connectors', PrepareBuyerVoiceJob::class);
        $this->travel(31)->minutes();
        $this->assertSame(1, $work->start($this->workspace, [$product->id]), 'Work lost with its worker can be started again.');
        $this->assertSame(0, $work->start($this->otherWorkspace(), [$product->id]));
    }

    #[Test]
    public function the_card_starts_the_work_and_shows_the_result(): void
    {
        $product = $this->drill('T-1');
        $this->aiModel();
        $this->fakeWork(
            ['ignored' => [], 'themes' => [self::theme(true, [1, 2, 3], 'Потужний <b>', 'Який момент?'), ['is_safety' => true] + self::theme(false, [4], 'Слабка батарея', '')]],
            ['items' => [self::item('Який момент?', [], 'Крутний момент')]],
        );
        $this->actingAs($this->staff([WorkspacePermissions::MANAGE_PRODUCTS]));

        Livewire::test(EditProduct::class, ['record' => $product->id])
            ->callAction([['name' => 'buyer_voice', 'context' => ['schemaComponent' => 'form.product_buyer_voice_actions']]]);
        $this->assertSame(1, BuyerVoiceQuestions::withoutWorkspaceScope()->count());

        $this->runJobs();
        Livewire::test(BuyerSummaryPanel::class, ['productId' => $product->id])
            ->assertSee('Покупці найчастіше відзначають: потужний &lt;b&gt;.', false)
            ->assertSee(__('buyer_voice.card.new'));
        Livewire::test(BuyerFaqPanel::class, ['productId' => $product->id])->assertSee('Який момент?')->assertSee('Крутний момент');
    }

    #[Test]
    public function the_analysis_fills_the_texts_for_buyers_and_leaves_those_of_a_person(): void
    {
        $this->seed(FieldDefinitionSeeder::class);
        $product = $this->drill('T-1');
        $this->fill($product, 'material', 'Сталь');
        $this->workspace->update(['content_locales' => ['uk', 'en', 'de']]);
        $this->aiModel();
        $question = ['question' => ['uk' => 'З чого корпус?', 'en' => 'What is it made of?', 'de' => 'Woraus ist es?']] + self::item('', ['material']);
        $this->fakeWork(
            ['ignored' => [], 'themes' => [self::theme(true, [1, 2, 3], 'Потужний <b>', 'З чого корпус?'), self::theme(false, [4, 5, 6], 'Важкий', ''), self::theme(false, [7], 'Гучний', '')]],
            ['items' => [$question, ['is_safety' => true] + $question]],
        );
        $this->work([$product]);
        $user = $this->staff([WorkspacePermissions::MANAGE_PRODUCTS]);
        $this->work([$product], $user);
        $this->assertSame([], $product->fresh()->buyer_summary_translations, 'In a trial nothing goes into a card by itself.');

        $this->acceptTexts($product, $user);
        $product->refresh();
        $this->assertSame(
            '<p>Покупці найчастіше відзначають: потужний &lt;b&gt;. Серед недоліків: важкий.</p>'
            .'<h3>Покупцям подобається</h3><ul><li><p>Потужний &lt;b&gt; (згадок: 3)</p></li></ul><h3>На що скаржаться</h3><ul><li><p>Важкий (згадок: 3)</p></li></ul>'
            .'<p><em>Огляд створено ШІ за 12 відгуками з інших магазинів, справжність яких ми не перевіряли.</em></p>',
            $product->buyer_summary_translations['uk'],
        );
        $this->assertStringContainsString('<h3>Das gefällt Käufern</h3>', $product->buyer_summary_translations['de']);
        $this->assertSame('<h3>З чого корпус?</h3><p>Матеріал: Сталь.</p>', $product->faq_translations['uk'], 'An answer about safety waits for a person.');
        $this->assertSame($product->faq_translations['uk'], $product->faq);

        // A person corrects one language in the card, the others stay as AI wrote them.
        $this->actingAs($user);
        $action = [['name' => 'buyer_texts', 'context' => ['schemaComponent' => 'form.product_buyer_voice_actions']]];
        Livewire::test(EditProduct::class, ['record' => $product->id])
            ->mountAction($action)
            ->fillForm(['buyer_summary.uk' => '<p>Мій текст</p>'])
            ->callMountedAction()
            ->assertHasNoFormErrors();
        Livewire::test(BuyerSummaryPanel::class, ['productId' => $product->id])->assertSee('Мій текст')->assertSee(__('buyer_voice.card.person'));
        $origins = app(BuyerVoiceTexts::class)->origins($product);
        $this->assertSame(
            [LocalizedValueOrigin::Manual, LocalizedValueOrigin::AiAccepted, LocalizedValueOrigin::AiAccepted],
            [$origins['buyer_summary']['uk'], $origins['buyer_summary']['de'], $origins['faq']['uk']],
        );

        // A text that a person has emptied stays empty.
        Livewire::test(EditProduct::class, ['record' => $product->id])
            ->mountAction($action)->fillForm(['buyer_summary.de' => ''])->callMountedAction()->assertHasNoFormErrors();
        $this->work([$product], $user);
        $this->acceptTexts($product, $user);
        $this->assertArrayNotHasKey('de', $product->fresh()->buyer_summary_translations);

        // The reviews are not fit any more.
        BuyerVoiceInsight::withoutWorkspaceScope()->sole()->update(['doubt' => BuyerVoiceDoubt::OneShop]);
        $this->work([$product], $user);
        $this->assertSame(['uk' => '<p>Мій текст</p>'], $product->fresh()->buyer_summary_translations);
    }

    #[Test]
    public function a_search_service_that_names_no_price_is_counted_by_its_credits(): void
    {
        $connection = AiConnection::query()->create(['driver' => 'serper', 'label' => 's', 'credentials' => ['api_key' => self::KEY], 'is_enabled' => true]);
        Http::fake(['google.serper.dev/search' => Http::response(['credits' => 2])]);
        app(AiGateway::class)->data(new DataCall($connection, (string) $this->workspace->id, 'keywords', DataEndpoint::WebSearch, ['q' => 'x'], DataEndpoint::WebSearch->cost(1)));

        $this->assertSame('0.002000', (string) AiUsageEntry::withoutWorkspaceScope()->sole()->cost_usd);
    }

    #[Test]
    #[DataProvider('titles')]
    public function a_title_is_compared_by_whole_words(string $brand, string $model, string $title, bool $expected): void
    {
        $this->assertSame($expected, VoiceModel::of($brand, $model)->isNamedIn($title));
    }

    /** @return iterable<string, array{string, string, string, bool}> */
    public static function titles(): iterable
    {
        yield 'written apart' => ['Anex', 'Air-X', 'Коляска ANEX Air X чорна', true];
        yield 'written together' => ['Anex', 'Air-X', 'Anex AirX Black', true];
        yield 'together in ours' => ['Makita', 'DHP486', 'Makita DHP 486 Z', true];
        yield 'longer number' => ['Makita', 'DHP48', 'Makita DHP486', false];
        yield 'other brand' => ['Bosch', 'DHP486', 'Makita DHP486', false];
        yield 'part of a word' => ['Anex', 'Air', 'Anex Airport bag', false];
        yield 'a part for it' => ['Makita', 'DHP486', 'Akku für Makita DHP486', false];
    }

    private static function model(): VoiceModel
    {
        return VoiceModel::of('Makita', 'DHP 486', null, 'Дриль Makita DHP 486');
    }

    private function collector(): BuyerVoiceCollector
    {
        return app(BuyerVoiceCollector::class);
    }

    private function advance(?VoiceModel $model = null): int
    {
        $model ??= self::model();

        return $this->collector()->advance($this->workspace, [$model->key => $model]);
    }

    private function assertRefused(): void
    {
        try {
            $this->advance();
            $this->fail('The limit must stop the request.');
        } catch (AiCallFailed $failure) {
            $this->assertSame(AiFailure::BudgetExceeded, $failure->reason);
        }
    }

    private function summary(): ReviewSummary
    {
        return app(BuyerVoiceReader::class)->summary($this->workspace, 'makita|dhp 486#дриль');
    }

    private function questions(Product $product): ProductQuestions
    {
        return app(BuyerVoiceReader::class)->question($this->workspace, $product->id);
    }

    private function acceptTexts(Product $product, User $user): void
    {
        foreach (BuyerVoiceTexts::FIELDS as $field) {
            app(BuyerVoiceTexts::class)->accept($this->workspace, $product->id, $field, $user);
        }
    }

    private function lookup(): BuyerVoiceLookup
    {
        return BuyerVoiceLookup::withoutWorkspaceScope()->sole();
    }

    /** @return list<string> */
    private function asked(?string $modelKey = null): array
    {
        return BuyerVoiceLookup::withoutWorkspaceScope()->when($modelKey !== null, static fn ($query) => $query->where('model_key', $modelKey))
            ->get()->map(static fn (BuyerVoiceLookup $lookup): string => $lookup->country.' '.$lookup->search_by->value)->sort()->values()->all();
    }

    /** @return list<string> */
    private function sentWords(): array
    {
        return Http::recorded(static fn (Request $request): bool => str_ends_with($request->url(), 'products/task_post'))
            ->map(static fn (array $pair): string => $pair[0][0]['keyword'])->values()->all();
    }

    private function modelCalls(): int
    {
        return Http::recorded(static fn (Request $request): bool => str_contains($request->url(), 'anthropic'))->count();
    }

    private function drill(string $sku, string $color = ''): Product
    {
        $brand = Brand::query()->firstOrCreate(['workspace_id' => $this->workspace->id, 'name' => 'Makita']);

        $product = Product::query()->create(['workspace_id' => $this->workspace->id, 'brand_id' => $brand->id, 'sku' => $sku, 'name' => trim('Дриль Makita DHP 486 '.$color)]);
        if ($color !== '') {
            $this->paint($product, $color);
        }

        return $product;
    }

    /** The colour stands in the data of the card, and not only in its name. */
    private function paint(Product $product, string $color): void
    {
        $this->seed(FieldDefinitionSeeder::class);
        $variant = ProductVariant::query()->create(['workspace_id' => $this->workspace->id, 'product_id' => $product->id, 'sku' => $product->sku.'-V']);
        $binding = FieldBinding::query()->where('object_type', FieldObjectType::ProductVariant)->whereHas('fieldDefinition', static fn ($query) => $query->where('code', 'color'))->sole();
        app(GovernedDynamicFieldValueWriter::class)->set($this->workspace->id, FieldObjectType::ProductVariant, $variant->id, $binding->id, $color);
    }

    private function card(string $name): Product
    {
        $product = $this->drill(Str::random(8));
        $product->update(['name' => $name]);
        $this->seed(FieldDefinitionSeeder::class);
        $this->fill($product, 'model', 'DHP 486');

        return $product;
    }

    /** @param list<Product> $products */
    private function work(array $products, ?User $actor = null): void
    {
        Queue::fake();
        app(BuyerVoiceWork::class)->start($this->workspace, array_map(static fn (Product $product): int => $product->id, $products), $actor);
        $this->runJobs();
    }

    private function runJobs(): void
    {
        $ids = BuyerVoiceQuestions::withoutWorkspaceScope()->where('is_waiting', true)->pluck('product_id')->all();
        for ($run = 0; $run < 6 && $ids !== []; $run++) {
            $ids = app(BuyerVoiceWork::class)->advance($this->workspace, $ids)['waiting'];
        }
        $this->assertSame([], $ids);
    }

    /** @return array<string, mixed> */
    private static function theme(bool $isLike, array $reviews, string $text, string $question): array
    {
        return ['is_like' => $isLike, 'statement' => $text, 'evidence' => array_map(static fn (int $number): array => ['review' => $number, 'quote' => 'Review '.$number], $reviews), 'question' => $question, 'is_safety' => false];
    }

    /** @return array<string, mixed> */
    private static function item(string $question, array $facts, string $missing = ''): array
    {
        return ['numbers' => [1], 'question' => ['uk' => $question, 'en' => 'en '.$question], 'source' => 'fact', 'facts' => $facts, 'is_measure' => false, 'missing' => $missing, 'same_as' => 0, 'is_safety' => false, 'sentence' => self::NO_TEXT, 'negative' => self::NO_TEXT, 'topic' => ''];
    }

    /**
     * @param  array<string, mixed>  $analysis
     * @param  array<string, mixed>  $answers
     * @param  list<array<string, mixed>>|null  $reviews
     * @param  list<int>|null  $confirmed  numbers of reviews the check finds sufficient, null for all
     * @param  list<int>  $skipped  numbers of reviews the check never answers for
     */
    private function fakeWork(array $analysis, array $answers, ?array $reviews = null, ?array $confirmed = null, bool $isSafety = false, int $seconds = 0, array $skipped = [], int $tooMany = PHP_INT_MAX): void
    {
        $says = [];
        foreach ($analysis['themes'] as $place => $theme) {
            foreach ($theme['evidence'] as $evidence) {
                ['review' => $number, 'quote' => $quote] = $evidence;
                if ($confirmed === null || in_array($number, $confirmed, true)) {
                    $says[$number][] = ['statement' => $place + 1, 'is_opposite' => $evidence['is_opposite'] ?? false, 'quote' => $quote];
                }
            }
        }
        $checked = [
            'reviews' => array_map(static fn (int $number): array => ['number' => $number, 'says' => $says[$number] ?? []], array_values(array_diff(range(1, 60), $skipped))),
            'items' => array_map(static fn (array $theme, int $place): array => [
                'number' => $place + 1,
                'texts' => ['uk' => $theme['statement'], 'en' => 'en '.$theme['statement'], 'de' => 'de '.$theme['statement']],
                'short' => ['uk' => mb_strtolower($theme['statement']), 'en' => 'en '.$theme['statement'], 'de' => 'de '.$theme['statement']],
                'about' => ['uk' => 'якість', 'en' => 'quality', 'de' => 'Qualität'],
                'is_safety' => $isSafety,
                'topic' => $isSafety ? 'body' : '',
            ], $analysis['themes'], array_keys($analysis['themes'])),
        ];
        $this->answers = $answers;
        Http::fake([self::ANTHROPIC => function (Request $request) use ($analysis, $checked, $seconds, $tooMany) {
            $this->travel($seconds)->seconds();
            if (str_contains($request->body(), 'You prepare questions')) {
                $this->meanwhile?->__invoke();
            }

            if (str_contains($request->body(), 'You check statements') && preg_match_all('/Review \d+/', $request->body()) >= $tooMany) {
                return Http::response(['content' => [], 'stop_reason' => 'max_tokens'] + $this->anthropicAnswer());
            }

            return Http::response($this->anthropicAnswer(json_encode(match (true) {
                str_contains($request->body(), 'You read reviews') => $analysis,
                str_contains($request->body(), 'You check statements') => $checked,
                str_contains($request->body(), 'You check which source') => ['items' => array_map(fn (array $item, int $place): array => ($this->checks[$place] ?? []) + [
                    'number' => $place + 1, 'source' => $item['source'], 'settles' => $item['facts'] !== [], 'missing' => $item['missing'], 'names' => $item['facts'],
                ], $this->answers['items'], array_keys($this->answers['items']))],
                default => $this->answers,
            }, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)));
        }]);
        $this->fakeServices([self::DRILL], $reviews ?? self::reviews(12));
    }

    /** @return list<array<string, mixed>> */
    private static function reviews(int $count): array
    {
        return array_map(static fn (int $number): array => ['review_text' => 'Review '.$number, 'provided_by' => $number % 2 === 0 ? 'a.example' : 'b.example'], range(1, $count));
    }

    private function fill(Product $product, string $code, mixed $value): void
    {
        $binding = FieldBinding::query()->where('object_type', FieldObjectType::Product)->whereHas('fieldDefinition', static fn ($query) => $query->where('code', $code))->sole();
        app(GovernedDynamicFieldValueWriter::class)->set($this->workspace->id, FieldObjectType::Product, $product->id, $binding->id, $value);
    }

    /** @param list<array<string, mixed>> $items */
    private static function ready(array $items): array
    {
        return ['status_code' => 20000, 'tasks' => [['status_code' => 20000, 'result' => [['items' => $items]]]]];
    }

    /**
     * @param  list<array<string, mixed>>|null  $products
     * @param  list<array<string, mixed>>|null  $reviews
     */
    private function fakeServices(?array $products = null, ?array $reviews = null): void
    {
        $created = static fn (float $cost) => static fn (Request $request) => Http::response([
            'status_code' => 20000,
            'cost' => $cost,
            'tasks' => array_map(static fn (array $task): array => ['id' => 'task-1', 'status_code' => 20100, 'data' => $task], $request->data()),
        ]);

        Http::fake([
            self::SEARCH => $created(0.001),
            self::FOUND => Http::response(self::ready($products ?? [
                ['type' => 'google_shopping_serp', 'title' => 'Makita DHP 486 Z', 'gid' => 'g-1', 'reviews_count' => 2],
                ['type' => 'google_shopping_carousel', 'title' => 'Popular', 'items' => [
                    ['title' => 'Дриль Makita DHP486', 'gid' => 'g-2', 'product_rating' => ['votes_count' => 7]],
                    ['title' => 'Bosch GSB 18', 'gid' => 'g-3', 'reviews_count' => 500],
                ]],
            ])),
            self::REVIEWS => $created(0.0015),
            self::READ => Http::response(self::ready($reviews ?? [
                ['review_text' => 'Strong drill', 'provided_by' => 'shop-b.example', 'author' => 'Ivan'],
                ['review_text' => 'Bad battery, returned it.', 'provided_by' => 'shop-a.example', 'url' => 'https://shop-a.example/1', 'rating' => ['value' => 1, 'rating_max' => 5]],
                ['review_text' => 'Strong drill', 'provided_by' => 'shop-b.example'],
                ['review_text' => ' ', 'rating' => ['value' => 5, 'rating_max' => 5]],
            ])),
        ]);
    }
}
