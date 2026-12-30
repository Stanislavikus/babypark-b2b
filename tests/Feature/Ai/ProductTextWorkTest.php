<?php

namespace Tests\Feature\Ai;

use App\Enums\AiFailure;
use App\Enums\AttributeDataType;
use App\Enums\AttributeScope;
use App\Enums\AttributeStatus;
use App\Enums\AttributeStorageType;
use App\Enums\ContentRule;
use App\Enums\FieldObjectType;
use App\Enums\LocalizedProductField;
use App\Enums\LocalizedValueOrigin;
use App\Enums\SyncDataDomain;
use App\Enums\SyncSemanticOperation;
use App\Enums\TextProposalState;
use App\Filament\Pages\Ai\ManageTexts;
use App\Filament\Resources\ProductResource\Pages\EditProduct;
use App\Filament\Resources\ProductResource\Pages\ListProducts;
use App\Filament\Resources\ProductResource\Pages\ReviewProductTexts;
use App\Jobs\Ai\PrepareBuyerVoiceJob;
use App\Jobs\Ai\WriteProductTextsJob;
use App\Models\AiProcessVersion;
use App\Models\Brand;
use App\Models\Category;
use App\Models\ConnectorAccount;
use App\Models\FieldBinding;
use App\Models\FieldDefinition;
use App\Models\Product;
use App\Models\ProductChannelText;
use App\Models\ProductContentSetting;
use App\Models\ProductFieldValue;
use App\Models\ProductTextProposal;
use App\Models\ProductTextRun;
use App\Models\ProductVariant;
use App\Models\SyncConfiguration;
use App\Models\User;
use App\Services\Ai\Process\ProcessVersions;
use App\Services\Ai\Texts\ProductTextReport;
use App\Services\Ai\Texts\TextLaunch;
use App\Services\Ai\Texts\TextRules;
use App\Services\Ai\Texts\TextSettings;
use App\Services\Ai\Texts\TextWork;
use App\Services\Fields\GovernedDynamicFieldValueWriter;
use App\Services\Localization\ChannelTexts;
use App\Services\Localization\ContentLocaleResolver;
use App\Services\Localization\ProductLocalizedValueWriter;
use App\Services\Sync\ProductCheckSignatureService;
use App\Support\Sync\Preview\ProductExecutionAggregateBuilder;
use App\Support\Workspace\WorkspacePermissions;
use Database\Seeders\ConnectorFoundationSeeder;
use Database\Seeders\FieldDefinitionSeeder;
use Filament\Actions\Testing\TestAction;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/** A furniture shop on purpose: nothing here may depend on the trade of the first client. */
final class ProductTextWorkTest extends AiTestCase
{
    private const string TITLE = 'Стіл Nordo Oak 140';

    private const array ALL = ['description', 'meta_title', 'meta_description'];

    private Product $product;

    private Brand $brand;

    private Category $category;

    private User $editor;

