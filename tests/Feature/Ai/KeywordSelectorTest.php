<?php

namespace Tests\Feature\Ai;

use App\Enums\AiKeywordDecision;
use App\Enums\AiKeywordReason;
use App\Services\Ai\Keywords\Demand;
use App\Services\Ai\Keywords\DemandBook;
use App\Services\Ai\Keywords\DemoKeywords;
use App\Services\Ai\Keywords\KeywordProduct;
use App\Services\Ai\Keywords\KeywordResult;
use App\Services\Ai\Keywords\KeywordRow;
use App\Services\Ai\Keywords\KeywordSelector;
use App\Services\Ai\Keywords\KeywordSettings;
use App\Services\Ai\Keywords\Phrase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class KeywordSelectorTest extends TestCase
{
    /** @param array<string, mixed> $settings */
    private function demo(string $product, array $settings = []): KeywordResult
    {
        return app(DemoKeywords::class)->select($product, KeywordSettings::from($settings));
    }

    private function row(KeywordResult $result, string $phrase, string $language = 'uk'): KeywordRow
    {
        return collect($result->rows)->firstOrFail(
            fn (KeywordRow $row): bool => $row->phrase === $phrase && $row->language === $language,
        );
    }

    #[Test]
    public function a_source_that_is_off_does_not_hide_the_phrase_of_another_source(): void
    {
        $product = new KeywordProduct(name: 'Acme Lamp', types: ['lamp'], brands: ['acme'], models: []);
        $candidates = array_map(
            static fn (string $source): array => ['phrase' => 'acme lamp', 'language' => 'uk', 'source' => $source],
            [KeywordSelector::SOURCE_COMPETITORS, 'autocomplete', 'autocomplete'],
        );

        foreach ([$candidates, array_reverse($candidates)] as $order) {
            $result = (new KeywordSelector)->select($product, $order, new DemandBook, KeywordSettings::from(['competitor_phrases' => false]));

            $this->assertCount(1, $result->having(AiKeywordDecision::Selected));
            $this->assertSame([3, 1, 1], [$result->funnel['found'], $result->funnel['unique'], $result->funnel['selected']]);
        }
    }

    #[Test]
    #[DataProvider('decisions')]
    public function each_phrase_gets_a_decision_and_a_reason(string $product, string $phrase, string $language, AiKeywordDecision $decision, AiKeywordReason $reason): void
    {
        $row = $this->row($this->demo($product), $phrase, $language);

        $this->assertSame([$decision, $reason], [$row->decision, $row->reason]);
    }

    /** @return iterable<string, array{string, string, string, AiKeywordDecision, AiKeywordReason}> */
    public static function decisions(): iterable
    {
        [$selected, $faq, $other, $removed] = [AiKeywordDecision::Selected, AiKeywordDecision::Faq, AiKeywordDecision::OtherPage, AiKeywordDecision::Removed];

        yield 'exact model' => ['known_model', 'коляска cybex priam', 'uk', $selected, AiKeywordReason::ExactModel];
        yield 'comparison with another model' => ['known_model', 'cybex priam чи mios', 'uk', $selected, AiKeywordReason::ExactModel];
        yield 'comparison with another brand' => ['known_model', 'cybex priam или bugaboo fox', 'ru', $selected, AiKeywordReason::ExactModel];
        yield 'question' => ['known_model', 'як скласти cybex priam', 'uk', $faq, AiKeywordReason::Question];
        yield 'category phrase' => ['known_model', 'прогулянкова коляска', 'uk', $other, AiKeywordReason::CategoryPage];
        yield 'brand phrase' => ['known_model', 'коляска cybex', 'uk', $other, AiKeywordReason::CategoryPage];
        yield 'another model' => ['known_model', 'коляска cybex mios', 'uk', $removed, AiKeywordReason::ForeignModel];
        yield 'another brand' => ['known_model', 'коляска anex', 'uk', $removed, AiKeywordReason::ForeignBrand];
        yield 'excluded word' => ['known_model', 'cybex priam ремонт', 'uk', $removed, AiKeywordReason::StopWord];
        yield 'phone number' => ['known_model', '+380 44 123 45 67 cybex priam', 'ru', $removed, AiKeywordReason::Noise];
        yield 'zero demand' => ['known_model', 'cybex priam дощовик', 'uk', $removed, AiKeywordReason::ZeroDemand];
        yield 'low demand' => ['known_model', 'cybex priam колір хакі', 'uk', $removed, AiKeywordReason::LowDemand];
        yield 'no data is not zero' => ['known_model', 'cybex priam люлька', 'uk', $selected, AiKeywordReason::KeptWithoutDemand];
        yield 'not checked is not zero' => ['known_model', 'cybex priam rose gold рама', 'uk', $selected, AiKeywordReason::KeptWithoutDemand];
        yield 'error is not zero' => ['no_brand', 'деревянный стульчик для кормления', 'ru', $selected, AiKeywordReason::KeptWithoutDemand];
        yield 'model written apart' => ['new_model', 'joolz aer 2', 'uk', $selected, AiKeywordReason::KeptWithoutDemand];
        yield 'another variant' => ['variant', 'автокрісло cybex sirona бежеве', 'uk', $other, AiKeywordReason::OtherVariant];
        yield 'no brand is not a reason to remove' => ['no_brand', "дерев'яний стільчик для годування", 'uk', $selected, AiKeywordReason::TypeOfProduct];
        yield 'unrelated' => ['no_brand', 'скатертина на стіл', 'uk', $removed, AiKeywordReason::Irrelevant];
        yield 'category without a dictionary' => ['other_category', 'кавомашина philips lattego', 'uk', $selected, AiKeywordReason::ExactModel];
    }

    #[Test]
    public function a_new_model_without_any_demand_still_gets_phrases_and_a_main_phrase(): void
    {
        $result = $this->demo('new_model');

        $this->assertSame(0, $result->measured);
        $this->assertGreaterThan(0, $result->funnel['selected']);
        $this->assertSame(['uk' => 'коляска joolz aer2', 'ru' => 'коляска joolz aer2'], $result->mainPhrases);
    }

    #[Test]
    public function rejected_phrases_are_not_returned_when_too_few_are_left(): void
    {
        $result = $this->demo('known_model', ['min_demand' => 100_000]);

        $this->assertSame(
            [AiKeywordReason::KeptWithoutDemand],
            array_values(array_unique(array_map(fn (KeywordRow $row) => $row->reason, $result->having(AiKeywordDecision::Selected)), SORT_REGULAR)),
        );
        $this->assertNull($result->mainPhrases['ru']);
    }

    #[Test]
    public function the_same_main_phrase_of_a_variant_or_a_category_is_a_warning_and_not_a_ban(): void
    {
        foreach (['variant' => 'variant', 'no_brand' => 'category'] as $product => $relation) {
            $result = $this->demo($product);

            $this->assertSame([$relation], array_column($result->conflicts, 'relation'));
            $this->assertSame($result->conflicts[0]['phrase'], $result->mainPhrases['uk']);
        }
    }

    #[Test]
    public function settings_change_the_result(): void
    {
        $this->assertSame(AiKeywordDecision::Selected, $this->row($this->demo('known_model', ['use_category_phrases' => true]), 'прогулянкова коляска')->decision);
        $this->assertSame(AiKeywordDecision::Selected, $this->row($this->demo('known_model', ['intents' => ['learn']]), 'як скласти cybex priam')->decision);
        $this->assertSame(AiKeywordReason::IntentOff, $this->row($this->demo('known_model', ['intents' => ['buy']]), 'cybex priam чи mios')->reason);
        $this->assertSame(AiKeywordReason::LanguageOff, $this->row($this->demo('known_model', ['languages' => ['uk']]), 'сайбекс приам', 'ru')->reason);
        $this->assertSame(AiKeywordReason::Exception, $this->row($this->demo('known_model', ['always_keep' => ['коляска anex']]), 'коляска anex')->reason);
        $this->assertSame(AiKeywordReason::SourceOff, $this->row($this->demo('known_model', ['competitor_phrases' => false]), 'cybex priam люлька')->reason);
        $this->assertSame('коляска cybex priam купити', $this->row($this->demo('known_model', ['merge_similar' => false]), 'коляска cybex priam купити')->group);
        $this->assertSame('коляска cybex priam', $this->row($this->demo('known_model'), 'коляска cybex priam купити')->group);
    }

    #[Test]
    public function the_brand_of_the_product_is_never_foreign(): void
    {
        $result = (new KeywordSelector)->select(
            new KeywordProduct('Lamp Acme', ['lamp'], brands: ['Acme'], otherBrands: ['ACME']),
            [['phrase' => 'acme lamp', 'language' => 'en', 'source' => 'autocomplete']],
            new DemandBook,
            KeywordSettings::from(['languages' => ['en'], 'foreign_brands' => ['acme']]),
        );

        $this->assertSame(1, $result->funnel['selected']);
    }

    #[Test]
    public function a_product_without_any_phrase_does_not_break_the_process(): void
    {
        $book = new DemandBook;
        $book->put(2804, 'uk', 'лампа', Demand::measured(0));
        $result = (new KeywordSelector)->select(
            new KeywordProduct('Лампа', ['лампа']),
            [['phrase' => 'лампа', 'language' => 'uk', 'source' => 'autocomplete']],
            $book,
            KeywordSettings::from([]),
        );

        $this->assertSame(['uk' => null, 'ru' => null], $result->mainPhrases);
        $this->assertSame(0, $result->funnel['selected']);
    }

    #[Test]
    public function words_are_compared_whole_and_in_any_form(): void
    {
        $this->assertTrue(Phrase::of('ремонту колясок')->containsForm('ремонт'));
        $this->assertTrue(Phrase::of('Стільчик Б/У')->contains('бу'));
        $this->assertFalse(Phrase::of('бутик колясок')->contains('бу'));
        $this->assertFalse(Phrase::of('minimal table')->contains('mini'));
        $this->assertTrue(Phrase::of('дерев’яний стіл')->contains("дерев'яний"));
    }
}
