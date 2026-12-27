<?php

namespace Tests\Feature\Ai;

use App\Enums\AiFailure;
use App\Enums\AiUsageOutcome;
use App\Enums\AttributeDataType;
use App\Enums\AttributeScope;
use App\Enums\AttributeStatus;
use App\Enums\AttributeStorageType;
use App\Enums\FieldObjectType;
use App\Models\AiUsageEntry;
use App\Models\AttributeGroup;
use App\Models\FieldBinding;
use App\Models\FieldDefinition;
use App\Models\Product;
use App\Models\ProductType;
use App\Models\ProductTypeFieldPlacement;
use App\Models\ProductTypeGroupPlacement;
use App\Services\Ai\AiCall;
use App\Services\Ai\AiCallFailed;
use App\Services\Ai\AiCost;
use App\Services\Ai\AiGateway;
use App\Services\Ai\Attributes\AttributeField;
use App\Services\Ai\Attributes\AttributeFinding;
use App\Services\Ai\Attributes\AttributeResearch;
use App\Services\Ai\Attributes\AttributeSubject;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;

/** A shop of computer accessories on purpose: nothing here may depend on the trade of the first client. */
final class AttributeResearchTest extends AiTestCase
{
    private const string MAKER = 'https://maker.example/m185';

    private const string SHOP = 'https://shop.example/mouse-m185';

    private const string OTHER = 'https://other.example/p/1';

    /** @return list<AttributeField> */
    private function fields(): array
    {
        return [
            new AttributeField('weight', 'Вага, г', 'decimal', true),
            new AttributeField('connection', 'Підключення', 'select', true, ['1' => 'Wireless ', '2' => 'Wired']),
            new AttributeField('country', 'Країна виробництва', 'select', false, ['cn' => 'China', 'pl' => 'Poland']),
        ];
    }

    /**
     * An answer of the provider in which the model searched and read pages by itself.
     *
     * @param  array<string, string>  $read  address => text of the page
     * @param  array<string, mixed>  $answer
     * @return array<string, mixed>
     */
    private function webAnswer(int $searches, array $read, array $answer): array
    {
        $content = [];
        for ($i = 1; $i <= $searches; $i++) {
            $content[] = ['type' => 'server_tool_use', 'id' => "srvtoolu_s{$i}", 'name' => 'web_search', 'input' => ['query' => 'm185']];
            $content[] = ['type' => 'web_search_tool_result', 'tool_use_id' => "srvtoolu_s{$i}", 'content' => [
                ['type' => 'web_search_result', 'url' => self::MAKER, 'title' => 'M185', 'encrypted_content' => 'x'],
            ]];
        }
        foreach (array_keys($read) as $i => $url) {
            $content[] = ['type' => 'server_tool_use', 'id' => "srvtoolu_f{$i}", 'name' => 'web_fetch', 'input' => ['url' => $url]];
            $content[] = ['type' => 'web_fetch_tool_result', 'tool_use_id' => "srvtoolu_f{$i}", 'content' => [
                'type' => 'web_fetch_result', 'url' => $url,
                'content' => ['type' => 'document', 'source' => ['type' => 'text', 'media_type' => 'text/plain', 'data' => $read[$url]]],
            ]];
        }
        $content[] = ['type' => 'text', 'text' => json_encode($answer, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)];

        return [...$this->anthropicAnswer(input: 20_000, output: 1_000), 'content' => $content];
    }

    /** @return array{url: string, kind: string, same_product: bool, note: string} */
    private static function page(string $url, bool $same = true, string $kind = 'shop'): array
    {
        return ['url' => $url, 'kind' => $kind, 'same_product' => $same, 'note' => ''];
    }

    /** @return array{field: string, value: string, url: string, quote: string} */
    private static function seen(string $field, string $value, string $url, string $quote): array
    {
        return ['field' => $field, 'value' => $value, 'url' => $url, 'quote' => $quote];
    }

