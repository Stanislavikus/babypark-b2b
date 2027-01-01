<?php

namespace Tests\Feature\Ai;

use App\Enums\AiDemandState;
use App\Enums\AiFailure;
use App\Services\Ai\Keywords\Demand;
use App\Services\Ai\Keywords\DemandBook;
use App\Services\Ai\Keywords\DemandRequestPlan;
use App\Services\Ai\Keywords\KeywordSettings;
use App\Services\Ai\Keywords\SearchVolumeResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The fixture is the example from the DataForSEO documentation, shortened to its first result. The cases change only
 * the fields the documentation describes.
 */
final class KeywordDemandTest extends TestCase
{
    /** @param array<string, mixed> $task */
    private static function read(array $task = []): DemandBook
    {
        $response = json_decode((string) file_get_contents(base_path('tests/Fixtures/dataforseo/search_volume_live.json')), true);
        $response['tasks'][0] = [...$response['tasks'][0], ...$task];
        $book = new DemandBook;
        SearchVolumeResponse::read($response, $book);

        return $book;
    }

    /** @param array<string, mixed> $changes */
    private static function item(array $changes): array
    {
        return ['keyword' => 'buy laptop', 'spell' => null, 'search_volume' => 2900, ...$changes];
    }

    #[Test]
    public function the_documented_answer_gives_a_number_and_a_phrase_missing_in_it_is_not_checked(): void
    {
        $book = self::read();

        $this->assertSame(2900, $book->find(2840, 'en', 'Buy  Laptop')->volume);
        $this->assertSame(AiDemandState::NotChecked, $book->find(2840, 'en', 'purchase laptop')->state);
        $this->assertSame(AiDemandState::NotChecked, $book->find(2804, 'en', 'buy laptop')->state, 'Another country.');
        $this->assertSame(AiDemandState::NotChecked, $book->find(2840, 'uk', 'buy laptop')->state, 'Another language.');
    }

    /** @param array<string, mixed> $task */
    #[Test]
    #[DataProvider('answers')]
    public function every_kind_of_answer_has_its_own_state(array $task, AiDemandState $state, ?int $volume = null, ?string $corrected = null, ?AiFailure $failure = null): void
    {
        $demand = self::read($task)->find(2840, 'en', 'buy laptop');

        $this->assertSame([$state, $volume, $corrected, $failure], [$demand->state, $demand->volume, $demand->correctedTo, $demand->failure]);
    }

    /** @return iterable<string, array<int, mixed>> */
    public static function answers(): iterable
    {
        yield 'zero demand' => [['result' => [self::item(['search_volume' => 0])]], AiDemandState::Zero, 0];
        yield 'no data' => [['result' => [self::item(['search_volume' => null])]], AiDemandState::NoData];
        yield 'corrected spelling' => [['result' => [self::item(['spell' => 'buy laptops'])]], AiDemandState::Known, 2900, 'buy laptops'];
        yield 'empty result' => [['result' => []], AiDemandState::NotChecked];
        yield 'result is null' => [['result' => null], AiDemandState::NotChecked];
        yield 'no money' => [['status_code' => 40200, 'result' => null], AiDemandState::Error, null, null, AiFailure::NoCredits];
        yield 'too many requests' => [['status_code' => 40202, 'result' => null], AiDemandState::Error, null, null, AiFailure::RateLimited];
        yield 'service failure' => [['status_code' => 50000, 'result' => null], AiDemandState::Error, null, null, AiFailure::Overloaded];
    }

    #[Test]
    public function a_failed_repeat_does_not_erase_a_known_demand_but_a_new_number_replaces_it(): void
    {
        $book = self::read();
        $book->put(2840, 'en', 'buy laptop', Demand::error(AiFailure::Overloaded));
        $this->assertSame(2900, $book->find(2840, 'en', 'buy laptop')->volume);

        $book->put(2840, 'en', 'buy laptop', Demand::measured(10));
        $this->assertSame(10, $book->find(2840, 'en', 'buy laptop')->volume);
    }

    #[Test]
    public function phrases_of_several_products_become_one_request_per_language_without_repeats(): void
    {
        $plan = DemandRequestPlan::make([
            ['phrase' => 'Коляска A1', 'language' => 'uk'],
            ['phrase' => 'коляска  a1', 'language' => 'uk'],
            ['phrase' => 'коляска a1', 'language' => 'ru'],
            ['phrase' => '2024', 'language' => 'uk'],
            ['phrase' => str_repeat('довга фраза ', 8), 'language' => 'uk'],
        ], KeywordSettings::from([]));

        $this->assertSame([
            ['location_code' => 2804, 'language_code' => 'uk', 'keywords' => ['коляска a1', '2024']],
            ['location_code' => 2804, 'language_code' => 'ru', 'keywords' => ['коляска a1']],
        ], $plan->requests);
        $this->assertSame(3, $plan->phrases);
        $this->assertCount(1, $plan->rejected);
    }

    #[Test]
    public function every_phrase_is_sent_and_not_only_the_first_ones(): void
    {
        $phrases = array_map(static fn (int $i): array => ['phrase' => "phrase {$i}", 'language' => 'uk'], range(1, 1001));

        $plan = DemandRequestPlan::make($phrases, KeywordSettings::from([]));

        $this->assertSame([1000, 1], array_map(static fn (array $request): int => count($request['keywords']), $plan->requests));
    }

    #[Test]
    public function only_a_fresh_answer_for_the_same_country_and_language_is_reused(): void
    {
        $phrases = [['phrase' => 'fresh', 'language' => 'uk'], ['phrase' => 'old', 'language' => 'uk'], ['phrase' => 'fresh', 'language' => 'ru']];
        $checkedAt = [
            DemandRequestPlan::freshnessKey(2804, 'uk', 'fresh') => now()->subDays(29),
            DemandRequestPlan::freshnessKey(2804, 'uk', 'old') => now()->subDays(31),
        ];

        $plan = DemandRequestPlan::make($phrases, KeywordSettings::from([]), $checkedAt);
        $this->assertSame([['old'], ['fresh']], array_column($plan->requests, 'keywords'));
        $this->assertSame(1, $plan->reused);

        $abroad = DemandRequestPlan::make($phrases, KeywordSettings::from(['country' => 'PL']), $checkedAt);
        $this->assertSame(0, $abroad->reused);
    }
}
