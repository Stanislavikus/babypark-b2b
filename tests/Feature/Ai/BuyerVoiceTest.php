<?php

namespace Tests\Feature\Ai;

use App\Enums\AiFailure;
use App\Enums\AiUsageOutcome;
use App\Enums\BuyerVoiceKind;
use App\Enums\BuyerVoiceState;
use App\Models\AiConnection;
use App\Models\AiUsageEntry;
use App\Models\Brand;
use App\Models\BuyerVoiceLookup;
use App\Models\BuyerVoiceRecord;
use App\Models\Product;
use App\Services\Ai\AiCallFailed;
use App\Services\Ai\BuyerVoice\BuyerVoiceCollector;
use App\Services\Ai\BuyerVoice\VoiceModel;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/** A shop of tools: the search for reviews knows nothing about one trade. */
final class BuyerVoiceTest extends AiTestCase
{
    private const SEARCH = 'api.dataforseo.com/v3/merchant/google/products/task_post';

    private const FOUND = 'api.dataforseo.com/v3/merchant/google/products/task_get/advanced/*';

    private const REVIEWS = 'api.dataforseo.com/v3/merchant/google/reviews/task_post';

    private const READ = 'api.dataforseo.com/v3/merchant/google/reviews/task_get/advanced/*';

    private const QUESTIONS = 'google.serper.dev/search';

    protected function setUp(): void
    {
        parent::setUp();
        $this->budget('10');
        foreach (['dataforseo' => ['login' => 'l', 'password' => 'p'], 'serper' => ['api_key' => self::KEY]] as $driver => $credentials) {
            AiConnection::query()->create(['driver' => $driver, 'label' => $driver, 'credentials' => $credentials, 'is_enabled' => true]);
        }
    }

    #[Test]
    public function reviews_and_questions_are_collected_with_sources_and_nothing_missing_is_made_up(): void
    {
        $this->fakeServices();
        $this->start();

        $this->assertSame(1, $this->collector()->advance($this->workspace, 50, '1'), 'The reviews are ordered and not ready yet.');
        $this->assertSame(0, $this->collector()->advance($this->workspace, 50, '1'));

        $reviews = $this->lookup(BuyerVoiceKind::Reviews);
        $this->assertSame([BuyerVoiceState::Done, 'g-2', 7], [$reviews->state, $reviews->found_id, $reviews->found_reviews]);
        $records = $reviews->records()->orderBy('source_name')->get();
        $this->assertSame(['Bad battery, returned it.', 'Strong drill'], $records->pluck('text')->all(), 'A complaint is kept, an empty text and a repeat are not.');
        $this->assertSame(['1.00', null], $records->pluck('rating')->all(), 'A missing rating stays missing.');
        $this->assertSame('shop-a.example', $records[0]->source_name);
        $this->assertStringNotContainsString('Ivan', $records->toJson(), 'Names of reviewers are not stored.');

        $question = $this->lookup(BuyerVoiceKind::Questions)->records()->sole();
        $this->assertSame(['Яка батарея підходить?', 'forum.example'], [$question->text, $question->source_name]);
        $this->assertStringNotContainsString('чужа відповідь', $question->toJson(), 'An answer of another site is not taken.');
    }

    #[Test]
    public function requests_name_the_country_and_the_ledger_has_the_real_cost(): void
    {
        $this->fakeServices();
        $this->start();
        $this->collector()->advance($this->workspace, 50, '1');

        Http::assertSent(static fn (Request $request): bool => str_ends_with($request->url(), 'products/task_post')
            && $request[0]['keyword'] === 'Makita DHP 486' && $request[0]['location_code'] === 2276 && $request[0]['language_code'] === 'de');
        Http::assertSent(static fn (Request $request): bool => str_ends_with($request->url(), 'reviews/task_post')
            && $request[0]['gid'] === 'g-2' && $request[0]['depth'] === 50);
        Http::assertSent(static fn (Request $request): bool => $request->url() === 'https://google.serper.dev/search'
            && $request['gl'] === 'de' && $request->hasHeader('X-API-KEY', self::KEY));
        $this->assertSame(
            ['shopping_reviews' => '0.003750', 'shopping_search' => '0.001000', 'web_search' => '0.002000'],
            AiUsageEntry::withoutWorkspaceScope()->orderBy('model_id')->pluck('cost_usd', 'model_id')->map(strval(...))->all(),
        );
    }