    private function webCall(int $searches = 3, int $fetches = 2, string $driver = 'anthropic'): AiCall
    {
        $call = $this->aiCall($this->aiModel($driver));

        return new AiCall($call->model, $call->workspaceId, $call->task, $call->instructions, $call->prompt, $call->schema, $call->maxOutputTokens, webSearches: $searches, webFetches: $fetches);
    }

    #[Test]
    public function the_model_gets_the_web_tools_of_its_provider_and_its_searches_are_paid(): void
    {
        $this->budget('10');
        Http::fake([self::ANTHROPIC => Http::response($this->webAnswer(2, [self::MAKER => 'Weight: 75.2 g'], ['value' => 'ok']))]);

        $result = app(AiGateway::class)->run($this->webCall());

        $this->assertSame(2, $result->webSearches);
        $this->assertSame([self::MAKER => 'Weight: 75.2 g'], $result->pages);
        // 20 000 * $2 + 1 000 * $10 per million tokens, and two searches at $0.01.
        $this->assertSame('0.070000', $result->costUsd);
        $this->assertSame('0.070000', (string) AiUsageEntry::withoutWorkspaceScope()->sole()->cost_usd);
        Http::assertSent(static function (Request $request): bool {
            $tools = collect($request['tools'] ?? [])->keyBy('name');

            return $tools['web_search']['max_uses'] === 3
                && $tools['web_fetch']['max_uses'] === 2
                && $tools['web_fetch']['max_content_tokens'] === config('ai_gateway.web_tools.tokens_per_fetch');
        });
    }

    #[Test]
    public function the_highest_possible_bill_of_a_web_request_must_fit_the_budget_before_it_is_sent(): void
    {
        // Three searches alone are $0.03, and the pages are reserved at their largest size.
        $this->budget('0.03');
        Http::fake();

        try {
            app(AiGateway::class)->run($this->webCall());
            $this->fail('The request was sent.');
        } catch (AiCallFailed $failure) {
            $this->assertSame(AiFailure::BudgetExceeded, $failure->reason);
        }

        Http::assertNothingSent();
        $this->assertSame(AiUsageOutcome::BudgetBlocked, AiUsageEntry::withoutWorkspaceScope()->sole()->outcome);
    }

    #[Test]
    public function a_model_that_charges_more_for_a_long_prompt_is_billed_and_reserved_at_that_price(): void
    {
        config(['ai_gateway.long_prompts.claude-sonnet-5-6' => ['above' => 100_000, 'times' => '5']]);
        $model = $this->aiModel();
        $this->assertSame((string) $model->model_id, 'claude-sonnet-5-6');

        // 100 000 * $2 + 1 000 * $10 per million tokens; one token more and the whole request costs five times as much.
        $this->assertSame(['0.210000', '1.050010'], [AiCost::of($model, 100_000, 1_000), AiCost::of($model, 100_001, 1_000)]);

        // The pages the model may read make the prompt long, so the reserve is taken at the higher price: $1 is not enough.
        $this->budget('1');
        Http::fake();
        try {
            app(AiGateway::class)->run($this->webCall(searches: 6, fetches: 8));
            $this->fail('The request was sent.');
        } catch (AiCallFailed $failure) {
            $this->assertSame(AiFailure::BudgetExceeded, $failure->reason);
        }
        Http::assertNothingSent();
    }

    #[Test]
    public function a_provider_without_a_price_for_its_own_search_gets_no_web_request(): void
    {
        $this->budget('10');
        Http::fake();

        try {
            app(AiGateway::class)->run($this->webCall(driver: 'openai'));
            $this->fail('The request was sent.');
        } catch (AiCallFailed $failure) {
            $this->assertSame(AiFailure::WebToolsUnsupported, $failure->reason);
        }

        Http::assertNothingSent();
    }

