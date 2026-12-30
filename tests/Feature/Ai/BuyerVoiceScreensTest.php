<?php

namespace Tests\Feature\Ai;

use App\Enums\AiFailure;
use App\Enums\AttributeDataType;
use App\Enums\AttributeScope;
use App\Enums\BuyerVoiceDoubt;
use App\Enums\BuyerVoiceMode;
use App\Enums\BuyerVoiceSearch;
use App\Enums\BuyerVoiceState;
use App\Enums\BuyerVoiceStatus;
use App\Enums\BuyerVoiceTopic;
use App\Enums\FieldObjectType;
use App\Enums\LocalizedProductField;
use App\Filament\Pages\Ai\ManageQuestions;
use App\Filament\Pages\Ai\ManageReviews;
use App\Filament\Resources\ProductResource\Pages\CreateProduct;
use App\Filament\Resources\ProductResource\Pages\EditProduct;
use App\Filament\Resources\ProductResource\Pages\ListProducts;
use App\Jobs\Ai\PrepareBuyerVoiceJob;
use App\Livewire\BuyerVoice\BuyerFaqPanel;
use App\Livewire\BuyerVoice\BuyerSummaryPanel;
use App\Models\AiProcessVersion;
use App\Models\Brand;
use App\Models\BuyerVoiceDecision;
use App\Models\BuyerVoiceInsight;
use App\Models\BuyerVoiceLookup;
use App\Models\BuyerVoiceQuestions;
use App\Models\FieldBinding;
use App\Models\Product;
use App\Models\ProductContentSetting;
use App\Models\User;
use App\Services\Ai\BuyerVoice\BuyerVoiceAnalyst;
use App\Services\Ai\BuyerVoice\BuyerVoiceDecisions;
use App\Services\Ai\BuyerVoice\BuyerVoiceReader;
use App\Services\Ai\BuyerVoice\BuyerVoiceTexts;
use App\Services\Ai\BuyerVoice\BuyerVoiceTrial;
use App\Services\Ai\BuyerVoice\ProductQuestions;
use App\Services\Ai\BuyerVoice\QuestionSettings;
use App\Services\Ai\BuyerVoice\ReviewSettings;
use App\Services\Ai\BuyerVoice\ReviewSummary;
use App\Services\Ai\Process\ProcessVersions;
use App\Services\Fields\CreateFieldData;
use App\Services\Fields\FieldDefinitionMutationService;
use App\Services\Fields\GovernedDynamicFieldValueWriter;
use App\Support\Fields\FieldAssignmentLevel;
use App\Support\Workspace\WorkspacePermissions;
use Database\Seeders\FieldDefinitionSeeder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/** Rules, decisions and the automation on collected data of a shop of tools. No request leaves the platform here. */
final class BuyerVoiceScreensTest extends AiTestCase
{
    private User $seller;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(FieldDefinitionSeeder::class);
        $this->workspace->update(['content_primary_locale' => 'uk', 'content_locales' => ['uk', 'en']]);
        $this->seller = $this->staff([WorkspacePermissions::MANAGE_PRODUCTS, WorkspacePermissions::MANAGE_CONNECTOR_ACCOUNTS]);
        app(FieldDefinitionMutationService::class)->create($this->owner, $this->workspace, new CreateFieldData(
            AttributeScope::WorkspaceCustom, 'c_weight', ['uk' => 'Вага, кг', 'en' => 'Weight, kg'], AttributeDataType::Decimal, FieldAssignmentLevel::Product, 'characteristics', null, true,
        ));
    }

    #[Test]
    public function the_shop_decides_what_is_enough_and_never_less_than_the_platform(): void
    {
        $this->collected([self::theme('Потужний', 5), self::theme('Легкий', 3), self::theme('Гучний', 3, isLike: false), self::theme('Гарний', 2)]);

        $this->assertSame(['Потужний', 'Легкий', 'Гучний'], $this->shown([]));
        $this->assertSame(['Потужний'], $this->shown(['min_repeats' => 4]));
        $this->assertSame(['Потужний', 'Легкий', 'Гучний'], $this->shown(['min_repeats' => 1]), 'One voice is not an opinion of buyers.');
        $this->assertSame(['Потужний', 'Гучний'], $this->shown(['skip_words' => ['легка']]), 'A word is found in any form.');
        $this->assertSame('few_reviews', $this->summary(['min_reviews' => 30])->obstacle());
        $this->assertSame('one_shop', $this->summary(['min_shops' => 9])->obstacle());
        $this->assertSame('outside_off', $this->summary(['outside' => false])->obstacle());
        $this->assertSame('only_praise', $this->summary(['min_repeats' => 4])->obstacle(), 'A named fault is not hidden behind praise.');
    }

    #[Test]
    public function the_look_of_the_summary_follows_the_settings(): void
    {
        $this->collected([self::theme('Потужний', 5), self::theme('Гучний', 3, isLike: false)]);

        $html = $this->summary([])->html('uk');
        $this->assertStringStartsWith('<p>Покупці найчастіше відзначають: потужний. Серед недоліків: гучний.</p><h3>', $html);
        $this->assertStringContainsString('Потужний (згадок: 5)', $html);
        $this->assertStringContainsString('ШІ', $html);
        $turned = $this->summary(['blocks' => ['list', 'short'], 'show_counts' => false])->html('uk');
        $this->assertStringStartsWith('<h3>', $turned);
        $this->assertStringNotContainsString('згадок', $turned);
        $this->assertStringNotContainsString('<h3>', $this->summary(['blocks' => ['short']])->html('uk'));
    }

    #[Test]
    public function a_danger_waits_for_a_person_whatever_the_settings_and_one_decision_is_enough_for_its_topic(): void
    {
        $this->collected([self::theme('Потужний', 5), self::theme('Іскрить', 3, isLike: false, topic: BuyerVoiceTopic::Electricity)]);
        $this->collected([self::theme('Міцний', 4), self::theme('Бʼє струмом', 6, isLike: false, topic: BuyerVoiceTopic::Electricity)], 'DTW 190');
        foreach ([[], ['min_repeats' => 50], ['skip_words' => ['іскрить']]] as $settings) {
            $this->assertCount(1, $this->summary($settings)->having(BuyerVoiceStatus::Asks), 'Neither a higher number nor a word hides a danger.');
        }

        Livewire::actingAs($this->seller)->withQueryParams(['tab' => 'test'])->test(ManageReviews::class)
            ->assertSee(__('buyer_voice.topic.electricity'))
            ->callAction('hideTopic', [], ['subject' => 'topic:electricity'])
            ->assertNotified(__('buyer_voice.trial.notifications.decided'));

        $this->assertSame(1, BuyerVoiceDecision::withoutWorkspaceScope()->count());
        foreach (['makita|dhp 486#дриль', 'makita|dtw 190#дриль'] as $model) {
            $this->assertCount(1, $this->summary([], $model)->having(BuyerVoiceStatus::Hidden));
            $this->assertSame('only_praise', $this->summary([], $model)->obstacle());
        }
        // The danger stays in sight of the shop, whoever has decided what buyers see.
        Livewire::actingAs($this->seller)->withQueryParams(['tab' => 'test'])->test(ManageReviews::class)
            ->assertSee(__('buyer_voice.topics.hidden'))->assertSee(__('ai.reviews.topic_count', ['count' => 2]));
        $this->assertFalse(method_exists(BuyerSummaryPanel::class, 'hideTopic'), 'One card never decides for all products.');
        $other = $this->otherWorkspace();
        $this->assertSame([], app(BuyerVoiceReader::class)->decisions($other)->all());
        $this->assertSame([], app(BuyerVoiceReader::class)->summaries($other, ReviewSettings::from([])));
    }

    #[Test]
    public function a_decision_survives_a_new_analysis_and_is_never_lost_in_silence(): void
    {
        $product = $this->collected([self::theme('Потужний', 5), self::theme('Гучний', 3, isLike: false)]);
        $key = $this->summary([])->having(BuyerVoiceStatus::Shown)[1]['key'];
        $panel = Livewire::actingAs($this->seller)->test(BuyerSummaryPanel::class, ['productId' => $product->id])
            ->call('edit', $key)->set('text', 'Трохи шумить')->set('short', 'шум')->call('save')->assertHasNoErrors();
        $this->assertSame(['Потужний', 'Трохи шумить'], $this->shown([]));
        $this->assertSame([], $product->fresh()->buyer_summary_translations, 'Nobody has accepted the text yet.');
        $panel->call('accept');
        $this->assertStringContainsString('Трохи шумить', $product->fresh()->buyer_summary_translations['uk']);

        // Other words, the same reviews.
        $insight = BuyerVoiceInsight::withoutWorkspaceScope()->sole();
        $insight->update(['themes' => [self::theme('Потужний', 5), ['texts' => ['uk' => 'Шумний', 'en' => 'Noisy']] + self::theme('Гучний', 4, isLike: false)]]);
        $this->assertSame(['Потужний', 'Трохи шумить'], $this->shown([]));

        $insight->update(['themes' => [self::theme('Потужний', 5), self::theme('Важкий', 4, isLike: false)]]);
        $this->assertTrue($this->summary([])->needsPerson());
        $text = $product->fresh()->buyer_summary_translations;
        app(BuyerVoiceTexts::class)->fill($this->workspace, $product->id);
        $this->assertSame($text, $product->fresh()->buyer_summary_translations, 'The text a person has corrected stays until the person looks.');
        Livewire::actingAs($this->seller)->test(BuyerSummaryPanel::class, ['productId' => $product->id])
            ->assertSee(__('buyer_voice.panel.lost'))->assertSee('Трохи шумить')
            ->call('forgetLost')->assertDontSee(__('buyer_voice.panel.lost'));
        $this->assertFalse($this->summary([])->needsPerson());
    }

    #[Test]
    public function an_answer_follows_its_characteristic_without_ai(): void
    {
        $product = $this->collected([], items: [self::item('Скільки важить дриль?', ['c_weight'], ['uk' => 'Дриль важить {c_weight} кг.', 'en' => 'The drill weighs {c_weight} kg.'])]);
        $this->fill($product, 'c_weight', '1.5');
        $this->assertSame(['uk' => 'Дриль важить 1,5 кг.', 'en' => 'The drill weighs 1.5 kg.'], $this->answers($product));
        app(BuyerVoiceTexts::class)->accept($this->workspace, $product->id, LocalizedProductField::Faq, $this->seller);
        $this->artisan('buyer-voice:refresh')->assertSuccessful();

        $this->fill($product, 'c_weight', '2.1');
        $this->assertTrue(BuyerVoiceQuestions::withoutWorkspaceScope()->sole()->is_stale);
        $this->artisan('buyer-voice:refresh')->assertSuccessful();
        $this->assertSame('<h3>Скільки важить дриль?</h3><p>Дриль важить 2,1 кг.</p>', $product->fresh()->faq_translations['uk']);
        $this->assertFalse(BuyerVoiceQuestions::withoutWorkspaceScope()->sole()->is_stale);

        $this->fill($product, 'c_weight', null);
        $this->artisan('buyer-voice:refresh')->assertSuccessful();
        $this->assertSame([], $product->fresh()->faq_translations, 'Without the characteristic there is no answer.');
        $this->assertSame('Вага, кг: 2,1.', $this->answers($product, ['full_sentence' => false], '2.1')['uk']);
    }

    #[Test]
    public function the_staff_adds_corrects_orders_and_hides_questions(): void
    {
        $product = $this->collected([], items: [self::item('Скільки важить?', ['c_weight']), self::item('Чи не гріється корпус?', ['material'], topic: BuyerVoiceTopic::Heat), self::item('Яка ціна?', [])]);
        $this->fill($product, 'c_weight', '1.5');
        $this->fill($product, 'material', 'Сталь');

        $ids = array_column(array_map(static fn (array $item): array => ['id' => $item['id'], 'question' => $item['question']['uk']], BuyerVoiceQuestions::withoutWorkspaceScope()->sole()->items), 'id', 'question');
        $panel = Livewire::actingAs($this->seller)->test(BuyerFaqPanel::class, ['productId' => $product->id])
            ->assertSee(mb_strtolower(__('buyer_voice.topic.heat')))
            ->call('edit', BuyerFaqPanel::ADDED)->set('question', 'Чи є кейс?')->set('answer', 'Так, у комплекті.')->call('save')->assertHasNoErrors()
            ->call('accept');
        $this->assertSame('<h3>Скільки важить?</h3><p>Вага, кг: 1,5.</p><h3>Чи є кейс?</h3><p>Так, у комплекті.</p>', $product->fresh()->faq_translations['uk'], 'Heat waits for a person, a price is not a question about the product.');

        $own = BuyerVoiceQuestions::withoutWorkspaceScope()->sole()->edits['own'][0]['key'];
        $panel->call('move', $own, -1);
        $this->assertStringStartsWith('<h3>Чи є кейс?</h3>', $product->fresh()->faq_translations['uk']);
        $panel->call('decide', $ids['Чи не гріється корпус?'], true);
        $this->assertStringContainsString('Матеріал: Сталь.', $product->fresh()->faq_translations['uk']);
        $panel->call('decide', $own, false);
        $this->assertStringNotContainsString('кейс', $product->fresh()->faq_translations['uk']);
        $panel->call('edit', $ids['Скільки важить?'])->set('answer', 'Півтора кілограма.')->call('save');
        $this->fill($product, 'c_weight', '3');
        $this->artisan('buyer-voice:refresh');
        $this->assertStringNotContainsString('Півтора кілограма.', $product->fresh()->faq_translations['uk'], 'Buyers do not read an answer for a value that has changed.');
        $panel->call('look')->assertSee(__('buyer_voice.panel.outdated', ['field' => 'Вага, кг']))->assertSee('Вага, кг: 3.')
            ->call('keepAnswer', $ids['Скільки важить?'], 'uk');
        $this->assertStringContainsString('Півтора кілограма.', $product->fresh()->faq_translations['uk'], 'The person has looked at it.');
        $panel->call('followFact', $ids['Скільки важить?'], 'uk');
        $this->assertStringContainsString('Вага, кг: 3.', $product->fresh()->faq_translations['uk']);
    }

    #[Test]
    public function a_question_can_be_written_before_anything_was_collected(): void
    {
        $product = $this->product('NEW 1');
        Livewire::actingAs($this->seller)->test(BuyerFaqPanel::class, ['productId' => $product->id])
            ->assertSee(__('buyer_voice.panel.no_questions'))
            ->call('edit', BuyerFaqPanel::ADDED)->set('question', 'Чи є кейс?')->set('answer', 'Так.')->call('save')->assertHasNoErrors()
            ->call('accept');
        $this->assertSame('<h3>Чи є кейс?</h3><p>Так.</p>', $product->fresh()->faq_translations['uk']);
    }

    #[Test]
    public function the_cross_hides_every_question_and_an_own_one_is_deleted_only_on_purpose(): void
    {
        $product = $this->product('OWN 1');
        $panel = Livewire::actingAs($this->seller)->test(BuyerFaqPanel::class, ['productId' => $product->id])
            ->call('edit', BuyerFaqPanel::ADDED)->set('question', 'Чи є кейс?')->set('answer', 'Так.')->call('save')->call('accept');
        $key = $this->questions($product)->items[0]['key'];

        $panel->call('decide', $key, false)->assertSee(__('buyer_voice.panel.back'))->assertSee(__('buyer_voice.panel.delete'));
        $this->assertSame([], $product->fresh()->faq_translations);
        $panel->call('forget', $key);
        $this->assertSame('Так.', $this->questions($product)->having(BuyerVoiceStatus::Shown)[0]['answer']['uk'], 'The work of a person comes back.');

        $panel->call('decide', $key, false)->call('delete', $key)->assertDontSee('Чи є кейс?');
        $this->assertSame([], $this->questions($product)->items);
    }

    #[Test]
    public function a_question_of_the_analysis_is_never_deleted(): void
    {
        $product = $this->collected([], items: [self::item('Скільки важить?', ['c_weight'])]);
        Livewire::actingAs($this->seller)->test(BuyerFaqPanel::class, ['productId' => $product->id])
            ->call('delete', $this->questions($product)->items[0]['key'])->assertNotFound();
    }

    #[Test]
    public function every_language_of_an_answer_is_confirmed_and_given_back_on_its_own(): void
    {
        $product = $this->collected([], items: [self::item('Скільки важить?', ['c_weight'], ['uk' => 'Важить {c_weight} кг.', 'en' => 'It weighs {c_weight} kg.'])]);
        $this->fill($product, 'c_weight', '1.5');
        $key = $this->questions($product)->items[0]['key'];
        $panel = Livewire::actingAs($this->seller)->test(BuyerFaqPanel::class, ['productId' => $product->id])
            ->call('edit', $key)->set('answer', 'Півтора.')->call('save');
        // Only Ukrainian is written by a person: English goes on following the characteristic.
        $this->fill($product, 'c_weight', '2');
        $this->assertSame(['', '<h3>en Скільки важить?</h3><p>It weighs 2 kg.</p>'], [$this->questions($product)->html('uk'), $this->questions($product)->html('en')]);

        $panel->call('choose', 'en')->call('edit', $key)->set('answer', 'Two kilos.')->call('save');
        $this->assertSame(['uk'], $this->questions($product)->items[0]['outdated'], 'Writing in English does not confirm Ukrainian.');
        $this->fill($product, 'c_weight', '3');
        $this->assertSame(['uk', 'en'], array_values(array_intersect(['uk', 'en'], $this->questions($product)->items[0]['outdated'])));

        $panel->call('followFact', $key, 'uk');
        $item = $this->questions($product)->items[0];
        $this->assertSame(['Важить 3 кг.', 'Two kilos.', ['en']], [$item['answer']['uk'], $item['answer']['en'], $item['outdated']]);
        $panel->call('keepAnswer', $key, 'en');
        $this->assertSame([['en'], []], [$this->questions($product)->items[0]['written'], $this->questions($product)->items[0]['outdated']]);
    }

    #[Test]
    public function every_language_of_a_statement_is_given_back_on_its_own(): void
    {
        $product = $this->collected([self::theme('Потужний', 5), self::theme('Гучний', 3, isLike: false)]);
        $statement = fn (): array => $this->summary([])->statements[0];
        $key = $statement()['key'];
        $panel = Livewire::actingAs($this->seller)->test(BuyerSummaryPanel::class, ['productId' => $product->id])
            ->call('edit', $key)->set('text', 'Дуже потужний')->set('short', 'велика потужність')->call('save');
        $this->assertSame(['uk'], array_keys($statement()['written']['texts']), 'The other languages are not taken for words of the person.');
        $panel->call('choose', 'en')->call('edit', $key)->set('text', 'Very strong')->call('save')
            ->call('choose', 'uk')->call('forgetText', $key);
        $this->assertSame(['Потужний', 'Very strong'], [$statement()['texts']['uk'], $statement()['texts']['en']]);

        $panel->call('decide', $key, false)->call('decide', $key, true);
        $this->assertSame('Very strong', $statement()['texts']['en'], 'Hiding and bringing back keeps the words.');
    }

    #[Test]
    public function a_question_without_an_answer_reaches_buyers_in_no_language_until_it_has_one(): void
    {
        $product = $this->collected([], items: [
            self::item('Скільки важить?', ['c_weight']),
            self::item('Чи є кейс?', [], missing: 'Кейс'),
            self::item('Чи не гріється корпус?', ['material'], topic: BuyerVoiceTopic::Heat),
        ]);
        $this->fill($product, 'material', 'Сталь');
        [$weight, $case, $heat] = array_column($this->questions($product)->items, 'key');
        $panel = Livewire::actingAs($this->seller)->test(BuyerFaqPanel::class, ['productId' => $product->id])
            ->call('edit', BuyerFaqPanel::ADDED)->set('question', 'Чи є ремінь?')->call('save')->call('accept');
        $all = fn (): array => array_map($this->questions($product)->html(...), ['uk', 'en']);
        $this->assertSame(['', ''], $all());
        $this->assertSame([], $product->fresh()->faq_translations ?? []);

        $this->fill($product, 'c_weight', '1.5');
        $this->assertSame(['<h3>Скільки важить?</h3><p>Вага, кг: 1,5.</p>', '<h3>en Скільки важить?</h3><p>Weight, kg: 1.5.</p>'], $all());
        $panel->call('edit', $case)->set('answer', 'Так, у комплекті.')->call('save');
        $this->assertStringContainsString('Так, у комплекті.', $all()[0]);
        $this->assertStringNotContainsString('кейс', $all()[1], 'An answer in one language is not an answer in another.');
        $this->assertStringNotContainsString('гріється', implode($all()), 'A danger waits for a person.');
    }

    #[Test]
    public function the_automation_stops_when_most_of_what_was_checked_has_changed(): void
    {
        $trial = fn (): BuyerVoiceTrial => BuyerVoiceTrial::ofReviews(ReviewSettings::from([]), app(BuyerVoiceReader::class)->summaries($this->workspace, ReviewSettings::from([])));
        foreach (range(1, 24) as $number) {
            $this->collected([self::theme('Потужний', 5), self::theme('Гучний', 3, isLike: false)], 'M '.$number);
        }
        foreach (app(BuyerVoiceReader::class)->summaries($this->workspace, ReviewSettings::from([])) as $summary) {
            app(BuyerVoiceDecisions::class)->check($summary, [], []);
        }
        $this->assertSame([24, true], [$trial()->checked, $trial()->isWithinLimits()]);

        $change = static fn (int $count) => BuyerVoiceInsight::withoutWorkspaceScope()->orderBy('model_key')->limit($count)->get()
            ->each(static fn (BuyerVoiceInsight $insight) => $insight->update(['themes' => [...$insight->themes, self::theme('Легкий', 3)]]));
        $change(12);
        $this->assertSame([12, true], [$trial()->checked, $trial()->isWithinLimits()]);
        $change(13);
        $this->assertSame([11, false], [$trial()->checked, $trial()->isWithinLimits()], 'Eleven checks are enough to go on, but they are not most of the 24.');
    }

    #[Test]
    public function questions_are_dragged_without_moving_those_that_are_not_shown(): void
    {
        $product = $this->collected([], items: [self::item('Скільки важить?', ['c_weight']), self::item('Який момент?', [], missing: 'Момент'), self::item('Який корпус?', ['material'])]);
        $this->fill($product, 'c_weight', '1.5');
        $this->fill($product, 'material', 'Сталь');
        [$weight, $torque, $body] = array_column(BuyerVoiceQuestions::withoutWorkspaceScope()->sole()->items, 'id');
        Livewire::actingAs($this->seller)->test(BuyerFaqPanel::class, ['productId' => $product->id])->call('reorder', [$body, $weight, 'unknown']);

        $this->assertSame([$body, $torque, $weight], array_column(app(BuyerVoiceReader::class)->question($this->workspace, $product->id)->items, 'key'));
    }

    #[Test]
    public function only_a_person_who_may_change_products_of_the_shop_opens_a_panel(): void
    {
        $product = $this->collected([self::theme('Потужний', 5)]);
        Livewire::actingAs($this->manager)->test(BuyerSummaryPanel::class, ['productId' => $product->id])->assertForbidden();
        $foreign = Product::withoutWorkspaceScope()->create(['workspace_id' => $this->otherWorkspace()->id, 'sku' => 'F-1', 'name' => 'Foreign']);
        $this->expectException(ModelNotFoundException::class);
        Livewire::actingAs($this->seller)->test(BuyerFaqPanel::class, ['productId' => $foreign->id]);
    }

    #[Test]
    public function the_automation_starts_only_inside_the_limits_and_stops_by_itself(): void
    {
        $products = [];
        for ($number = 1; $number <= 10; $number++) {
            $products[] = $this->collected([self::theme('Потужний', 5), self::theme('Гучний', 3, isLike: false)], 'M '.$number);
        }
        $page = fn () => Livewire::actingAs($this->seller)->withQueryParams(['tab' => 'test'])->test(ManageReviews::class);
        $page()->assertActionDisabled('startAutomation');
        // A forged form cannot switch it on either.
        $page()->set('data.mode', 'auto')->callAction('saveDraft');
        $this->assertNotSame('auto', ProcessVersions::of(ReviewSettings::class)->settings($this->workspace)['mode']);
        AiProcessVersion::query()->delete();

        for ($number = 1; $number <= 10; $number++) {
            $page()->callAction('checkNext')->assertHasActionErrors();
            $page()->mountAction('checkNext')->tap(fn ($screen) => $screen->setActionData(['verdict' => array_map(static fn (): string => 'ok', $screen->get('mountedActions.0.data.verdict'))]))
                ->callMountedAction()->assertHasNoActionErrors();
        }
        $page()->assertActionHidden('checkNext')->assertActionEnabled('startAutomation')->callAction('startAutomation');
        $this->assertSame(BuyerVoiceMode::Auto, ReviewSettings::inForce($this->workspace)->mode);
        $this->assertTrue(BuyerVoiceTrial::isAutomatic($this->workspace, ReviewSettings::PROCESS));
        $this->assertFalse(BuyerVoiceTrial::isAutomatic($this->workspace, QuestionSettings::PROCESS), 'The two processes are switched on apart.');

        ProductContentSetting::withoutWorkspaceScope()->create(['workspace_id' => $this->workspace->id, 'product_id' => $products[4]->id, 'rules' => ['buyer_summary' => 'off']]);
        BuyerVoiceQuestions::withoutWorkspaceScope()->update(['started_by' => $this->seller->id]);
        $this->artisan('buyer-voice:refresh')->assertSuccessful();
        $this->assertStringContainsString('Потужний', $products[3]->fresh()->buyer_summary_translations['uk']);
        $this->assertEmpty($products[4]->fresh()->buyer_summary_translations['uk'] ?? null, 'Switched off for this product.');

        // Other rules show a statement nobody has checked, so the check has to go on before texts do.
        $this->assertSame(10, BuyerVoiceTrial::ofReviews(ReviewSettings::inForce($this->workspace), app(BuyerVoiceReader::class)->summaries($this->workspace, ReviewSettings::inForce($this->workspace)))->checked);
        BuyerVoiceInsight::withoutWorkspaceScope()->get()->each(static fn (BuyerVoiceInsight $insight) => $insight->update(['themes' => [...$insight->themes, self::theme('Легкий', 3)]]));
        $this->assertCount(10, BuyerVoiceTrial::ofReviews(ReviewSettings::inForce($this->workspace), app(BuyerVoiceReader::class)->summaries($this->workspace, ReviewSettings::inForce($this->workspace)))->unchecked);

        // The same question in other words is not what a person has checked.
        $product = $this->collected([], 'WORDS 1', [self::item('Скільки важить?', ['c_weight'], ['uk' => 'Важить {c_weight} кг.', 'en' => 'It weighs {c_weight} kg.'])]);
        $this->fill($product, 'c_weight', '1.5');
        app(BuyerVoiceDecisions::class)->check($this->questions($product), [], []);
        $this->assertSame([], BuyerVoiceDecisions::unseen($this->questions($product)));
        $this->fill($product, 'c_weight', '2');
        $this->assertSame([], BuyerVoiceDecisions::unseen($this->questions($product)), 'A new value needs no new check.');
        $work = BuyerVoiceQuestions::withoutWorkspaceScope()->where('product_id', $product->id)->sole();
        $items = $work->items;
        $items[0]['sentence']['uk'] = 'Вага пристрою {c_weight} кг.';
        $work->update(['items' => $items]);
        $this->assertCount(1, BuyerVoiceDecisions::unseen($this->questions($product)));

        // One mistake in twenty statements is five percent.
        $key = $this->summary([], 'makita|m 1#дриль')->having(BuyerVoiceStatus::Shown)[0]['key'];
        Livewire::actingAs($this->seller)->test(BuyerSummaryPanel::class, ['productId' => $products[0]->id])->call('reportError', $key);
        $this->assertFalse(BuyerVoiceTrial::isAutomatic($this->workspace, ReviewSettings::PROCESS));
        $page()->assertSee(__('buyer_voice.trial.state.stopped'));
        $this->assertStringContainsString('Потужний', $products[3]->fresh()->buyer_summary_translations['uk'], 'Texts that are in cards stay.');
    }

    #[Test]
    public function a_missed_danger_is_enough_to_refuse_the_automation(): void
    {
        for ($number = 1; $number <= 10; $number++) {
            $this->collected([self::theme('Потужний', 5)], 'M '.$number);
        }
        BuyerVoiceInsight::withoutWorkspaceScope()->get()->each->update(['checked' => ['seen' => range(1, 100), 'errors' => [], 'safety' => []]]);
        BuyerVoiceInsight::withoutWorkspaceScope()->first()->update(['checked' => ['seen' => range(1, 100), 'errors' => [], 'safety' => ['x']]]);

        Livewire::actingAs($this->seller)->withQueryParams(['tab' => 'test'])->test(ManageReviews::class)->assertActionDisabled('startAutomation');
    }

    #[Test]
    public function the_settings_screen_shows_what_a_change_takes_away_before_it_is_published(): void
    {
        $this->collected([self::theme('Потужний', 5), self::theme('Легкий', 3), self::theme('Гучний', 5, isLike: false)]);
        $page = Livewire::actingAs($this->seller)->test(ManageReviews::class)->assertSee('Легкий')->set('data.min_repeats', 4);

        $page->assertSee(__('ai.reviews.why.few', ['count' => 3, 'least' => 4]))->set('tab', 'test')->assertSee(__('ai.reviews.compare.title'));
        $this->assertSame(['Потужний', 'Легкий', 'Гучний'], array_column(array_column(app(BuyerVoiceReader::class)->summary($this->workspace, 'makita|dhp 486#дриль')->having(BuyerVoiceStatus::Shown), 'texts'), 'uk'), 'A draft changes nothing in force.');
        $page->set('data.min_repeats', 2)->callAction('saveDraft')->assertHasFormErrors(['min_repeats']);
    }

    #[Test]
    #[DataProvider('pages')]
    public function every_tab_opens_with_and_without_collected_data(string $page): void
    {
        foreach ([false, true] as $hasData) {
            if ($hasData) {
                $this->collected([self::theme('Потужний', 5), self::theme('Іскрить', 3, isLike: false, topic: BuyerVoiceTopic::Electricity)], items: [self::item('Скільки важить?', ['c_weight']), self::item('Який момент?', [], missing: 'Момент')]);
            }
            foreach (['settings', 'test', 'versions'] as $tab) {
                foreach (['workspace', 'platform'] as $level) {
                    Livewire::actingAs($this->owner)->withQueryParams(['tab' => $tab, 'level' => $level])->test($page)
                        ->assertSuccessful()->assertDontSee('buyer_voice.')->assertDontSee('ai.reviews.')->assertDontSee('ai.questions.');
                }
            }
        }
    }

    /** @return array<string, array{class-string}> */
    public static function pages(): array
    {
        return ['reviews' => [ManageReviews::class], 'questions' => [ManageQuestions::class]];
    }

    #[Test]
    public function one_missing_characteristic_is_filled_for_all_products_at_once(): void
    {
        $products = array_map(fn (int $number): Product => $this->collected([], 'M '.$number, [self::item('Скільки важить?', ['c_weight'], ['uk' => 'Важить {c_weight} кг.', 'en' => 'It weighs {c_weight} kg.'])]), [1, 2, 3]);
        app(BuyerVoiceTexts::class)->accept($this->workspace, $products[0]->id, LocalizedProductField::Faq, $this->seller);

        Livewire::actingAs($this->seller)->withQueryParams(['tab' => 'test'])->test(ManageQuestions::class)
            ->assertSee(__('ai.questions.fill.title'))->assertSee('Вага, кг')
            ->callAction('fillFact', ['values' => [$products[0]->id => '1.5', $products[1]->id => '2']], ['code' => 'c_weight'])
            ->assertHasNoActionErrors()
            ->assertNotified(__('ai.questions.fill.saved', ['count' => 2]));
        $this->assertSame('Важить 1,5 кг.', $this->answers($products[0])['uk']);

        Livewire::actingAs($this->seller)->test(BuyerFaqPanel::class, ['productId' => $products[2]->id])
            ->set('values.c_weight', 'багато')->call('fillFact', 'c_weight')->assertHasErrors('values.c_weight')
            ->set('values.c_weight', '3,5')->call('fillFact', 'c_weight')->assertHasNoErrors();
        $this->assertSame('Важить 3,5 кг.', $this->answers($products[2])['uk']);
    }

    #[Test]
    public function the_window_before_the_start_names_the_price_and_sends_nothing(): void
    {
        Queue::fake();
        $this->budget('10');
        $this->aiModel();
        $product = $this->collected([self::theme('Потужний', 5)]);
        $new = $this->product('DTW 190');
        Livewire::actingAs($this->seller)->test(ListProducts::class)
            ->mountTableBulkAction('write_texts', [$product, $new])
            ->fillForm(['rules' => ['buyer_voice']])
            ->assertMountedActionModalSee([__('buyer_voice.launch.models'), __('buyer_voice.launch.cost_hint')]);
        Queue::assertNothingPushed();

        Livewire::actingAs($this->seller)->test(EditProduct::class, ['record' => $product->id])
            ->assertSeeLivewire(BuyerSummaryPanel::class)->assertSeeLivewire(BuyerFaqPanel::class);
        Livewire::actingAs($this->seller)->test(CreateProduct::class)->assertSee(__('buyer_voice.after_saving'));
    }

    #[Test]
    public function a_list_is_collected_analysed_and_accepted_in_separate_steps(): void
    {
        Queue::fake();
        $this->budget('10');
        $analysed = $this->collected([self::theme('Потужний', 5), self::theme('Гучний', 3, isLike: false)]);
        $new = $this->product('DTW 190');
        $collected = $this->product('DGA 504');
        BuyerVoiceLookup::query()->create(['workspace_id' => $this->workspace->id, 'model_key' => 'makita|dga 504', 'brand' => 'Makita', 'model' => 'DGA 504', 'country' => 'UA', 'search_by' => BuyerVoiceSearch::Name, 'state' => BuyerVoiceState::Done, 'found_id' => '504', 'found_title' => 'Makita DGA 504']);
        BuyerVoiceQuestions::query()->create(['workspace_id' => $this->workspace->id, 'product_id' => $collected->id, 'model_key' => 'makita|dga 504']);
        $refused = $this->product('HR 2470');
        BuyerVoiceQuestions::query()->create(['workspace_id' => $this->workspace->id, 'product_id' => $refused->id, 'model_key' => 'makita|hr 2470', 'failure' => AiFailure::PlatformLimitExceeded]);

        $list = Livewire::actingAs($this->seller)->test(ListProducts::class);
        foreach (['none' => [$new, $refused], 'collected' => [$collected], 'analysed' => [$analysed]] as $state => $products) {
            $list->filterTable('buyer_voice', $state)->assertCanSeeTableRecords($products)->assertCountTableRecords(count($products));
        }
        $list->filterTable('buyer_voice', null)->filterTable('availability', 'in_stock')->assertCountTableRecords(0);
        $list->filterTable('availability', null)
            ->callTableBulkAction('write_texts', [$new], ['rules' => ['buyer_voice'], 'what' => 'collect'])->assertHasNoTableBulkActionErrors();
        $this->assertCount(1, Queue::pushed(PrepareBuyerVoiceJob::class));
        $list->filterTable('buyer_voice', 'waiting')->assertCanSeeTableRecords([$new])->assertCountTableRecords(1)->filterTable('buyer_voice', null);

        $this->assertSame('', (string) ($analysed->fresh()->buyer_summary_translations['uk'] ?? ''));
        $list->callTableBulkAction('buyer_voice_accept', [$analysed, $new]);
        $this->assertStringContainsString('отужний', $analysed->fresh()->buyer_summary_translations['uk']);
        $this->assertEmpty($new->fresh()->buyer_summary_translations);
    }

    #[Test]
    public function other_cards_of_the_model_are_named_before_the_texts_go_into_them(): void
    {
        $this->budget('10');
        $blue = $this->collected([self::theme('Потужний', 5), self::theme('Гучний', 3, isLike: false)]);
        $colour = fn (string $name): Product => Product::query()->create(['workspace_id' => $this->workspace->id, 'sku' => $name, 'name' => $name]);
        $green = $colour('Дриль зелений');
        $own = $colour('Дриль зі своїм текстом');
        foreach ([$green, $own] as $product) {
            BuyerVoiceQuestions::query()->create(['workspace_id' => $this->workspace->id, 'product_id' => $product->id, 'model_key' => 'makita|dhp 486#дриль']);
        }
        app(BuyerVoiceTexts::class)->edit($own, [], ['buyer_summary' => ['uk' => '<p>Мій</p>', 'en' => '<p>Mine</p>']], $this->seller);

        $list = Livewire::actingAs($this->seller)->test(ListProducts::class)->mountTableBulkAction('buyer_voice_accept', [$blue]);
        $list->assertMountedActionModalSee([__('buyer_voice.accept_many.cards', ['cards' => 2, 'chosen' => 1]), 'Дриль зелений'])->assertMountedActionModalDontSee('Дриль зі своїм текстом');

        // A new colour has appeared while the window was open.
        $late = $colour('Дриль сірий');
        BuyerVoiceQuestions::query()->create(['workspace_id' => $this->workspace->id, 'product_id' => $late->id, 'model_key' => 'makita|dhp 486#дриль']);
        $list->callMountedTableBulkAction();
        $this->assertEmpty($blue->fresh()->buyer_summary_translations, 'What the person has not seen is not written.');

        Livewire::actingAs($this->seller)->test(ListProducts::class)->callTableBulkAction('buyer_voice_accept', [$blue])->assertNotified(__('buyer_voice.accept_many.done', ['count' => 3]));
        foreach ([$blue, $green, $late] as $product) {
            $this->assertStringContainsString('отужний', $product->fresh()->buyer_summary_translations['uk']);
        }
        $this->assertSame('<p>Мій</p>', $own->fresh()->buyer_summary_translations['uk']);
    }

    #[Test]
    public function a_start_that_costs_more_than_was_shown_is_asked_again(): void
    {
        Queue::fake();
        $this->budget('10');
        $this->aiModel();
        $product = $this->collected([self::theme('Потужний', 5)]);
        BuyerVoiceLookup::query()->create(['workspace_id' => $this->workspace->id, 'model_key' => 'makita|dhp 486#дриль', 'brand' => 'Makita', 'model' => 'DHP 486', 'country' => 'UA', 'search_by' => BuyerVoiceSearch::Name, 'state' => BuyerVoiceState::Done, 'found_id' => '486', 'found_title' => 'Makita DHP 486']);
        $list = Livewire::actingAs($this->seller)->test(ListProducts::class)->mountTableBulkAction('write_texts', [$product])->fillForm(['rules' => ['buyer_voice']]);
        BuyerVoiceInsight::withoutWorkspaceScope()->update(['version' => 'older']);
        $list->callMountedTableBulkAction()->assertNotified(__('buyer_voice.launch.changed'));
        Queue::assertNothingPushed();

        Livewire::actingAs($this->seller)->test(ListProducts::class)->callTableBulkAction('write_texts', [$product], ['rules' => ['buyer_voice']]);
        Queue::assertPushed(PrepareBuyerVoiceJob::class);
    }

    #[Test]
    public function every_text_of_these_screens_is_translated(): void
    {
        $keys = [];
        foreach ([...glob(app_path('Filament/Pages/Ai/*.php')), ...glob(app_path('Livewire/BuyerVoice/*.php')), ...glob(app_path('Services/Ai/BuyerVoice/*.php')), app_path('Filament/Resources/ProductResource/Support/BuyerVoiceActions.php'),
            ...glob(resource_path('views/filament/pages/ai/{*,*/*}.php'), GLOB_BRACE), ...glob(resource_path('views/livewire/buyer-voice/*.php')), ...glob(resource_path('views/filament/products/buyer-voice*.php'))] as $file) {
            preg_match_all("/__\\('((?:ai\\.(?:reviews|questions)|buyer_voice)\\.[a-z_.]+[a-z_])'/", (string) file_get_contents($file), $found);
            $keys = [...$keys, ...$found[1]];
        }
        foreach (['ai.reviews' => [ReviewSettings::GROUPS, ['own_reviews', 'faults_beside', 'signature', 'keeps_person']], 'ai.questions' => [QuestionSettings::GROUPS, ['from_staff', 'from_chat', 'no_impressions', 'only_facts', 'follows_facts', 'keeps_person']]] as $texts => [$groups, $fixed]) {
            foreach ([...array_merge(...array_values($groups)), ...$fixed] as $field) {
                $keys = [...$keys, $texts.'.fields.'.$field, $texts.'.hints.'.$field];
            }
            $keys = [...$keys, ...array_map(static fn (string $group): string => $texts.'.groups.'.$group, array_keys($groups))];
        }
        foreach ([[BuyerVoiceStatus::class, 'status'], [BuyerVoiceMode::class, 'mode'], [BuyerVoiceTopic::class, 'topic']] as [$enum, $group]) {
            $keys = [...$keys, ...array_map(static fn (\BackedEnum $case): string => "buyer_voice.{$group}.{$case->value}", $enum::cases())];
        }
        foreach (['outside_off', 'outdated', 'few_reviews', 'one_shop', 'no_repeats', 'asks', 'only_praise', ...array_column(BuyerVoiceDoubt::cases(), 'value')] as $obstacle) {
            $keys[] = 'buyer_voice.obstacle.'.$obstacle;
        }
        foreach (['uk', 'ru', 'en'] as $locale) {
            foreach (array_unique($keys) as $key) {
                $this->assertTrue(Lang::hasForLocale($key, $locale), "{$locale}: {$key}");
            }
        }
    }

    /** @param array<string, mixed> $settings */
    private function summary(array $settings, string $model = 'makita|dhp 486#дриль'): ReviewSummary
    {
        return app(BuyerVoiceReader::class)->summary($this->workspace, $model, ReviewSettings::from($settings));
    }

    private function questions(Product $product): ProductQuestions
    {
        return app(BuyerVoiceReader::class)->question($this->workspace, $product->id);
    }

    /**
     * @param  array<string, mixed>  $settings
     * @return list<string>
     */
    private function shown(array $settings): array
    {
        return array_column(array_column($this->summary($settings)->having(BuyerVoiceStatus::Shown), 'texts'), 'uk');
    }

    /**
     * @param  array<string, mixed>  $settings
     * @return array<string, string>
     */
    private function answers(Product $product, array $settings = [], ?string $weight = null): array
    {
        if ($weight !== null) {
            $this->fill($product, 'c_weight', $weight);
        }

        return app(BuyerVoiceReader::class)->question($this->workspace, $product->id, QuestionSettings::from($settings))->having(BuyerVoiceStatus::Shown)[0]['answer'];
    }

    private function product(string $model): Product
    {
        $brand = Brand::query()->firstOrCreate(['workspace_id' => $this->workspace->id, 'name' => 'Makita']);

        return Product::query()->create(['workspace_id' => $this->workspace->id, 'brand_id' => $brand->id, 'sku' => 'T-'.$model, 'name' => 'Дриль Makita '.$model]);
    }

    /**
     * A product with an analysis, as the analyst leaves it.
     *
     * @param  list<array<string, mixed>>  $themes
     * @param  list<array<string, mixed>>  $items
     */
    private function collected(array $themes, string $model = 'DHP 486', array $items = []): Product
    {
        $product = $this->product($model);
        $key = 'makita|'.mb_strtolower($model).'#дриль';
        BuyerVoiceInsight::withoutWorkspaceScope()->create(['workspace_id' => $this->workspace->id, 'model_key' => $key, 'version' => BuyerVoiceAnalyst::VERSION, 'themes' => $themes, 'reviews' => 20, 'shops' => 4]);
        BuyerVoiceQuestions::withoutWorkspaceScope()->create(['workspace_id' => $this->workspace->id, 'product_id' => $product->id, 'model_key' => $key, 'items' => $items]);

        return $product;
    }

    /** @return array<string, mixed> */
    private static function theme(string $text, int $count, bool $isLike = true, ?BuyerVoiceTopic $topic = null): array
    {
        return [
            'is_like' => $isLike, 'texts' => ['uk' => $text, 'en' => 'en '.$text], 'short' => ['uk' => mb_strtolower($text), 'en' => 'en '.$text], 'question' => '',
            'is_safety' => $topic !== null, 'topic' => $topic?->value, 'reviews' => range(0, $count - 1),
            'quotes' => array_map(static fn (int $number): string => $text.' '.$number, range(1, $count)),
        ];
    }

    /**
     * @param  list<string>  $codes
     * @param  array<string, string>  $sentence
     * @return array<string, mixed>
     */
    private static function item(string $question, array $codes, array $sentence = [], string $missing = '', ?BuyerVoiceTopic $topic = null): array
    {
        return ['id' => 'question:'.Str::lower(Str::random(12)), 'question' => ['uk' => $question, 'en' => 'en '.$question], 'codes' => $codes, 'sentence' => $sentence, 'negative' => [], 'is_measure' => false, 'missing' => $missing, 'is_safety' => $topic !== null, 'topic' => $topic?->value];
    }

    private function fill(Product $product, string $code, mixed $value): void
    {
        $binding = FieldBinding::query()->where('object_type', FieldObjectType::Product)->whereHas('fieldDefinition', static fn ($query) => $query->where('code', $code))->sole();
        $value === null ? app(GovernedDynamicFieldValueWriter::class)->clear($this->workspace->id, FieldObjectType::Product, $product->id, $binding->id) : app(GovernedDynamicFieldValueWriter::class)->set($this->workspace->id, FieldObjectType::Product, $product->id, $binding->id, $value);
    }
}