    #[Test]
    public function a_model_is_paid_for_once_in_a_country(): void
    {
        $this->fakeServices();
        $this->start();
        $sent = count(Http::recorded());
        $this->start();

        $this->assertCount($sent, Http::recorded());
    }

    #[Test]
    public function the_limit_of_the_work_stops_requests_before_they_are_sent_and_they_can_be_sent_later(): void
    {
        $this->fakeServices();
        try {
            $this->start('0.0005');
            $this->fail('The limit must stop the request.');
        } catch (AiCallFailed $failure) {
            $this->assertSame(AiFailure::BudgetExceeded, $failure->reason);
        }
        Http::assertNothingSent();
        $this->assertSame(0, BuyerVoiceLookup::withoutWorkspaceScope()->count());

        $this->start();
        $this->assertSame(2, BuyerVoiceLookup::withoutWorkspaceScope()->count());
    }

    #[Test]
    public function a_request_without_an_answer_stays_counted_and_is_not_repeated(): void
    {
        Http::fake([self::SEARCH => static fn () => throw new ConnectionException('timeout')]);
        try {
            $this->start();
            $this->fail('The failure must be reported.');
        } catch (AiCallFailed) {
        }

        $entry = AiUsageEntry::withoutWorkspaceScope()->sole();
        $this->assertSame([AiUsageOutcome::Timeout, '0.001000'], [$entry->outcome, (string) $entry->cost_usd]);
        $this->assertSame(BuyerVoiceState::Failed, $this->lookup(BuyerVoiceKind::Reviews)->state);
    }

    #[Test]
    public function reviews_ordered_by_another_run_are_not_paid_for_twice(): void
    {
        $this->fakeServices();
        $this->start();
        $ready = Http::response(['status_code' => 20000, 'tasks' => [['status_code' => 20000, 'result' => [['items' => [
            ['title' => 'Makita DHP 486', 'gid' => 'g-2', 'reviews_count' => 7],
        ]]]]]]);
        // The other run takes the lookup while this one is still reading the found product.
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake([self::FOUND => function () use ($ready) {
            BuyerVoiceLookup::withoutWorkspaceScope()->where('kind', BuyerVoiceKind::Reviews)->update(['state' => BuyerVoiceState::Reading, 'task_id' => 'other']);

            return $ready;
        }]);

        $this->collector()->advance($this->workspace, 50, '1');

        $lookup = $this->lookup(BuyerVoiceKind::Reviews);
        $this->assertSame([BuyerVoiceState::Reading, 'other'], [$lookup->state, $lookup->task_id]);
        Http::assertSentCount(1);
    }

    #[Test]
    public function reviews_refused_by_the_limit_can_be_ordered_later(): void
    {
        $this->fakeServices();
        $this->start();
        try {
            $this->collector()->advance($this->workspace, 50, '0.0031');
            $this->fail('The limit must stop the request.');
        } catch (AiCallFailed $failure) {
            $this->assertSame(AiFailure::BudgetExceeded, $failure->reason);
        }
        $this->assertSame(BuyerVoiceState::Searching, $this->lookup(BuyerVoiceKind::Reviews)->state);

        $this->collector()->advance($this->workspace, 50, '1');
        $this->assertSame(BuyerVoiceState::Reading, $this->lookup(BuyerVoiceKind::Reviews)->state);
    }

    #[Test]
    public function another_model_is_not_taken_for_ours(): void
    {
        $this->fakeServices([['type' => 'google_shopping_serp', 'title' => 'Makita DHP 487', 'gid' => 'g-9', 'reviews_count' => 900]]);
        $this->start();
        $this->assertSame(0, $this->collector()->advance($this->workspace, 50, '1'));

        $this->assertSame(BuyerVoiceState::NotFound, $this->lookup(BuyerVoiceKind::Reviews)->state);
        $this->assertSame(0, BuyerVoiceRecord::withoutWorkspaceScope()->where('buyer_voice_lookup_id', $this->lookup(BuyerVoiceKind::Reviews)->id)->count());
    }