    #[Test]
    public function a_value_is_confirmed_by_two_sites_and_the_rest_is_searched_again(): void
    {
        $this->budget('10');
        $model = $this->aiModel();
        Http::fakeSequence(self::ANTHROPIC)
            ->push($this->webAnswer(2, [self::MAKER => 'Weight: 75.2 g. Wireless.', self::SHOP => 'Вага 75,2 г'], [
                'pages' => [self::page(self::MAKER, kind: 'manufacturer'), self::page(self::SHOP), self::page(self::OTHER, same: false)],
                'observations' => [
                    self::seen('weight', '75.2', self::MAKER, 'Weight: 75.2 g'),
                    self::seen('weight', '75,2', self::SHOP, 'Вага 75,2 г'),
                    self::seen('connection', 'wireless', self::MAKER, 'Wireless'),
                    // Another model of the same mouse: the model itself said so, the value must not count.
                    self::seen('weight', '71.8', self::OTHER, '71.8 g'),
                    self::seen('country', 'Китай', self::SHOP, 'made up, not on the page'),
                ],
            ]))
            ->push($this->webAnswer(1, ['https://third.example/m185' => 'Бездротова миша'], [
                'pages' => [self::page('https://third.example/m185')],
                'observations' => [self::seen('connection', 'Wireless', 'https://third.example/m185', 'Бездротова')],
            ]))
            ->push($this->webAnswer(1, [], ['pages' => [], 'observations' => []]));

        $report = app(AttributeResearch::class)->run($this->workspace, new AttributeSubject('Миша Logi M185', 'Logi', '5099206027299'), $this->fields(), $model);

        $weight = $report->findings['weight'];
        $this->assertSame([AttributeFinding::CONFIRMED, '75.2'], [$weight->status, $weight->value]);
        $this->assertSame(['maker.example', 'shop.example'], $weight->candidates[0]['sites']);
        $this->assertSame(['verified', 'verified'], array_column($weight->candidates[0]['sources'], 'proof'));

        // One site after the first round, a second site in the next one.
        $connection = $report->findings['connection'];
        $this->assertSame([AttributeFinding::CONFIRMED, '1'], [$connection->status, $connection->value]);
        $this->assertSame([1, 2, 2], array_column($report->rounds, 'confirmed'));

        // The quote is not on the page the model named: the value is kept for the report and proves nothing.
        $country = $report->findings['country'];
        $this->assertSame([AttributeFinding::MISSING, null], [$country->status, $country->value]);
        $this->assertSame(['cn', [], 'quote_not_on_page'], [$country->candidates[0]['value'], $country->candidates[0]['sites'], $country->candidates[0]['sources'][0]['proof']]);

        Http::assertSentCount(3);
        $second = Http::recorded()[1][0];
        $prompt = json_decode($second['messages'][0]['content'][0]['text'] ?? $second['messages'][0]['content'], true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(['connection', 'country'], array_column($prompt['fields'], 'field'));
        $this->assertSame('confirmed elsewhere needed', $prompt['to_find_again'][0]['state']);
        $this->assertContains(self::MAKER, $prompt['already_read']);
        // 4 searches at $0.01 and three answers of $0.05 in tokens.
        $this->assertSame('0.190000', $report->costUsd);
        $this->assertSame(0, Product::query()->count());
    }

    #[Test]
    public function a_round_that_cannot_be_paid_keeps_what_was_found_before(): void
    {
        $model = $this->aiModel();
        $research = app(AttributeResearch::class);
        $call = $research->call($this->workspace, new AttributeSubject('Миша Logi M185'), $this->fields(), $model, 6, 8);
        $this->assertSame(6, $call->webSearches);
        // Enough for one round at its highest price, not for two.
        $this->budget('0.6');
        Http::fakeSequence(self::ANTHROPIC)->push($this->webAnswer(1, [self::MAKER => 'Weight: 75.2 g'], [
            'pages' => [self::page(self::MAKER)],
            'observations' => [self::seen('weight', '75.2', self::MAKER, 'Weight: 75.2 g')],
        ]));

        $report = $research->run($this->workspace, new AttributeSubject('Миша Logi M185'), $this->fields(), $model);

        $this->assertSame(AiFailure::BudgetExceeded->value, $report->stopped);
        $this->assertSame(AttributeFinding::SINGLE, $report->findings['weight']->status);
        $this->assertSame(['single' => 1, 'missing' => 2], $report->counts());
        Http::assertSentCount(1);
    }

    #[Test]
    public function the_command_takes_the_characteristics_from_the_product_type_and_pays_only_when_told(): void
    {
        $this->budget('10');
        $this->aiModel();
        $ids = ['workspace_id' => $this->workspace->id];
        $type = ProductType::withoutWorkspaceScope()->create([...$ids, 'code' => 'mice', 'localized_labels' => ['uk' => 'Миші'], 'status' => 'active', 'is_default' => false, 'structure_revision' => 1]);
        $group = ProductTypeGroupPlacement::withoutWorkspaceScope()->create([...$ids, 'product_type_id' => $type->id, 'sort_order' => 1, 'is_optional' => false, 'default_active' => true,
            'attribute_group_id' => AttributeGroup::withoutWorkspaceScope()->create([...$ids, 'code' => 'mice_group', 'localized_labels' => ['uk' => 'Характеристики'], 'status' => 'active'])->id,
        ]);
        foreach (['connection' => 'characteristics', 'cost' => 'pricing'] as $code => $fieldGroup) {
            ProductTypeFieldPlacement::withoutWorkspaceScope()->create([...$ids, 'product_type_id' => $type->id, 'product_type_group_placement_id' => $group->id, 'sort_order' => 1, 'required_for_completeness' => true,
                'field_binding_id' => FieldBinding::withoutWorkspaceScope()->create([...$ids, 'object_type' => FieldObjectType::Product, 'storage_type' => AttributeStorageType::Dynamic, 'field_group' => $fieldGroup,
                    'is_required' => false, 'is_filterable' => true, 'is_sortable' => false, 'visibility_settings' => ['admin' => true, 'b2b' => true, 'channels' => []], 'sort_order' => 1, 'status' => AttributeStatus::Active,
                    'field_definition_id' => FieldDefinition::withoutWorkspaceScope()->create([...$ids, 'code' => 'mice_'.$code, 'data_type' => AttributeDataType::Select, 'scope' => AttributeScope::WorkspaceCustom,
                        'localized_labels' => ['uk' => 'Підключення'], 'is_localizable' => false, 'is_multi_value' => false, 'status' => AttributeStatus::Active,
                        'validation_rules' => ['options' => [['code' => '1', 'labels' => ['uk' => 'Бездротове']], ['code' => '2', 'labels' => ['uk' => 'Дротове']]]],
                    ])->id,
                ])->id,
            ]);
        }
        Http::fake([self::ANTHROPIC => Http::response($this->webAnswer(1, [self::MAKER => 'Wireless', self::SHOP => 'Підключення: Бездротове'], [
            'pages' => [self::page(self::MAKER), self::page(self::SHOP)],
            'observations' => [self::seen('mice_connection', 'Бездротове', self::MAKER, 'Wireless'), self::seen('mice_connection', 'бездротове', self::SHOP, 'Бездротове')],
        ]))]);
        $subject = ['--name' => 'Миша Logi M185', '--brand' => 'Logi', '--type' => 'mice', '--rounds' => 0];

        $this->artisan('products:research-attributes', $subject)->expectsOutputToContain('1 characteristics')->expectsOutputToContain('Highest cost')->assertSuccessful();
        Http::assertNothingSent();

        $file = tempnam(sys_get_temp_dir(), 'research');
        $this->artisan('products:research-attributes', [...$subject, '--pay' => true, '--json' => $file])
            ->expectsOutputToContain('confirmed  mice_connection = Бездротове (maker.example, shop.example)')->assertSuccessful();
        Http::assertSentCount(1);
        $this->assertSame('1', json_decode((string) file_get_contents($file), true)[0]['fields'][0]['value'] ?? null);
        unlink($file);
    }
}