    private TextWork $work;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(FieldDefinitionSeeder::class);
        $this->seed(ConnectorFoundationSeeder::class);
        $this->budget('10');
        $this->editor = $this->staff([WorkspacePermissions::MANAGE_PRODUCTS, WorkspacePermissions::MANAGE_CONNECTOR_ACCOUNTS]);
        $this->brand = Brand::query()->create(['workspace_id' => $this->workspace->id, 'name' => 'Nordo', 'is_active' => true]);
        $parent = Category::query()->create(['workspace_id' => $this->workspace->id, 'name' => 'Меблі']);
        $this->category = Category::query()->create(['workspace_id' => $this->workspace->id, 'name' => 'Столи', 'parent_id' => $parent->id]);
        $this->product = $this->furniture('T-1');
        $this->work = app(TextWork::class);
    }

    private function furniture(string $sku): Product
    {
        $product = Product::query()->create(['workspace_id' => $this->workspace->id, 'sku' => $sku, 'name' => self::TITLE, 'brand_id' => $this->brand->id, 'category_id' => $this->category->id]);
        foreach (['material' => 'дуб', 'style' => 'лофт', 'pattern' => 'смуга 4 мм'] as $code => $value) {
            $binding = FieldBinding::withoutWorkspaceScope()->where('object_type', FieldObjectType::Product)
                ->whereHas('fieldDefinition', static fn ($query) => $query->where('code', $code))->sole();
            app(GovernedDynamicFieldValueWriter::class)->set((string) $this->workspace->id, FieldObjectType::Product, $product->id, $binding->id, $value);
        }

        return $product->refresh();
    }

    /** @param array<string, mixed> $change changes of the Ukrainian texts */
    private function answer(array $change = []): void
    {
        $texts = [
            'description_paragraphs' => ['Стіл із дуба в стилі лофт.'], 'description_points' => ['Смуга 4 мм'],
            'meta_title' => self::TITLE, 'meta_description' => 'Стіл Nordo Oak 140 із дуба.',
        ];
        Http::fake([self::ANTHROPIC => Http::response($this->anthropicAnswer(json_encode(['uk' => [...$texts, ...$change], 'ru' => $texts], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)))]);
    }

    private function launch(array $rules = self::ALL, ?string $channel = null, bool $withFilled = false, bool $byRules = true): TextLaunch
    {
        return new TextLaunch($rules, ['uk'], $channel, $withFilled, $byRules);
    }

    /** @param list<Product>|null $products */
    private function write(TextLaunch $launch, ?array $products = null): ProductTextRun
    {
        Queue::fake();
        $run = $this->work->start($this->workspace, $this->editor, array_column($products ?? [$this->product], 'id'), $launch);
        while ($this->work->step($run)) {
        }

        return $run->refresh();
    }

    /** @param array<string, mixed> $settings */
    private function publish(array $settings): void
    {
        $versions = ProcessVersions::of(TextSettings::class);
        $versions->activate($this->editor, $this->workspace, $versions->saveDraft($this->editor, $this->workspace, $settings)->id);
    }

    /** @return array<string, mixed> */
    private function set(array $rules, array $targets, string $name = 'Набір'): array
    {
        return ['id' => sha1($name), 'name' => $name, 'rules' => $rules, 'brands' => [], 'categories' => [], 'channels' => [], ...$targets];
    }

    private function channel(string $name = 'Опт', bool $ownTexts = true, string $wishes = ''): ConnectorAccount
    {
        $account = $this->createConnectorAccount($this->workspace, ['name' => $name]);
        SyncConfiguration::query()->create([
            'workspace_id' => $this->workspace->id, 'connector_account_id' => $account->id, 'data_domain' => SyncDataDomain::Products,
            'external_context' => [], 'enabled_operations' => [SyncSemanticOperation::Export->value], 'operational_state' => 'enabled', 'configuration_revision' => 1,
        ]);
        $this->publish(['channels' => [['id' => $account->id, 'own_texts' => $ownTexts, 'wishes' => $wishes]]]);

        return $account;
    }

    #[Test]
    public function the_rule_nearest_to_the_product_wins(): void
    {
        $rule = fn (?string $channel = null): array => array_map(
            static fn ($rule): array => [$rule->isOn, $rule->level],
            app(TextRules::class)->for($this->workspace, [$this->product], $channel)[$this->product->id],
        );
        $this->assertSame([true, 'platform'], $rule()['description']);

        $channel = (string) $this->channel()->id;
        $this->publish([
            'rules' => ['meta_title'],
            'sets' => [
                $this->set(['description' => 'on', 'meta_title' => 'off', 'meta_description' => 'on'], ['channels' => [$channel]], 'Канал'),
                $this->set(['description' => 'off', 'meta_title' => 'on'], ['categories' => [$this->category->parent_id]], 'Меблі'),
                $this->set(['description' => 'on'], ['brands' => [$this->brand->id]], 'Бренд'),
            ],
        ]);
        $this->assertSame(['description' => [true, 'brand'], 'meta_title' => [true, 'category'], 'meta_description' => [false, 'shop'], 'buyer_summary' => [false, 'shop'], 'faq' => [false, 'shop']], $rule());
        // The rules of a channel count only when a text is written for it.
        $this->assertSame([true, 'channel'], $rule($channel)['meta_description']);

        ProductContentSetting::query()->create(['product_id' => $this->product->id, 'rules' => ['description' => 'off']]);
        $this->assertSame([false, 'product'], $rule()['description']);
        $this->assertSame([true, 'category'], $rule()['meta_title']);
    }

    #[Test]
    public function the_price_is_shown_first_and_the_rules_of_a_product_are_followed(): void
    {
        $this->aiModel();
        Http::fake();
        $second = $this->furniture('T-2');
        ProductContentSetting::query()->create(['product_id' => $second->id, 'rules' => ['description' => 'off', 'meta_description' => 'off', 'meta_title' => 'off']]);
        $ids = [$this->product->id, $second->id];

        $plan = $this->work->plan($this->workspace, $ids, $this->launch());
        $this->assertSame([2, 1, 3], [$plan->products, $plan->withTexts, $plan->texts]);
        $this->assertGreaterThan(0, (float) $plan->costUsd);
        $this->assertSame(6, $this->work->plan($this->workspace, $ids, $this->launch(byRules: false))->texts);
        Http::assertNothingSent();
    }

    #[Test]
    public function texts_wait_for_a_person_and_can_be_taken_back(): void
    {
        $this->aiModel();
        $this->answer(['meta_description' => 'Витримує 80 кг.']);
        $writing = false;
        Http::globalRequestMiddleware(function ($request) use (&$writing) {
            // The card waits for the text also while the model is thinking.
            $writing = ProductTextReport::of($this->workspace, $this->product)->isWriting;

            return $request;
        });
        $run = $this->write($this->launch());

        $this->assertTrue($writing);
        $this->assertFalse(ProductTextReport::of($this->workspace, $this->product)->isWriting);
        $this->assertNotNull($run->finished_at);
        $this->assertGreaterThan(0, (float) $run->cost_usd);
        $this->assertNull($this->product->refresh()->meta_title);
        $left = ProductTextProposal::query()->where('state', TextProposalState::LeftOut)->sole();
        $this->assertSame(['meta_description', 'unknown_number', null], [$left->field->value, $left->reason, $left->text]);

        // Nobody pays twice for what already waits for a decision.
        $this->assertSame(1, $this->work->plan($this->workspace, [$this->product->id], $this->launch())->texts);

        $this->assertSame(2, $this->work->accept($this->workspace, $this->editor, $ids = $this->work->checked($this->workspace)));
        $this->assertSame(self::TITLE, $this->product->refresh()->meta_title);
        $this->assertSame(0, $this->work->accept($this->workspace, $this->editor, $ids));

        // A text a person has changed since is not taken away from them.
        app(ProductLocalizedValueWriter::class)->set($this->product, LocalizedProductField::MetaTitle, 'uk', 'Мій заголовок', LocalizedValueOrigin::Manual);
        $this->assertSame(1, $this->work->undo($this->workspace, $this->editor, $ids));
        $this->product->refresh();
        $this->assertNull($this->product->description);
        $this->assertSame('Мій заголовок', $this->product->meta_title);
    }

    #[Test]
    public function a_text_with_a_doubtful_number_waits_for_a_person(): void
    {
        $this->aiModel();
        $this->answer(['description_points' => ['Смуга 4 см']]);
        $this->write($this->launch());

        $doubtful = ProductTextProposal::query()->whereNotNull('reason')->sole();
        $this->assertSame([TextProposalState::Proposed, 'wrong_unit'], [$doubtful->state, $doubtful->reason]);
        $this->assertStringContainsString('4 см', $doubtful->text);
        $this->assertNotContains($doubtful->id, $this->work->checked($this->workspace), 'Not taken together with the checked ones.');
        $this->actingAs($this->editor);
        Livewire::test(ReviewProductTexts::class)->assertSee(__('ai.texts.reasons.wrong_unit'));
        Livewire::test(EditProduct::class, ['record' => $this->product->id])->assertSee(__('ai.texts.reasons.wrong_unit'));

        // A person who has looked may still take it.
        $this->assertSame(1, $this->work->accept($this->workspace, $this->editor, [$doubtful->id]));
        $this->assertSame($doubtful->text, $this->product->refresh()->description_translations['uk']);
    }

    #[Test]
    public function a_written_text_is_replaced_only_one_by_one(): void
    {
        $this->aiModel();
        $this->answer();
        $values = app(ProductLocalizedValueWriter::class);
        $values->set($this->product, LocalizedProductField::MetaTitle, 'uk', 'Мій заголовок', LocalizedValueOrigin::Manual);
        $this->write($this->launch(['meta_title'], withFilled: true));

        $proposal = ProductTextProposal::query()->sole();
        $this->assertSame(['Мій заголовок', LocalizedValueOrigin::Manual], [$proposal->before, $proposal->before_origin]);
        $this->assertSame([], $this->work->checked($this->workspace));

        $this->assertSame(1, $this->work->accept($this->workspace, $this->editor, [$proposal->id]));
        $this->assertSame(self::TITLE, $this->product->refresh()->meta_title);
        $this->assertSame(1, $this->work->undo($this->workspace, $this->editor, [$proposal->id]));
        $this->assertSame('Мій заголовок', $this->product->refresh()->meta_title);

        // Changed while the proposal was waiting.
        $this->write($this->launch(['meta_title'], withFilled: true));
        $values->set($this->product, LocalizedProductField::MetaTitle, 'uk', 'Ще новіший', LocalizedValueOrigin::Manual);
        $this->assertSame(0, $this->work->accept($this->workspace, $this->editor, ProductTextProposal::query()->where('state', TextProposalState::Proposed)->pluck('id')->all()));
        $this->assertSame('Ще новіший', $this->product->refresh()->meta_title);
    }

    #[Test]
    public function a_channel_gets_its_own_text_and_the_product_keeps_the_common_one(): void
    {
        $this->aiModel();
        $account = $this->channel(wishes: 'Коротко, для оптових покупців');
        $other = $this->createConnectorAccount($this->workspace, ['name' => 'Інший']);
        app(ProductLocalizedValueWriter::class)->set($this->product, LocalizedProductField::MetaTitle, 'uk', 'Спільний заголовок', LocalizedValueOrigin::Manual);
        $this->answer();
        $this->write($this->launch(['meta_title'], (string) $account->id));
        Http::assertSent(static fn (Request $request): bool => str_contains($body = json_encode($request->data(), JSON_UNESCAPED_UNICODE), 'для оптових покупців') && str_contains($body, 'Спільний заголовок'));

        $sent = fn (?string $channel): mixed => array_values(app(ProductExecutionAggregateBuilder::class)->buildForProductIds((string) $this->workspace->id, [(string) $this->product->id], ['field_mappings' => [
            ['field_binding_id' => FieldBinding::withoutWorkspaceScope()->where('storage_path', 'products.meta_title')->sole()->id, 'external_field_key' => 'meta_title'],
        ]], $channel)[0]->productValues)[0]->value;
        $this->travel(5)->seconds();
        $signature = fn (string $channel): ?string => app(ProductCheckSignatureService::class)->signatures((string) $this->workspace->id, $channel, [$this->product->id], [])[$this->product->id];
        $before = [$signature((string) $account->id), $signature((string) $other->id)];
        $this->assertSame('Спільний заголовок', $sent((string) $account->id));

        $this->assertSame(1, $this->work->accept($this->workspace, $this->editor, $ids = $this->work->checked($this->workspace)));
        $this->travel(5)->seconds();
        $this->assertSame(self::TITLE, $sent((string) $account->id));
        $this->assertSame('Спільний заголовок', $sent((string) $other->id));
        $this->assertSame('Спільний заголовок', $sent(null));
        $this->assertSame('Спільний заголовок', $this->product->refresh()->meta_title);
        // Only the channel with a new text is checked again.
        $this->assertNotSame($before[0], $signature((string) $account->id));
        $this->assertSame($before[1], $signature((string) $other->id));

        $this->work->undo($this->workspace, $this->editor, $ids);
        $this->assertSame(0, ProductChannelText::query()->count());
    }

    #[Test]
    public function data_of_another_company_is_out_of_reach(): void
    {
        $this->aiModel();
        $this->answer();
        $this->write($this->launch(['meta_title']));
        $other = $this->otherWorkspace();
        $id = ProductTextProposal::query()->sole()->id;

        $this->assertSame(0, $this->work->accept($other, $this->editor, [$id]) + $this->work->decline($other, $this->editor, [$id]));
        $this->assertSame([], $this->work->checked($other));
        $this->assertNull($this->work->start($other, $this->editor, [$this->product->id], $this->launch()));
        $foreign = $this->createConnectorAccount($other);
        $this->expectException(\Exception::class);
        app(ChannelTexts::class)->set($this->product, (string) $foreign->id, LocalizedProductField::MetaTitle, 'uk', 'Чужий', LocalizedValueOrigin::Manual, null);
    }

    #[Test]
    public function without_money_the_work_stops_at_once(): void
    {
        $this->aiModel();
        $this->budget('0.000001');
        Http::fake();
        $run = $this->write($this->launch(), [$this->product, $this->furniture('T-2')]);

        $this->assertSame(AiFailure::BudgetExceeded, $run->failure);
        $this->assertNotNull($run->finished_at);
        $this->assertCount(1, $run->pending_ids);
        Http::assertNothingSent();
    }

    #[Test]
    public function a_list_is_started_from_the_table_and_unfinished_rules_cannot_be_chosen(): void
    {
        $this->aiModel();
        Queue::fake();
        $this->actingAs($this->editor);

        Livewire::test(ListProducts::class)
            ->selectTableRecords([$this->product->id])
            ->mountAction([['name' => 'write_texts', 'context' => ['table' => true, 'bulk' => true]]])
            ->assertMountedActionModalSee([ContentRule::Competitors->label(), __('ai.texts.soon')])
            ->fillForm(['rules' => ['keywords']])
            ->callMountedAction()
            ->assertHasFormErrors(['rules.0']);
        Queue::assertNothingPushed();

        Livewire::test(ListProducts::class)
            ->selectTableRecords([$this->product->id])
            ->callAction([['name' => 'write_texts', 'context' => ['table' => true, 'bulk' => true]]], ['rules' => ['meta_title', 'buyer_voice'], 'languages' => ['uk']])
            ->assertHasNoFormErrors();
        Queue::assertPushedOn('connectors', WriteProductTextsJob::class);
        $this->assertSame(['meta_title', 'buyer_voice'], ProductTextRun::query()->sole()->choice['rules']);
    }

    #[Test]
    public function texts_for_buyers_follow_the_same_rules_except_those_of_a_channel(): void
    {
        $channel = (string) $this->channel()->id;
        $this->publish(['sets' => [$this->set(['faq' => 'off', 'meta_title' => 'off'], ['channels' => [$channel]])]]);
        $rules = fn (?string $id = null): array => app(TextRules::class)->for($this->workspace, [$this->product->fresh()], $id)[$this->product->id];
        $this->assertFalse($rules($channel)['meta_title']->isOn);
        $this->assertTrue($rules($channel)['faq']->isOn, 'The text is the same for every channel.');

        ProductContentSetting::query()->create(['product_id' => $this->product->id, 'rules' => ['buyer_summary' => 'off', 'faq' => 'off']]);
        $this->assertFalse($rules()['faq']->isOn);

        // Nothing is wanted from the reviews of this product, so nothing is collected and paid for.
        Queue::fake();
        $this->actingAs($this->editor);
        $start = fn (bool $byRules) => Livewire::test(ListProducts::class)->selectTableRecords([$this->product->id])
            ->callAction([['name' => 'write_texts', 'context' => ['table' => true, 'bulk' => true]]], ['rules' => ['buyer_voice'], 'languages' => ['uk'], 'by_rules' => $byRules])
            ->assertHasNoFormErrors();
        $start(true);
        Queue::assertNothingPushed();
        $start(false);
        Queue::assertPushed(PrepareBuyerVoiceJob::class);
    }

    private function setValue(Product $product, string $code, string $value): void
    {
        $binding = FieldBinding::withoutWorkspaceScope()->where('object_type', FieldObjectType::Product)
            ->whereHas('fieldDefinition', static fn ($query) => $query->where('code', $code))->sole();
        app(GovernedDynamicFieldValueWriter::class)->set((string) $this->workspace->id, FieldObjectType::Product, $product->id, $binding->id, $value);
    }

    #[Test]
    public function a_text_written_from_older_data_is_not_taken(): void
    {
        $this->aiModel();
        $this->answer();
        $this->write($this->launch());
        $old = $this->work->checked($this->workspace);
        $this->assertCount(3, $old);
        app()->setLocale('en');
        $this->assertCount(3, $this->work->checked($this->workspace), 'The language of the interface changes nothing.');
        app()->setLocale('uk');

        $this->setValue($this->product, 'material', 'бук');
        $this->assertSame([], $this->work->checked($this->workspace));
        // Neither one by one nor many at once.
        $this->assertSame(0, $this->work->accept($this->workspace, $this->editor, $old));
        $this->assertNull($this->product->refresh()->description);
        $this->actingAs($this->editor);
        $page = Livewire::test(ReviewProductTexts::class)->assertSee(__('ai.texts.reasons.outdated'))->assertActionHidden('accept_checked');
        $page->selectTableRecords([$old[0]])->callAction([['name' => 'accept', 'context' => ['table' => true, 'bulk' => true]]]);
        Livewire::test(EditProduct::class, ['record' => $this->product->id])->assertSee(__('ai.texts.reasons.outdated'))
            ->callAction('acceptText', arguments: ['proposal' => $old[0]]);
        $this->assertNull($this->product->refresh()->description);

        // Nothing is ordered by itself, but a new text may be ordered and takes the place of the old one.
        Http::assertSentCount(1);
        $this->assertSame(3, $this->work->plan($this->workspace, [$this->product->id], $this->launch())->texts);
        $this->write($this->launch());
        $this->assertSame(3, ProductTextProposal::query()->where('state', TextProposalState::Proposed)->count());
        $this->assertSame(3, $this->work->accept($this->workspace, $this->editor, $this->work->checked($this->workspace)));
    }

    /** @return array<string, array{0: string}> */
    public static function everythingATextIsWrittenFrom(): array
    {
        return array_map(static fn (string $what): array => [$what], array_combine($all = [
            'name', 'name in another language', 'brand', 'name of the brand', 'category', 'name of the category',
            'text', 'emptied', 'added', 'number', 'select', 'name of the option', 'color of a variant', 'name of the field', 'unit of the field',
        ], $all));
    }

    #[Test]
    #[DataProvider('everythingATextIsWrittenFrom')]
    public function every_field_a_text_is_written_from_holds_it_back(string $what): void
    {
        $own = fn (string $code, AttributeDataType $type, array $more = []): FieldDefinition => tap(FieldDefinition::query()->create([
            'workspace_id' => $this->workspace->id, 'code' => $code, 'scope' => AttributeScope::WorkspaceCustom, 'data_type' => $type,
            'localized_labels' => ['uk' => 'Поле '.$code], 'status' => AttributeStatus::Active, ...$more,
        ]), fn (FieldDefinition $field) => FieldBinding::query()->create([
            'workspace_id' => $this->workspace->id, 'field_definition_id' => $field->id, 'object_type' => FieldObjectType::Product,
            'storage_type' => AttributeStorageType::Dynamic, 'field_group' => 'main', 'visibility_settings' => ['b2b' => true], 'status' => AttributeStatus::Active,
        ]));
        $weight = $own('c_weight', AttributeDataType::Decimal, ['unit' => 'kg']);
        $options = static fn (string $name): array => ['options' => [['code' => 'a', 'labels' => ['uk' => $name]], ['code' => 'b', 'labels' => ['uk' => 'Б']]]];
        $kind = $own('c_kind', AttributeDataType::Select, ['validation_rules' => $options('А')]);
        $this->setValue($this->product, 'c_weight', '7');
        $this->setValue($this->product, 'c_kind', 'a');
        $variant = ProductVariant::query()->create(['workspace_id' => $this->workspace->id, 'product_id' => $this->product->id, 'sku' => 'T-1-1', 'is_default' => true]);
        $this->aiModel();
        $this->answer();
        $this->write($this->launch());
        $this->assertCount(3, $ids = $this->work->checked($this->workspace));
        $this->product->touch();
        $this->assertCount(3, $this->work->checked($this->workspace), 'Saving without a change holds nothing back.');

        $values = app(ProductLocalizedValueWriter::class);
        match ($what) {
            'name' => $values->set($this->product, LocalizedProductField::Name, 'uk', 'Стіл Nordo Oak 160', LocalizedValueOrigin::Manual),
            'name in another language' => $values->set($this->product, LocalizedProductField::Name, 'ru', 'Стол Nordo Oak', LocalizedValueOrigin::Manual),
            'brand' => $this->product->forceFill(['brand_id' => null])->save(),
            'name of the brand' => $this->brand->update(['name' => 'Nordo Home']),
            'category' => $this->product->forceFill(['category_id' => $this->category->parent_id])->save(),
            'name of the category' => $this->category->update(['name' => 'Обідні столи']),
            'text' => $this->setValue($this->product, 'style', 'кантрі'),
            'emptied' => ProductFieldValue::query()->where('product_id', $this->product->id)->firstOrFail()->delete(),
            'added' => $this->setValue($this->product, 'country_of_origin', 'Україна'),
            'number' => $this->setValue($this->product, 'c_weight', '9'),
            'select' => $this->setValue($this->product, 'c_kind', 'b'),
            'name of the option' => $kind->update(['validation_rules' => $options('Інша')]),
            'color of a variant' => app(GovernedDynamicFieldValueWriter::class)->set((string) $this->workspace->id, FieldObjectType::ProductVariant, $variant->id, FieldBinding::withoutWorkspaceScope()
                ->where('object_type', FieldObjectType::ProductVariant)->whereHas('fieldDefinition', static fn ($query) => $query->where('code', 'color'))->sole()->id, 'blue'),
            'name of the field' => $weight->update(['localized_labels' => ['uk' => 'Найбільше навантаження']]),
            'unit of the field' => $weight->update(['unit' => 'g']),
        };

        $this->assertSame([], app(TextWork::class)->checked($this->workspace));
        $this->assertSame(0, app(TextWork::class)->accept($this->workspace, $this->editor, $ids));
        $this->assertNull($this->product->refresh()->description);
    }

    #[Test]
    public function a_language_or_channel_switched_off_holds_its_texts_back(): void
    {
        $this->aiModel();
        $this->answer();
        $account = $this->channel();
        $this->write(new TextLaunch(['meta_title'], ['uk', 'ru']));
        $this->write($this->launch(['meta_title'], (string) $account->id));
        $ids = ProductTextProposal::query()->pluck('id')->all();
        $this->assertCount(3, $ids);

        $this->publish(['channels' => [['id' => $account->id, 'own_texts' => false, 'wishes' => '']]]);
        $this->workspace->forceFill(['content_locales' => ['uk']])->save();
        app()->forgetInstance(ContentLocaleResolver::class);
        $work = app(TextWork::class);
        $this->assertEqualsCanonicalizing(['language_off', 'channel_off'], array_values($work->obstacles($this->workspace->refresh(), ProductTextProposal::query()->get())));
        $this->assertSame(1, $work->accept($this->workspace, $this->editor, $ids), 'The others are still taken.');
        $this->assertSame(0, ProductChannelText::query()->count());
    }

    /** @return array<string, array{0: string, 1: string, 2: bool}> field and language of the common text that changes, whether the text of the channel was written with it */
    public static function commonTexts(): array
    {
        return [
            'the same text' => ['description', 'uk', true],
            'another text of the same request' => ['meta_title', 'uk', true],
            'a language nobody has asked for' => ['description', 'ru', false],
            'a text that was empty then' => ['meta_description', 'uk', false],
        ];
    }

    #[Test]
    #[DataProvider('commonTexts')]
    public function a_changed_common_text_holds_back_what_a_channel_says_in_other_words(string $changed, string $locale, bool $isHeld): void
    {
        $this->aiModel();
        $account = $this->channel();
        $values = app(ProductLocalizedValueWriter::class);
        foreach (['uk', 'ru'] as $language) {
            $values->set($this->product->refresh(), LocalizedProductField::Description, $language, 'У комплекті є полиця.', LocalizedValueOrigin::Manual);
        }
        $values->set($this->product->refresh(), LocalizedProductField::MetaTitle, 'uk', 'Стіл із полицею', LocalizedValueOrigin::Manual);
        $this->answer(['description_paragraphs' => ['Стіл із полицею.'], 'description_points' => []]);
        $this->write($this->launch(channel: (string) $account->id));
        $this->assertCount(3, $ids = $this->work->checked($this->workspace));
        $values->set($this->product->refresh(), LocalizedProductField::from($changed), $locale, 'Полиця продається окремо.', LocalizedValueOrigin::Manual);

        $this->assertCount($isHeld ? 0 : 3, $this->work->checked($this->workspace));
        // One by one is refused as well.
        $this->assertSame($isHeld ? 0 : 1, $this->work->accept($this->workspace, $this->editor, [$ids[0]]));
        $this->assertSame($isHeld ? 0 : 1, ProductChannelText::query()->count());
        $this->assertSame($isHeld ? 3 : 0, $this->work->plan($this->workspace, [$this->product->id], $this->launch(channel: (string) $account->id))->texts, 'Only an outdated text may be ordered anew.');
    }

    #[Test]
    public function a_channel_switched_off_in_the_queue_is_not_paid_for(): void
    {
        $this->aiModel();
        $this->answer();
        $account = $this->channel();
        Queue::fake();
        $ids = [$this->product->id, $this->furniture('T-2')->id];
        $run = $this->work->start($this->workspace, $this->editor, $ids, $this->launch(['meta_title'], (string) $account->id));
        $this->assertTrue($this->work->step($run->refresh()));
        $paid = $run->refresh()->cost_usd;

        $this->publish(['channels' => [['id' => $account->id, 'own_texts' => false, 'wishes' => '']]]);
        while ($this->work->step($run->refresh())) {
        }

        Http::assertSentCount(1);
        $this->assertSame([AiFailure::ChannelTextsOff, $paid], [$run->refresh()->failure, $run->cost_usd]);
        $this->assertNotNull($run->finished_at);
        $this->assertSame(1, ProductTextProposal::query()->count());
    }

    #[Test]
    public function data_changed_while_the_model_is_writing_counts_too(): void
    {
        $this->aiModel();
        $this->answer();
        Http::globalRequestMiddleware(function ($request) {
            $this->setValue($this->product, 'material', 'бук');

            return $request;
        });
        $this->write($this->launch());

        $this->assertSame(3, ProductTextProposal::query()->where('state', TextProposalState::Proposed)->count());
        $this->assertSame([], $this->work->checked($this->workspace));
    }

    #[Test]
    public function only_the_agreed_texts_are_written_for_the_agreed_price(): void
    {
        $this->aiModel();
        $this->answer();
        Queue::fake();
        $second = $this->furniture('T-2');
        $values = app(ProductLocalizedValueWriter::class);
        $values->set($second, LocalizedProductField::Description, 'uk', 'Готовий опис', LocalizedValueOrigin::Manual);
        $ids = [$this->product->id, $second->id];
        $launch = $this->launch(['description']);
        $shown = $this->work->plan($this->workspace, $ids, $launch);
        $this->assertSame([$this->product->id], array_keys($shown->items));

        // Emptied in the queue: this product was not in the plan, so nobody pays for it.
        $run = $this->work->start($this->workspace, $this->editor, $ids, $launch, $shown->agreement());
        $values->set($second->refresh(), LocalizedProductField::Description, 'uk', '', LocalizedValueOrigin::Manual);
        while ($this->work->step($run)) {
        }
        Http::assertSentCount(1);
        $this->assertSame([1, null], [$run->refresh()->products, $run->failure]);
        $this->assertSame([$this->product->id], ProductTextProposal::query()->pluck('product_id')->unique()->all());
        $this->assertLessThanOrEqual((float) $run->agreed_usd, (float) $run->cost_usd);

        // Emptied before the start: the window has shown less.
        $this->assertNull($this->work->start($this->workspace, $this->editor, $ids, $launch, $shown->agreement()));
        $this->assertSame(1, ProductTextRun::query()->count());
    }

    #[Test]
    public function a_request_above_the_agreed_price_is_not_sent(): void
    {
        $model = $this->aiModel();
        Http::fake();
        Queue::fake();
        $run = $this->work->start($this->workspace, $this->editor, [$this->product->id], $this->launch());
        $this->assertSame(1, bccomp((string) $run->agreed_usd, '0', 6));
        $model->update(['output_price_per_mtok' => 1000]);
        while ($this->work->step($run->refresh())) {
        }

        Http::assertNothingSent();
        $this->assertSame(AiFailure::AgreedCostExceeded, $run->refresh()->failure);
    }

    #[Test]
    public function the_card_starts_the_work_for_its_product(): void
    {
        $this->aiModel();
        Queue::fake();
        $this->actingAs($this->editor);

        Livewire::test(EditProduct::class, ['record' => $this->product->id])
            ->callAction(TestAction::make('write_texts')->schemaComponent('product_text_actions'), ['rules' => ['meta_title'], 'languages' => ['uk']])
            ->assertHasNoFormErrors()->assertNotified(__('ai.texts.started', ['count' => 1]));
        Queue::assertPushedOn('connectors', WriteProductTextsJob::class);
        $this->assertSame([$this->product->id], ProductTextRun::query()->sole()->pending_ids);
    }

    #[Test]
    public function the_window_starts_only_what_it_has_shown(): void
    {
        $this->aiModel();
        Queue::fake();
        $this->actingAs($this->editor);
        app(ProductLocalizedValueWriter::class)->set($this->product, LocalizedProductField::MetaTitle, 'uk', 'Готовий', LocalizedValueOrigin::Manual);
        $page = Livewire::test(ListProducts::class)
            ->selectTableRecords([$this->product->id])
            ->mountAction([['name' => 'write_texts', 'context' => ['table' => true, 'bulk' => true]]]);
        app(ProductLocalizedValueWriter::class)->set($this->product->refresh(), LocalizedProductField::MetaTitle, 'uk', '', LocalizedValueOrigin::Manual);
        $page->callMountedAction()->assertNotified(__('ai.texts.plan.changed'));
        Queue::assertNothingPushed();
    }

    #[Test]
    public function only_the_texts_of_the_shown_list_are_taken_together(): void
    {
        $this->aiModel();
        $this->answer();
        $this->write($this->launch());
        $this->actingAs($this->editor);

        $page = Livewire::test(ReviewProductTexts::class)->filterTable('field', 'meta_title');
        $page->assertSee(__('ai.texts.actions.accept_checked', ['count' => 1]))->callAction('accept_checked');
        $this->assertSame([self::TITLE, null], [$this->product->refresh()->meta_title, $this->product->description]);
    }

    #[Test]
    public function the_review_page_takes_and_declines_texts(): void
    {
        $this->aiModel();
        $this->answer();
        $this->write($this->launch());
        $this->actingAs($this->editor);
        $proposals = ProductTextProposal::query()->get()->keyBy(static fn (ProductTextProposal $row): string => $row->field->value);

        $page = Livewire::test(ReviewProductTexts::class)
            ->assertCanSeeTableRecords($proposals)
            ->selectTableRecords([$proposals['meta_title']->id])
            ->callAction([['name' => 'decline', 'context' => ['table' => true, 'bulk' => true]]]);
        $page->callAction('accept_checked');
        $this->assertSame([null, 'Стіл Nordo Oak 140 із дуба.'], [$this->product->refresh()->meta_title, $this->product->meta_description]);

        $this->actingAs($this->staff([WorkspacePermissions::MANAGE_TAX_SETTINGS]));
        Livewire::test(ReviewProductTexts::class)->assertForbidden();
    }

    #[Test]
    public function the_card_shows_every_language_and_changes_one_text(): void
    {
        $this->aiModel();
        $this->answer();
        $account = $this->channel();
        $this->write($this->launch(['meta_title']));
        $this->actingAs($this->editor);
        $proposal = ProductTextProposal::query()->sole();

        Livewire::test(EditProduct::class, ['record' => $this->product->id])
            ->assertSee(__('ai.texts.card.offered'))
            ->assertSee('Опт')
            ->assertSee(ContentRule::PhotoCaptions->label())
            ->callAction('acceptText', arguments: ['proposal' => $proposal->id])
            ->assertSet('data.meta_title', self::TITLE)
            ->callAction('editText', ['text' => 'Стол Nordo'], ['field' => 'meta_title', 'locale' => 'ru', 'channel' => ''])
            ->callAction('editText', ['text' => 'Стіл для опту'], ['field' => 'meta_title', 'locale' => 'uk', 'channel' => $account->id])
            ->callAction('textRules', ['description' => 'off', 'meta_title' => 'inherit', 'meta_description' => 'inherit'])
            ->assertSee(__('ai.texts.levels.product'));

        $this->product->refresh();
        // MySQL has its own order of languages.
        $this->assertEqualsCanonicalizing(['uk' => self::TITLE, 'ru' => 'Стол Nordo'], $this->product->meta_title_translations);
        $this->assertSame('Стол Nordo', $this->product->meta_title_translations['ru']);
        $this->assertSame('Стіл для опту', ProductChannelText::query()->sole()->text);
        $this->assertSame(['description' => 'off'], ProductContentSetting::query()->sole()->rules);

        Livewire::test(EditProduct::class, ['record' => $this->product->id])
            ->callAction('editText', ['text' => ''], ['field' => 'meta_title', 'locale' => 'uk', 'channel' => $account->id]);
        $this->assertSame(0, ProductChannelText::query()->count());

        // The source owns the common text in the main language of its product.
        $this->product->forceFill(['onec_guid' => 'source-1'])->save();
        Livewire::test(EditProduct::class, ['record' => $this->product->id])
            ->assertActionHidden(TestAction::make('editText')->arguments(['field' => 'meta_title', 'locale' => 'uk', 'channel' => '']))
            ->assertActionVisible(TestAction::make('editText')->arguments(['field' => 'meta_title', 'locale' => 'ru', 'channel' => '']));
    }

    #[Test]
    public function settings_are_published_and_start_nothing(): void
    {
        Http::fake();
        Queue::fake();
        $account = $this->channel(ownTexts: false);
        $this->actingAs($this->editor);

        $page = Livewire::test(ManageTexts::class)->assertSee('Опт')->assertSee(__('ai.texts.order.title'));
        $sets = $page->get('data.sets');
        [$first, $second] = array_keys($sets);
        $page->set("data.sets.$first.brands", [$this->brand->id])->set("data.sets.$second.brands", [$this->brand->id])
            ->callAction('saveDraft')->assertHasErrors('data.sets');
        $page->set("data.sets.$second.brands", [])->set('data.channels.'.array_key_first($page->get('data.channels')).'.own_texts', true)
            ->callAction('publish')->assertHasNoErrors();

        $settings = AiProcessVersion::ownedBy($this->workspace, 'texts')->latest('version')->first()->settings;
        $this->assertSame([(string) $this->brand->id], $settings['sets'][0]['brands']);
        $this->assertSame(['description' => 'off'], $settings['sets'][0]['rules']);
        $this->assertSame([(string) $account->id], array_keys(app(TextRules::class)->channelsWithOwnTexts($this->workspace)));
        $this->assertFalse(app(TextRules::class)->for($this->workspace, [$this->product])[$this->product->id]['description']->isOn);
        Http::assertNothingSent();
        Queue::assertNothingPushed();
    }
}