    #[Test]
    public function another_workspace_shares_neither_the_search_nor_the_records(): void
    {
        $this->fakeServices();
        $this->start();
        $other = $this->otherWorkspace();

        $this->assertCount(2, $this->collector()->lookups($this->workspace));
        $this->assertCount(0, $this->collector()->lookups($other));
    }

    #[Test]
    public function the_command_pays_for_nothing_without_a_confirmation(): void
    {
        Http::fake();
        $brand = Brand::query()->create(['workspace_id' => $this->workspace->id, 'name' => 'Makita', 'slug' => 'makita']);
        foreach (['Червоний', 'Синій'] as $color) {
            Product::query()->create(['workspace_id' => $this->workspace->id, 'brand_id' => $brand->id, 'sku' => 'T-'.$color, 'name' => 'Дриль Makita DHP 486 '.$color]);
        }

        $this->artisan('buyer-voice:collect')->expectsOutputToContain('Models: 1. Without a brand or a model: 0.')->expectsOutputToContain('Nothing was sent')->assertSuccessful();
        Http::assertNothingSent();
        $this->assertSame(0, AiUsageEntry::withoutWorkspaceScope()->count());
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
    }

    private function collector(): BuyerVoiceCollector
    {
        return app(BuyerVoiceCollector::class);
    }

    private function start(string $limit = '1'): void
    {
        $model = VoiceModel::of('Makita', 'DHP 486');
        $this->collector()->start($this->workspace, [$model->key => $model], ['DE'], $limit);
    }

    private function lookup(BuyerVoiceKind $kind): BuyerVoiceLookup
    {
        return BuyerVoiceLookup::withoutWorkspaceScope()->where('kind', $kind)->sole();
    }

    /** @param list<array<string, mixed>>|null $products */
    private function fakeServices(?array $products = null): void
    {
        $created = static fn (float $cost) => static fn (Request $request) => Http::response([
            'status_code' => 20000,
            'cost' => $cost,
            'tasks' => array_map(static fn (array $task): array => ['id' => 'task-1', 'status_code' => 20100, 'data' => $task], $request->data()),
        ]);
        $ready = static fn (array $items): array => ['status_code' => 20000, 'tasks' => [['status_code' => 20000, 'result' => [['items' => $items]]]]];

        Http::fake([
            self::SEARCH => $created(0.001),
            self::FOUND => Http::response($ready($products ?? [
                ['type' => 'google_shopping_serp', 'title' => 'Makita DHP 486 Z', 'gid' => 'g-1', 'reviews_count' => 2],
                ['type' => 'google_shopping_carousel', 'title' => 'Popular', 'items' => [
                    ['title' => 'Makita DHP486', 'gid' => 'g-2', 'product_rating' => ['votes_count' => 7]],
                    ['title' => 'Bosch GSB 18', 'gid' => 'g-3', 'reviews_count' => 500],
                ]],
            ])),
            self::REVIEWS => $created(0.00375),
            self::READ => Http::response($ready([
                ['review_text' => 'Strong drill', 'provided_by' => 'shop-b.example', 'author' => 'Ivan'],
                ['review_text' => 'Bad battery, returned it.', 'provided_by' => 'shop-a.example', 'url' => 'https://shop-a.example/1', 'rating' => ['value' => 1, 'rating_max' => 5]],
                ['review_text' => 'Strong drill', 'provided_by' => 'shop-b.example'],
                ['review_text' => ' ', 'rating' => ['value' => 5, 'rating_max' => 5]],
            ])),
            self::QUESTIONS => Http::response(['credits' => 2, 'peopleAlsoAsk' => [
                ['question' => 'Яка батарея підходить?', 'snippet' => 'чужа відповідь', 'link' => 'https://forum.example/q'],
            ]]),
        ]);
    }
}
