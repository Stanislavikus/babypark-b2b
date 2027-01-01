<?php

namespace Tests\Feature\Ai;

use App\Enums\AiFailure;
use App\Enums\AiUsageOutcome;
use App\Enums\AttributeDataType;
use App\Enums\AttributeScope;
use App\Enums\AttributeStatus;
use App\Enums\AttributeStorageType;
use App\Enums\BrandSourceReason;
use App\Enums\BrandSourceState;
use App\Enums\FieldObjectType;
use App\Models\AiConnection;
use App\Models\AiModel;
use App\Models\AiUsageEntry;
use App\Models\AttributeGroup;
use App\Models\Brand;
use App\Models\BrandSource;
use App\Models\Category;
use App\Models\ConnectorAccount;
use App\Models\FieldBinding;
use App\Models\FieldDefinition;
use App\Models\Product;
use App\Models\ProductCharacteristicPage;
use App\Models\ProductType;
use App\Models\ProductTypeFieldPlacement;
use App\Models\ProductTypeGroupPlacement;
use App\Services\Ai\AiCall;
use App\Services\Ai\AiCallFailed;
use App\Services\Ai\AiCost;
use App\Services\Ai\AiGateway;
use App\Services\Ai\Attributes\AttributeConsensus;
use App\Services\Ai\Attributes\AttributeField;
use App\Services\Ai\Attributes\AttributeFields;
use App\Services\Ai\Attributes\AttributeFinding;
use App\Services\Ai\Attributes\AttributeReport;
use App\Services\Ai\Attributes\AttributeResearch;
use App\Services\Ai\Attributes\AttributeSubject;
use App\Services\Ai\Attributes\EvidenceLevel;
use App\Services\Ai\Attributes\PageReader;
use App\Services\Ai\Attributes\PdfPageReader;
use App\Services\Ai\Attributes\ResearchMemory;
use App\Support\Connectors\Transport\ConnectorHttpResult;
use App\Support\Connectors\Transport\ConnectorHttpTransport;
use App\Support\Connectors\Transport\ConnectorOutboundRequest;
use Database\Seeders\CanonicalActiveFieldSeeder;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;

/** A shop of computer accessories on purpose: nothing here may depend on the trade of the first client. */
final class AttributeResearchTest extends AiTestCase
{
    private const string MAKER = 'https://maker.example/m185';

    private const string SHOP = 'https://shop.example/mouse-m185';

    private const string SEARCH = 'https://google.serper.dev/*';

    /** @var list<string> addresses that were opened */
    private array $visited = [];

    /** @var array<string, list<string>>|null what the search finds now instead of what it found at first */
    private ?array $foundNow = null;

    /** @var list<array<string, mixed>>|null what the second model answers instead of its usual verdicts */
    private ?array $verdicts = null;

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

    /**
     * An internet of these pages, and models that answer by the task they are given.
     *
     * @param  array<string, string|int>  $pages  address => text of the page, or the status it refuses with
     * @param  array<string, array{string, string}>  $roles  address => role and name; without it the page is the product itself
     * @param  array<string, list<array{string, string, string, string}>>  $stated  address => field, value, quote, laboratory
     * @param  array<string, array<string, string>>  $passports  code of the field => what differs from an ordinary field
     * @param  array<string, int>  $choices  code of the field => number of the offered value, the first one without it
     * @param  array<string, list<string>>  $results  part of the query => addresses found; the rest finds nothing
     */
    private function internet(array $pages, array $roles = [], array $stated = [], array $passports = [], array $choices = [], array $results = []): AiModel
    {
        $this->budget('10');
        $connection = AiConnection::query()->create(['driver' => 'serper', 'label' => 'Search', 'credentials' => ['api_key' => 'k'], 'is_enabled' => true]);
        $this->assertTrue($connection->exists);
        $this->app->instance(ConnectorHttpTransport::class, new class($pages, $this->visited) implements ConnectorHttpTransport
        {
            public function __construct(private array $pages, private array &$visited) {}

            public function send(ConnectorOutboundRequest $request): ConnectorHttpResult
            {
                $url = (string) $request->request->getUri();
                $this->visited[] = $url;
                $page = $this->pages[$url] ?? 404;

                return new ConnectorHttpResult(is_int($page) ? $page : 200, ['Content-Type' => ['text/html; charset=utf-8']],
                    is_int($page) ? '' : '<html><head><title>'.$page.'</title></head><body><p>'.$page.'</p><p>'.str_repeat('Good things for the desk of every office worker. ', 10).'</p></body></html>');
            }
        });
        $results = $results === [] ? ['Миша' => array_keys($pages)] : $results;

        Http::fake([
            self::SEARCH => function (Request $request) use ($results, $pages) {
                $results = $this->foundNow ?? $results;
                $urls = array_merge(...array_values(array_filter($results, static fn (string $part): bool => str_contains((string) $request['q'], $part), ARRAY_FILTER_USE_KEY)), ...[[]]);

                return Http::response(['organic' => array_map(static fn (string $url): array => ['link' => $url.'?srsltid=x1', 'title' => 'Logi M185', 'snippet' => is_int($pages[$url]) ? 'Weight: 75.2 g' : 'Mouse'], $urls)]);
            },
            self::ANTHROPIC => function (Request $request) use ($roles, $stated, $passports, $choices) {
                $prompt = self::prompt($request);
                $answer = match (true) {
                    isset($prompt['language']) => ['fields' => array_map(static fn (array $field): array => [
                        'field' => $field['field'], 'from' => 'product', 'meaning' => 'The '.$field['field'], 'words' => 'слово '.$field['field'], 'english' => $field['field'], 'where' => '', ...$passports[$field['field']] ?? [],
                    ], $prompt['fields'])],
                    isset($prompt['wanted']['name'], $prompt['pages']) => ['model' => 'M185', 'pages' => array_map(static fn (array $page): array => [
                        'page' => $page['page'], 'role' => $roles[$page['url']][0] ?? 'same', 'name' => $roles[$page['url']][1] ?? 'Logi M185',
                    ], $prompt['pages'])],
                    isset($prompt['quotes']) => ['verdicts' => $this->verdicts ?? array_map(static fn (array $item): array => ['item' => $item['item'], 'is_said' => ! str_contains($item['quote'], 'holiday')], array_values(array_filter($prompt['quotes'], static fn (array $item): bool => ! str_contains($item['quote'], 'forgotten'))))],
                    isset($prompt['items']) => ['decisions' => array_map(static fn (array $item): array => ['field' => $item['field'], 'choice' => $choices[$item['field']] ?? 0], $prompt['items'])],
                    default => ['values' => array_merge(...array_map(static fn (array $page): array => array_map(
                        static fn (array $seen): array => ['field' => $seen[0], 'value' => $seen[1], 'page' => $page['page'], 'quote' => $seen[2], 'laboratory' => $seen[3] ?? ''],
                        array_values(array_filter($stated[$page['url']] ?? [], static fn (array $seen): bool => in_array($seen[0], array_column($prompt['fields'], 'field'), true))),
                    ), $prompt['pages']))],
                };

                return Http::response($this->anthropicAnswer(json_encode($answer, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)));
            },
        ]);

        return $this->aiModel();
    }

    /** @return array<string, mixed> */
    private static function prompt(Request $request): array
    {
        return json_decode($request['messages'][0]['content'][0]['text'] ?? $request['messages'][0]['content'], true, flags: JSON_THROW_ON_ERROR);
    }

    #[Test]
    public function an_address_hidden_by_the_search_engine_is_no_page(): void
    {
        $this->budget('10');
        AiConnection::query()->create(['driver' => 'serper', 'label' => 'Search', 'credentials' => ['api_key' => 'k'], 'is_enabled' => true]);
        Http::fake([self::SEARCH => Http::response(['organic' => array_map(static fn (string $url): array => ['link' => $url, 'title' => 'Mouse'], [
            'https://www.google.com/goto?url=CAESa', 'https://google.com/goto?url=CAESb', 'https://www.google.com.ua/url?q=x', 'https://shop.google/product/1', 'https://desk.example/mouse',
        ])])]);

        $found = app(ResearchMemory::class)->search($this->workspace, 'Logi M185', 'UA', 'uk');

        $this->assertSame(['https://shop.google/product/1', 'https://desk.example/mouse'], array_column($found, 'url'));
    }

    /** @param list<AttributeField> $fields */
    private function research(array $fields, AiModel $model): AttributeReport
    {
        return app(AttributeResearch::class)->run($this->workspace, new AttributeSubject('Миша Logi M185 чорна', 'Logi', '5099206027299'), $fields, $model, $model);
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
    public function a_value_is_shown_with_its_sources_and_what_is_missing_is_searched_again(): void
    {
        $third = 'https://third.example/m185';
        $model = $this->internet(
            [self::MAKER => 'Logi M185. Weight: 75.2 g. Wireless.', self::SHOP => 'Миша Logi M185. Вага 75,2 г', $third => 'Logi M185. Made in China'],
            stated: [
                self::MAKER => [['weight', '75.2', 'Weight: 75.2 g'], ['connection', 'wireless', 'Wireless']],
                self::SHOP => [['weight', '75,2', 'Вага 75,2 г'], ['country', 'Польща', 'made up, not on the page']],
                $third => [['country', 'Китай', 'Made in China']],
            ],
            passports: ['cost' => ['from' => 'shop']],
            results: ['Миша' => [self::MAKER, self::SHOP], 'слово country' => [self::MAKER, $third]],
        );

        $report = $this->research($this->fields(), $model);

        // The price belongs to the shop: nobody looks for it.
        $this->assertSame(['weight' => 'two_sites', 'connection' => 'one_site', 'country' => 'one_site'], array_map(static fn (AttributeFinding $finding): string => $finding->level->value, $report->findings));
        $this->assertSame(['75.2', '1', 'cn'], array_column($report->findings, 'chosen'));
        $this->assertSame(['maker.example', 'shop.example'], $report->findings['weight']->candidates[0]['sites']);
        // Under the rule in force one site is still not enough.
        $this->assertSame([AttributeFinding::CONFIRMED, AttributeFinding::SINGLE], [$report->findings['weight']->status, $report->findings['connection']->status]);
        $this->assertSame([2, 3], array_column($report->rounds, 'answered'));

        // The words that are not on the page are kept for the report and prove nothing.
        $invented = array_column($report->findings['country']->candidates, null, 'value')['pl'];
        $this->assertSame([[], 'quote_not_on_page'], [$invented['sites'], $invented['sources'][0]['proof']]);

        // The second model is not asked about what two sites state without a rival, and every page is opened once.
        $judged = collect(Http::recorded())->map(static fn (array $pair): array => isset($pair[0]['messages']) ? self::prompt($pair[0]) : [])->firstWhere('items');
        $this->assertSame(['connection', 'country'], array_column($judged['items'], 'field'));
        $this->assertSame([self::MAKER, self::SHOP, $third], $this->visited);
        $this->assertEqualsWithDelta((float) AiUsageEntry::withoutWorkspaceScope()->sum('cost_usd'), (float) $report->costUsd, 0.000001);
        $this->assertSame(0, Product::query()->count());

        // The same question about the same evidence is not paid twice.
        $sent = count(Http::recorded());
        $again = $this->research($this->fields(), $model);
        $this->assertSame([$sent, '0.000000', $report->findings['weight']->chosen], [count(Http::recorded()), $again->costUsd, $again->findings['weight']->chosen]);
    }

    #[Test]
    public function the_codes_of_the_product_are_searched_and_every_page_says_which_search_found_it(): void
    {
        $model = $this->internet(
            [self::MAKER => 'Logi M185. Weight: 75.2 g', self::SHOP => 'Logi M185. Weight: 75.2 g'],
            stated: [self::MAKER => [['weight', '75.2', 'Weight: 75.2 g']], self::SHOP => [['weight', '75.2', 'Weight: 75.2 g']]],
            results: ['Миша' => [self::MAKER], '5099206027299' => [self::MAKER, self::SHOP], 'Logi 910-002238' => [self::SHOP]],
        );
        $weight = [new AttributeField('weight', 'Вага, г', 'decimal')];
        $run = fn (AttributeSubject $subject): AttributeReport => app(AttributeResearch::class)->run($this->workspace, $subject, $weight, $model, $model);

        $report = $run(new AttributeSubject('Миша Logi M185', 'Logi', '5099206027299', '910-002238'));
        $this->assertSame([self::MAKER => ['name', 'barcode'], self::SHOP => ['barcode', 'code']], array_column($report->pages, 'found_by', 'url'));
        $this->assertSame('two_sites', $report->findings['weight']->level->value);

        // Without the codes the second site is not found.
        $this->assertSame('one_site', $run(new AttributeSubject('Миша Logi M185', 'Logi'))->findings['weight']->level->value);
    }

    #[Test]
    public function the_second_search_looks_for_what_one_site_says_and_not_for_numbers_that_differ(): void
    {
        [$second, $abroad] = ['https://second.example/m185', 'https://abroad.example/m185'];
        $model = $this->internet(
            [
                self::MAKER => 'Logi M185. Weight: 75.2 g. Wireless', self::SHOP => 'Logi M185. Weight: 90 g',
                $second => 'Logi M185. Wireless connection', $abroad => 'Logi M185. Made in China. Made in China for Logi',
            ],
            stated: [
                self::MAKER => [['weight', '75.2', 'Weight: 75.2 g'], ['connection', 'Wireless', 'Wireless']], self::SHOP => [['weight', '90', 'Weight: 90 g']],
                $second => [['connection', 'Wireless', 'Wireless connection']], $abroad => [['country', 'China', 'Made in China']],
            ],
            passports: ['cost' => ['from' => 'shop']],
            results: ['Миша' => [self::MAKER, self::SHOP], 'слово connection' => [$second], '8001234567897' => [$abroad]],
        );

        $report = app(AttributeResearch::class)->run($this->workspace, new AttributeSubject('Миша Logi M185', 'Logi', '8001234567897'), $this->fields(), $model, $model);

        $this->assertSame(['weight' => 'conflict', 'connection' => 'confirmed', 'country' => 'single'], array_map(static fn (AttributeFinding $finding): string => $finding->status, $report->findings));
        $asked = collect(Http::recorded())->map(static fn (array $pair): array => $pair[0]->data())->filter(static fn (array $sent): bool => isset($sent['q']));
        // The differing weight is named in no search, and what was found is told to none.
        $this->assertSame([], $asked->filter(static fn (array $sent): bool => str_contains($sent['q'], 'weight') || str_contains($sent['q'], 'Wireless'))->all());
        // The product is looked up where its barcode was registered and in English.
        $this->assertSame(['ua', 'it', 'gb'], $asked->where('q', '8001234567897')->pluck('gl')->map(strtolower(...))->values()->all());
        $this->assertContains('Logi M185 caratteristiche', $asked->pluck('q')->map(static fn (string $query): string => str_replace('Миша ', '', $query))->all());
    }

    #[Test]
    public function used_up_searches_are_named_as_no_money(): void
    {
        $model = $this->internet([self::MAKER => 'Logi M185'], stated: []);
        $this->swap(Factory::class, new Factory);
        Http::clearResolvedInstances();
        Http::fake([self::SEARCH => Http::response(['message' => 'Not enough credits', 'statusCode' => 400], 400), self::ANTHROPIC => Http::response($this->anthropicAnswer('{"fields":[]}'))]);

        $this->assertSame('no_credits', $this->research([new AttributeField('weight', 'Вага, г', 'decimal')], $model)->stopped);
    }

    #[Test]
    public function a_barcode_a_shop_made_for_itself_is_not_searched(): void
    {
        $public = static fn (string $barcode): ?string => (new AttributeSubject('M185', barcode: $barcode))->publicBarcode();

        $this->assertSame(['5099206027299', '012345678905', '40170725'], array_map($public, ['5099206027299', ' 012345678905 ', '40170725']));
        $this->assertSame([null, null, null, null], array_map($public, ['2990000100016', '0290000100019', '5099206027298', '']));
    }

    /** @return list<AttributeField> */
    private function fields(): array
    {
        return [
            new AttributeField('weight', 'Вага, г', 'decimal', true),
            new AttributeField('connection', 'Підключення', 'select', true, ['1' => 'Wireless ', '2' => 'Wired']),
            new AttributeField('country', 'Країна виробництва', 'select', false, ['cn' => 'China', 'pl' => 'Poland']),
            new AttributeField('cost', 'Закупівельна ціна', 'decimal'),
        ];
    }

    #[Test]
    public function a_page_proves_only_what_its_role_allows(): void
    {
        $dock = 'https://maker.example/dock-for-m185';
        $next = 'https://one.example/dock-for-m185-2';
        $lab = 'https://lab.example/mice';
        $other = 'https://other.example/p/1';
        $model = $this->internet(
            [$dock => 'Dock for the Logi M185 mouse. Weight 40 g', $next => 'Dock and hub for M185 2', $lab => 'M185 2026: 1.8. Weight 75 g', $other => 'Hub for M185 2, weight 80 g'],
            [$dock => ['fits', 'Dock'], $next => ['fits', 'Dock'], $lab => ['test', 'Mice'], $other => ['version', 'Logi M185 2']],
            [
                $dock => [['dock', 'Yes', 'Dock for the Logi M185 mouse'], ['weight', '40', 'Weight 40 g']],
                $lab => [['score', '1.8', 'M185 2026: 1.8', 'Lab'], ['weight', '75', 'Weight 75 g']],
                // The accessory of the next generation, once under the wrong role and once under the right one.
                $next => [['hub', 'Yes', 'Dock and hub for M185 2']], $other => [['hub', 'Yes', 'Hub for M185 2']],
            ],
            ['dock' => ['from' => 'compatibility'], 'hub' => ['from' => 'compatibility'], 'score' => ['from' => 'test', 'laboratory' => 'LAB']],
        );

        $findings = $this->research([
            new AttributeField('weight', 'Вага, г', 'decimal'),
            new AttributeField('dock', 'Сумісна з док-станцією', 'select', options: ['1' => 'Yes', '0' => 'No']),
            new AttributeField('hub', 'Сумісна з хабом', 'select', options: ['1' => 'Yes', '0' => 'No']),
            new AttributeField('score', 'Оцінка лабораторії LAB', 'decimal'),
        ], $model)->findings;

        $this->assertSame(['weight' => null, 'dock' => '1', 'hub' => null, 'score' => '1.8'], array_map(static fn (AttributeFinding $finding): ?string => $finding->chosen, $findings));
        $this->assertSame([], $findings['hub']->candidates);
    }

    #[Test]
    public function the_word_of_another_version_is_learned_from_the_pages_and_a_result_belongs_to_its_laboratory(): void
    {
        [$version, $wrongDock, $dock, $mistaken] = ['https://one.example/kid', 'https://two.example/dock', 'https://three.example/dock', 'https://four.example/kid'];
        $model = $this->internet(
            [
                $version => 'M185 Kid mouse', $wrongDock => 'Dock for M185 Kid', $dock => 'Dock for M185 black',
                $mistaken => 'Logi M185 Kid, weight 60 g', self::SHOP => 'M185 grey. LAB score 1.8. Other Institute score 5.8',
            ],
            // The model took one page of the other version for the product itself.
            [$version => ['version', 'Logi M185 Kid'], $wrongDock => ['fits', 'Dock'], $dock => ['fits', 'Dock'], $mistaken => ['same', 'Logi M185 Kid'], self::SHOP => ['same', 'Logi M185 grey']],
            [
                $wrongDock => [['dock', 'Yes', 'Dock for M185 Kid']], $dock => [['dock', 'Yes', 'Dock for M185 black']], $mistaken => [['weight', '60', 'weight 60 g']],
                self::SHOP => [['score', '1.8', 'LAB score 1.8', 'LAB'], ['score', '5.8', 'Other Institute score 5.8', 'Other Institute']],
            ],
            ['dock' => ['from' => 'compatibility'], 'score' => ['from' => 'test', 'laboratory' => 'LAB']],
        );

        $findings = $this->research([
            new AttributeField('weight', 'Вага, г', 'decimal'),
            new AttributeField('dock', 'Сумісна з док-станцією', 'select', options: ['1' => 'Yes', '0' => 'No']),
            new AttributeField('score', 'Оцінка лабораторії LAB', 'decimal'),
        ], $model)->findings;

        $this->assertSame(['three.example'], $findings['dock']->candidates[0]['sites']);
        $this->assertSame([], $findings['weight']->candidates);
        $this->assertSame(['1.8'], array_column($findings['score']->candidates, 'value'));
    }

    #[Test]
    public function a_standard_taken_for_a_result_of_a_laboratory_is_still_read_from_the_page_of_the_product(): void
    {
        $model = $this->internet(
            [self::SHOP => 'Safety standard: ECE R129'],
            stated: [self::SHOP => [['standard', 'ECE R129', 'Safety standard: ECE R129']]],
            passports: ['standard' => ['from' => 'test', 'laboratory' => 'ECE']],
        );

        $finding = $this->research([new AttributeField('standard', 'Стандарт безпеки', 'select', options: ['1' => 'ECE R129', '2' => 'ECE R44/04'])], $model)->findings['standard'];

        $this->assertSame(['1'], array_column($finding->candidates, 'value'));
    }

    private function goods(array $of = []): Product
    {
        return Product::query()->create(['workspace_id' => $this->workspace->id, 'sku' => fake()->unique()->bothify('T-#####'), 'name' => 'Миша Logi M185 чорна', 'barcode_ean' => '5099206027299', 'is_active' => true, ...$of]);
    }

    /**
     * @param  list<AttributeField>  $fields
     * @param  list<string>|null  $found  addresses the search finds this time
     * @return array<string, AttributeFinding>
     */
    private function again(Product $product, array $fields, AiModel $model, ?array $found = null): array
    {
        $this->foundNow = $found === null ? null : ['M185' => $found];
        Cache::flush();

        return app(AttributeResearch::class)->run($this->workspace, AttributeSubject::ofProduct($product->refresh()), $fields, $model, $model)->findings;
    }

    #[Test]
    public function every_page_speaks_for_itself_and_the_answer_does_not_depend_on_the_order_of_the_searches(): void
    {
        [$one, $two, $other] = ['https://one.example/m185', 'https://two.example/m185', 'https://other.example/m185'];
        $say = static fn (string $weight): array => [['weight', $weight, "Weight: {$weight} g"]];
        $model = $this->internet([$one => 'Logi M185. Weight: 75.2 g', $two => 'Logi M185. Weight: 75.2 g', $other => 'Logi M185. Weight: 90 g'], stated: [$one => $say('75.2'), $two => $say('75.2'), $other => $say('90')]);
        $weight = [new AttributeField('weight', 'Вага, г', 'decimal', unit: 'g')];
        $read = static fn (): int => collect(Http::recorded())->filter(static fn (array $pair): bool => isset($pair[0]['messages']) && isset(self::prompt($pair[0])['product'], self::prompt($pair[0])['pages']))->count();

        $product = $this->goods();
        $this->assertSame(AttributeFinding::CONFIRMED, $this->again($product, $weight, $model, [$one, $two])['weight']->status);
        $paid = $read();
        // The next search finds only one of them: the other one still stands, and neither is paid for again.
        $this->assertSame([AttributeFinding::CONFIRMED, $paid], [$this->again($product, $weight, $model, [$one])['weight']->status, $read()]);
        $this->assertSame(AttributeFinding::CONFIRMED, $this->again($product, $weight, $model, [])['weight']->status);

        // A page with another number is not forgotten when it is found no more, whichever search came first.
        $this->assertSame(AttributeFinding::CONFLICT, $this->again($product, $weight, $model, [$other])['weight']->status);
        $this->assertSame(AttributeFinding::CONFLICT, $this->again($product, $weight, $model, [$one, $two])['weight']->status);
        $reversed = $this->goods(['barcode_ean' => '5099206027300', 'name' => 'Миша Logi M185 сіра']);
        $this->again($reversed, $weight, $model, [$other]);
        $this->assertSame(AttributeFinding::CONFLICT, $this->again($reversed, $weight, $model, [$one, $two])['weight']->status);

        // In another unit the same number is another weight: the pages are read again for it.
        $paid = $read();
        $this->assertSame([], array_filter($this->again($this->goods(['name' => 'Миша Logi M185']), $weight, $model, [$one, $two])['weight']->candidates, static fn (array $candidate): bool => $candidate['value'] === '90'));
        $this->again($product, [new AttributeField('weight', 'Вага', 'decimal', unit: 'kg')], $model, []);
        $this->assertGreaterThan($paid, $read());
    }

    #[Test]
    public function what_was_found_for_one_model_says_nothing_about_another_one_in_the_same_card(): void
    {
        $pages = ['https://one.example/m185', 'https://two.example/m185'];
        $model = $this->internet(array_fill_keys($pages, 'Logi M185. Weight: 75.2 g'), stated: array_fill_keys($pages, [['weight', '75.2', 'Weight: 75.2 g']]));
        $weight = [new AttributeField('weight', 'Вага, г', 'decimal')];
        $product = $this->goods();
        $this->assertSame('75.2', $this->again($product, $weight, $model, $pages)['weight']->value);

        $product->update(['barcode_ean' => '5099206021235']);
        $this->assertSame([], $this->again($product, $weight, $model, [])['weight']->candidates);
        // The evidence is not lost: the old product is there again with its barcode, under a name in other words of the shop.
        $product->update(['barcode_ean' => '5099206027299', 'name' => 'Бездротова мишка M185 Logi']);
        $this->assertSame('75.2', $this->again($product, $weight, $model, [])['weight']->value);
        $product->update(['name' => 'Миша Logi M185 Plus']);
        $this->assertSame([], $this->again($product, $weight, $model, [])['weight']->candidates);
    }

    #[Test]
    public function words_that_do_not_say_the_answer_are_no_witness_however_many_shops_repeat_them(): void
    {
        $pages = ['https://one.example/m185' => 'Logi M185 is ideal for a holiday', 'https://two.example/m185' => 'M185, the best for every holiday trip', 'https://three.example/m185' => 'Logi M185. Cabin luggage: yes'];
        $model = $this->internet($pages, stated: [
            'https://one.example/m185' => [['cabin', 'Yes', 'ideal for a holiday']], 'https://two.example/m185' => [['cabin', 'Yes', 'the best for every holiday trip']],
            'https://three.example/m185' => [['cabin', 'Yes', 'Cabin luggage: yes']],
        ]);
        $finding = $this->again($this->goods(), [new AttributeField('cabin', 'Cabin luggage', 'select', options: ['1' => 'Yes', '0' => 'No'])], $model, array_keys($pages))['cabin'];

        $this->assertSame([AttributeFinding::SINGLE, ['three.example']], [$finding->status, $finding->candidates[0]['sites']]);
        $this->assertEqualsCanonicalizing(['not_said', 'not_said', 'verified'], array_column($finding->candidates[0]['sources'], 'proof'));
        $asked = collect(Http::recorded())->map(static fn (array $pair): array => isset($pair[0]['messages']) ? self::prompt($pair[0])['quotes'] ?? [] : [])->flatten(1);
        $this->assertSame(['ideal for a holiday', 'the best for every holiday trip'], $asked->pluck('quote')->sort()->values()->all());
    }

    /** @param  list<array<string, mixed>>  $verdicts */
    #[Test]
    #[TestWith([[['item' => 0, 'is_said' => false], ['item' => 0, 'is_said' => true]], 'not_checked'])]
    #[TestWith([[['item' => 0, 'is_said' => true], ['item' => 0, 'is_said' => false]], 'not_checked'])]
    #[TestWith([[['item' => 0, 'is_said' => true], ['item' => 0, 'is_said' => true]], 'not_checked'])]
    #[TestWith([[['is_said' => true]], 'not_checked'])]
    #[TestWith([[['item' => [0], 'is_said' => true]], 'not_checked'])]
    #[TestWith([[['item' => 15, 'is_said' => true]], 'not_checked'])]
    #[TestWith([[['item' => 15, 'is_said' => false], ['item' => 0, 'is_said' => true]], 'verified'])]
    public function a_quote_is_proven_only_by_one_clear_verdict_of_its_own(array $verdicts, string $proof): void
    {
        $this->verdicts = $verdicts;
        $model = $this->internet(['https://one.example/m185' => 'Logi M185 closes like a cane'], stated: ['https://one.example/m185' => [['fold', 'Umbrella', 'closes like a cane']]]);
        $finding = $this->again($this->goods(), [new AttributeField('fold', 'Folding', 'select', options: ['1' => 'Book', '2' => 'Umbrella'])], $model, ['https://one.example/m185'])['fold'];

        $this->assertSame([$proof], array_column($finding->candidates[0]['sources'], 'proof'));
    }

    #[Test]
    public function the_version_after_a_comma_is_another_product(): void
    {
        $pages = ['https://one.example/m185', 'https://two.example/m185'];
        $model = $this->internet(array_fill_keys($pages, 'Logi M185, Gen 1. Weight: 75.2 g'), stated: array_fill_keys($pages, [['weight', '75.2', 'Weight: 75.2 g']]));
        $weight = [new AttributeField('weight', 'Вага, г', 'decimal')];
        $product = $this->goods(['name' => 'Миша Logi M185, Gen 1', 'barcode_ean' => null]);
        $this->assertSame('75.2', $this->again($product, $weight, $model, $pages)['weight']->value);
        $product->update(['name' => 'Миша Logi M185, Gen 2']);
        $this->assertNull($this->again($product, $weight, $model, [])['weight']->value);
        $product->update(['name' => 'Мишка Logi M185, сіра, GEN 1']);
        $this->assertSame('75.2', $this->again($product, $weight, $model, [])['weight']->value);
        $this->assertSame('Logi M185', (new AttributeSubject('Миша Logi M185, Gen 2'))->searchName());
    }

    #[Test]
    public function a_kept_verdict_of_an_older_question_is_asked_again(): void
    {
        $model = $this->internet(['https://one.example/m185' => 'Logi M185 closes like a cane'], stated: ['https://one.example/m185' => [['fold', 'Umbrella', 'closes like a cane']]]);
        $fields = [new AttributeField('fold', 'Folding', 'select', options: ['1' => 'Book', '2' => 'Umbrella'])];
        $product = $this->goods();
        $this->again($product, $fields, $model, ['https://one.example/m185']);
        $row = ProductCharacteristicPage::withoutWorkspaceScope()->sole();
        $stated = $row->stated;
        $this->assertTrue($stated[0]['is_said']);

        $row->update(['stated' => [[...$stated[0], 'is_said' => false]]]);
        $this->assertSame('not_said', $this->again($product, $fields, $model, [])['fold']->candidates[0]['sources'][0]['proof']);
        $row->update(['stated' => [[...$stated[0], 'is_said' => false, 'checked' => 'older']]]);
        $this->assertSame('verified', $this->again($product, $fields, $model, [])['fold']->candidates[0]['sources'][0]['proof']);
    }

    #[Test]
    public function a_quote_the_second_model_forgot_to_judge_still_speaks_against_the_others(): void
    {
        $pages = ['https://one.example/m185' => 'Logi M185. Folding: book', 'https://two.example/m185' => 'M185, folding: book', 'https://three.example/m185' => 'Logi M185 closes like a cane, forgotten words', 'https://four.example/m185' => 'Logi M185 is shut like a stick, forgotten words'];
        $model = $this->internet($pages, stated: [
            'https://one.example/m185' => [['fold', 'Book', 'Folding: book']], 'https://two.example/m185' => [['fold', 'Book', 'folding: book']],
            'https://three.example/m185' => [['fold', 'Umbrella', 'closes like a cane, forgotten words']], 'https://four.example/m185' => [['fold', 'Umbrella', 'is shut like a stick, forgotten words']],
        ]);
        $finding = $this->again($this->goods(), [new AttributeField('fold', 'Folding', 'select', options: ['1' => 'Book', '2' => 'Umbrella'])], $model, array_keys($pages))['fold'];

        $this->assertFalse($finding->isConfirmed());
        $this->assertEqualsCanonicalizing(['verified', 'verified', 'not_checked', 'not_checked'], array_merge(...array_map(static fn (array $candidate): array => array_column($candidate['sources'], 'proof'), $finding->candidates)));
    }

    #[Test]
    public function a_guess_of_the_model_about_a_field_takes_no_foreign_number_and_hides_no_required_field(): void
    {
        $pages = array_fill_keys(['https://one.example/m185', 'https://two.example/m185'], 'Logi M185. Other Institute score 5.8. Made in: Italy. Grip: rubber');
        $model = $this->internet($pages, stated: array_map(static fn (): array => [['score', '5.8', 'Other Institute score 5.8', 'Other Institute'], ['made', 'Italy', 'Made in: Italy'], ['grip', 'Rubber', 'Grip: rubber']], $pages),
            passports: ['score' => ['from' => 'test', 'laboratory' => ''], 'made' => ['from' => 'origin'], 'grip' => ['from' => 'shop']]);
        $findings = $this->again($this->goods(), [
            new AttributeField('score', 'Оцінка лабораторії LAB', 'decimal'), new AttributeField('made', 'Країна виробництва', 'select', options: ['7' => 'Italy', '8' => 'China']),
            new AttributeField('grip', 'Покриття', 'select', true, ['1' => 'Rubber', '2' => 'Plastic']),
        ], $model, array_keys($pages));

        $this->assertSame([], $findings['score']->candidates);
        // Shops repeat the country of the brand: it is offered and not taken.
        $this->assertSame([AttributeFinding::SINGLE, null, '7'], [$findings['made']->status, $findings['made']->value, $findings['made']->chosen]);
        $this->assertSame([AttributeFinding::CONFIRMED, '1'], [$findings['grip']->status, $findings['grip']->value]);
    }

    #[Test]
    public function only_a_confirmed_address_of_the_brand_and_the_category_is_the_manufacturer(): void
    {
        // The address of a shop may begin with the name of the brand.
        $shop = 'https://logi-shop.example/m185';
        $model = $this->internet([$shop => 'Weight: 80 g', self::MAKER => 'Weight: 75.2 g'], stated: [$shop => [['weight', '80 g', 'Weight: 80 g']], self::MAKER => [['weight', '75.2 g', 'Weight: 75.2 g']]]);
        $brand = Brand::query()->create(['workspace_id' => $this->workspace->id, 'name' => 'Logi']);
        [$mice, $chairs] = array_map(fn (string $name): int => Category::query()->create(['workspace_id' => $this->workspace->id, 'name' => $name])->id, ['Миші', 'Крісла']);
        $weight = fn (?int $category): AttributeFinding => app(AttributeResearch::class)->run(
            $this->workspace, new AttributeSubject('Миша Logi M185 чорна', 'Logi', '5099206027299', brandId: (string) $brand->id, categoryId: $category),
            // A list: for numbers a shop with another one is a dispute also against the manufacturer.
            [new AttributeField('weight', 'Вага', 'select', options: ['80' => '80 g', '75.2' => '75.2 g'])], $model, $model,
        )->findings['weight'];
        $source = BrandSource::query()->create([
            'workspace_id' => $this->workspace->id, 'brand_id' => $brand->id, 'host' => 'maker.example', 'path' => '', 'reason' => BrandSourceReason::Person,
            'state' => BrandSourceState::Proposed, 'for_all_categories' => false, 'takes_facts' => true, 'for_buyers' => false,
        ]);
        $source->categories()->attach($mice, ['workspace_id' => $this->workspace->id]);
        $this->assertSame([AttributeFinding::CONFLICT, EvidenceLevel::Disputed], [$weight($mice)->status, $weight($mice)->level]);

        $source->update(['state' => BrandSourceState::Confirmed]);
        $this->assertSame([AttributeFinding::CONFIRMED, '75.2', EvidenceLevel::Manufacturer], [$weight($mice)->status, $weight($mice)->chosen, $weight($mice)->level]);
        $this->assertSame(EvidenceLevel::Disputed, $weight($chairs)->level);

        // A section of a site that belongs to several brands: its other pages are not of this brand.
        $source->update(['path' => '/logi']);
        $this->assertSame(EvidenceLevel::Disputed, $weight($mice)->level);
    }

    #[Test]
    public function the_country_of_a_brand_comes_from_its_card_and_from_no_shop(): void
    {
        $this->seed(CanonicalActiveFieldSeeder::class);
        $said = [['origin', 'Italy', 'Brand country: Italy'], ['made', 'Italy', 'Made in: Italy']];
        $model = $this->internet(['https://one.example/m185' => 'Brand country: Italy. Made in: Italy', 'https://two.example/m185' => 'Brand country: Italy. Made in: Italy'], stated: ['https://one.example/m185' => $said, 'https://two.example/m185' => $said]);
        $brand = Brand::query()->create(['workspace_id' => $this->workspace->id, 'name' => 'Logi']);
        $options = ['7' => 'Італія', '8' => 'Швейцарія'];
        $search = fn (): array => app(AttributeResearch::class)->run($this->workspace, new AttributeSubject('Миша Logi M185 чорна', 'Logi', '5099206027299', brandId: (string) $brand->id), [
            new AttributeField('origin', 'x - Країна реєстрації бренду', 'select', options: $options), new AttributeField('made', 'Країна виробництва', 'select', options: $options),
        ], $model, $model)->findings;

        $findings = $search();
        $this->assertSame([null, '7'], [$findings['origin']->value, $findings['made']->value]);
        $this->assertSame(['7'], array_column($findings['origin']->candidates, 'value'));

        $statuses = static fn (AttributeFinding $finding): array => array_values(array_unique(array_column($finding->policies, 'status')));
        $this->assertNotContains(AttributeFinding::CONFIRMED, $statuses($findings['origin']));
        $this->assertContains(AttributeFinding::CONFIRMED, $statuses($findings['made']));

        $brand->update(['country_code' => 'CH']);
        $origin = $search()['origin'];
        $this->assertSame(['8', EvidenceLevel::BrandCard, [AttributeFinding::CONFIRMED]], [$origin->value, $origin->level, $statuses($origin)]);
    }

    #[Test]
    public function the_second_model_may_reject_a_value_and_an_extract_of_a_closed_page_stays_apart(): void
    {
        $closed = 'https://closed.example/m185';
        $model = $this->internet(
            [self::MAKER => 'Logi M185. Package 120 g', $closed => 403, 'https://www.ours.example/m185' => 'Logi M185. Weight: 99 g'],
            stated: ['https://www.ours.example/m185' => [['weight', '99', 'Weight: 99 g']], self::MAKER => [['height', '120', 'Package 120 g']], $closed => [['weight', '75.2', 'Weight: 75.2 g']]],
            choices: ['height' => -1],
        );
        // The own site of the shop is found too, and is not asked: it repeats what the shop wrote.
        ConnectorAccount::factory()->create(['workspace_id' => $this->workspace->id, 'base_url' => 'https://ours.example']);

        $findings = $this->research([new AttributeField('weight', 'Вага, г', 'decimal'), new AttributeField('height', 'Висота, мм', 'decimal')], $model)->findings;

        $this->assertSame([EvidenceLevel::Extract, '75.2', AttributeFinding::MISSING], [$findings['weight']->level, $findings['weight']->chosen, $findings['weight']->status]);
        $this->assertSame([EvidenceLevel::None, null], [$findings['height']->level, $findings['height']->chosen]);
        $this->assertSame([self::MAKER, $closed], $this->visited);
    }

    #[Test]
    public function a_search_that_can_no_longer_be_paid_keeps_what_was_found_before(): void
    {
        config(['ai_gateway.characteristics_rule' => AttributeConsensus::PRIMARY_OR_TWO]);
        $model = $this->internet([self::MAKER => 'Weight: 75.2 g'], stated: [self::MAKER => [['weight', '75.2', 'Weight: 75.2 g']]]);
        // The limit is reached at the second model, whose answer is reserved at its highest price.
        $this->budget('0.1');

        $report = $this->research([new AttributeField('weight', 'Вага, г', 'decimal')], $model);

        $this->assertSame(AiFailure::BudgetExceeded->value, $report->stopped);
        $this->assertSame([AttributeFinding::SINGLE, null], [$report->findings['weight']->status, $report->findings['weight']->chosen]);
    }

    #[Test]
    public function a_search_that_was_stopped_proves_no_more_by_one_site_than_a_finished_one(): void
    {
        config(['ai_gateway.characteristics_rule' => AttributeConsensus::BEST_SUPPORTED]);
        $shop = 'https://shop.example/m185';
        $model = $this->internet([$shop => 'Logi M185. Weight: 75.2 g. Height: 12 mm. Height: 14 mm'], stated: [$shop => [['weight', '75.2', 'Weight: 75.2 g'], ['height', '12', 'Height: 12 mm'], ['height', '14', 'Height: 14 mm']]]);
        $this->budget('0.1');

        $report = $this->research([new AttributeField('weight', 'Вага, г', 'decimal', safety: true), new AttributeField('height', 'Висота, мм', 'decimal')], $model);

        $this->assertSame(AiFailure::BudgetExceeded->value, $report->stopped);
        $this->assertSame([AttributeFinding::SINGLE, null, '75.2'], [$report->findings['weight']->status, $report->findings['weight']->value, $report->findings['weight']->chosen]);
    }

    #[Test]
    public function a_data_sheet_is_read_and_a_broken_file_is_not(): void
    {
        $stream = 'BT /F1 12 Tf 72 700 Td (Weight: 75.2 g) Tj ET';
        $pdf = "%PDF-1.4\n";
        $places = [];
        foreach ([
            '<< /Type /Catalog /Pages 2 0 R >>', '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Contents 4 0 R /Resources << /Font << /F1 5 0 R >> >> >>',
            '<< /Length '.strlen($stream)." >>\nstream\n{$stream}\nendstream", '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
        ] as $number => $object) {
            $places[] = strlen($pdf);
            $pdf .= ($number + 1)." 0 obj\n{$object}\nendobj\n";
        }
        $table = strlen($pdf);
        $pdf .= "xref\n0 6\n0000000000 65535 f \n".implode('', array_map(static fn (int $place): string => sprintf("%010d 00000 n \n", $place), $places))
            ."trailer\n<< /Size 6 /Root 1 0 R >>\nstartxref\n{$table}\n%%EOF";

        $this->assertStringContainsString('Weight: 75.2 g', (string) app(PdfPageReader::class)->read($pdf)?->text);
        $this->assertNull(app(PdfPageReader::class)->read('%PDF-1.4 broken'));
    }

    #[Test]
    public function a_page_is_read_as_lines_of_name_and_value_without_menus(): void
    {
        $page = app(PageReader::class)->read('<html><head><title>M185</title><script type="application/ld+json">{"@type":"Product","name":"Logi M185","weight":"75.2 g"}</script></head><body>
            <nav><ul><li><a href="/a">Keyboards</a></li><li><a href="/b">Chairs</a></li></ul></nav><table><tr><td>Weight</td><td>75.2 g</td></tr></table><dl><dt>Color</dt><dd>grey</dd></dl></body></html>');

        $this->assertStringContainsString('Weight: 75.2 g', $page->text);
        $this->assertStringContainsString('Color: grey', $page->text);
        $this->assertStringNotContainsString('Chairs', $page->text);
        $this->assertStringContainsString('Logi M185', implode(' ', $page->data));
    }

    #[Test]
    public function the_button_of_a_part_is_its_heading_and_sizes_in_the_data_are_read_with_their_unit(): void
    {
        $page = app(PageReader::class)->read('<html><head><script type="application/ld+json">{"@type":"Product","name":"Billy","height":{"@type":"QuantitativeValue","value":106,"unitCode":"CMT"},"width":40,
            "isRelatedTo":[{"@type":"Product","name":"Oxberg","width":"39 cm"}]}</script></head><body><h1>Billy</h1><button aria-controls="a">Measurements</button><div id="a"><p>Height: 106 cm</p></div>
            <div><button aria-controls="b"><span>Packaging</span></button></div><div id="b"><p>Height: 6 cm</p></div><details><summary>Care</summary><p>Wipe with a cloth</p></details></body></html>');

        $this->assertStringContainsString("## Measurements\nHeight: 106 cm\n## Packaging\nHeight: 6 cm\n## Care\nWipe with a cloth", $page->text);
        $this->assertStringContainsString('height: 106 cm', implode("\n", $page->data));
        $this->assertStringNotContainsString('width', implode("\n", $page->data));
    }

    #[Test]
    public function the_command_takes_the_characteristics_from_the_product_type_and_pays_only_when_told(): void
    {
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
        $this->internet([self::MAKER => 'Wireless', self::SHOP => 'Підключення: Бездротове'], stated: [self::MAKER => [['mice_connection', 'Бездротове', 'Wireless']], self::SHOP => [['mice_connection', 'бездротове', 'Бездротове']]]);
        $subject = ['--name' => 'Миша Logi M185', '--brand' => 'Logi', '--type' => 'mice'];

        $this->artisan('products:research-attributes', $subject)->expectsOutputToContain('1 characteristics')->expectsOutputToContain('Highest cost')->assertSuccessful();
        Http::assertNothingSent();

        $file = tempnam(sys_get_temp_dir(), 'research');
        $this->artisan('products:research-attributes', [...$subject, '--pay' => true, '--json' => $file])
            ->expectsOutputToContain('two_sites    mice_connection = Бездротове (maker.example, shop.example)')->assertSuccessful();
        $this->assertSame('1', json_decode((string) file_get_contents($file), true)[0]['fields'][0]['chosen'] ?? null);
        unlink($file);
    }

    #[Test]
    public function only_characteristics_a_person_still_uses_are_searched_and_every_one_once(): void
    {
        $ids = ['workspace_id' => $this->workspace->id];
        $type = ProductType::withoutWorkspaceScope()->create([...$ids, 'code' => 'mice', 'localized_labels' => ['uk' => 'Миші'], 'status' => 'active', 'is_default' => false, 'structure_revision' => 1]);
        $groups = [];
        foreach (['active', 'archived'] as $order => $status) {
            $groups[$status] = ProductTypeGroupPlacement::withoutWorkspaceScope()->create([...$ids, 'product_type_id' => $type->id, 'sort_order' => $order, 'is_optional' => false, 'default_active' => true,
                'attribute_group_id' => AttributeGroup::withoutWorkspaceScope()->create([...$ids, 'code' => 'mice_'.$status, 'localized_labels' => ['uk' => 'Характеристики'], 'status' => $status])->id,
            ]);
        }
        $place = function (string $code, string $group = 'active', array $field = [], array $binding = [], array $objects = [FieldObjectType::Product]) use ($ids, $type, $groups): void {
            $definition = FieldDefinition::withoutWorkspaceScope()->create([...$ids, 'code' => 'mice_'.$code, 'data_type' => AttributeDataType::Text, 'scope' => AttributeScope::WorkspaceCustom,
                'localized_labels' => ['uk' => $code], 'is_localizable' => false, 'is_multi_value' => false, 'status' => AttributeStatus::Active, ...$field]);
            foreach ($objects as $object) {
                ProductTypeFieldPlacement::withoutWorkspaceScope()->create([...$ids, 'product_type_id' => $type->id, 'product_type_group_placement_id' => $groups[$group]->id, 'sort_order' => 1, 'required_for_completeness' => false,
                    'field_binding_id' => FieldBinding::withoutWorkspaceScope()->create([...$ids, 'object_type' => $object, 'storage_type' => AttributeStorageType::Dynamic, 'field_group' => 'characteristics',
                        'is_required' => false, 'is_filterable' => true, 'is_sortable' => false, 'visibility_settings' => ['admin' => true, 'b2b' => true, 'channels' => []], 'sort_order' => 1,
                        'status' => AttributeStatus::Active, 'field_definition_id' => $definition->id, ...$binding])->id,
                ]);
            }
        };
        $place('style', objects: [FieldObjectType::Product, FieldObjectType::ProductVariant]);
        $place('old_field', field: ['status' => AttributeStatus::Archived]);
        $place('old_binding', binding: ['status' => AttributeStatus::Archived]);
        $place('old_group', 'archived');
        $place('empty_list', field: ['data_type' => AttributeDataType::Select, 'validation_rules' => ['options' => []]]);

        $this->assertSame(['mice_style'], array_column(app(AttributeFields::class)->of($type), 'code'));
    }

    #[Test]
    public function a_product_without_a_decided_type_is_asked_only_common_characteristics(): void
    {
        $ids = ['workspace_id' => $this->workspace->id];
        ProductType::query()->where('is_default', false)->delete();
        $basic = ProductType::query()->where('is_default', true)->first()
            ?? ProductType::query()->create([...$ids, 'code' => 'basic_product', 'localized_labels' => ['uk' => 'Товар'], 'status' => 'active', 'is_default' => true, 'structure_revision' => 1]);
        $group = ProductTypeGroupPlacement::query()->create([...$ids, 'product_type_id' => $basic->id, 'sort_order' => 90, 'is_optional' => false, 'default_active' => true,
            'attribute_group_id' => AttributeGroup::query()->create([...$ids, 'code' => 'found', 'localized_labels' => ['uk' => 'Характеристики'], 'status' => 'active'])->id]);
        foreach (['common_thing' => null, 'dpi' => $this->workspace->id] as $code => $owner) {
            $definition = FieldDefinition::withoutWorkspaceScope()->create(['workspace_id' => $owner, 'code' => $code, 'data_type' => AttributeDataType::Text, 'scope' => $owner === null ? AttributeScope::System : AttributeScope::WorkspaceCustom,
                'localized_labels' => ['uk' => $code], 'is_localizable' => false, 'is_multi_value' => false, 'status' => AttributeStatus::Active]);
            $binding = FieldBinding::withoutWorkspaceScope()->create(['workspace_id' => $owner, 'object_type' => FieldObjectType::Product, 'storage_type' => AttributeStorageType::Dynamic, 'field_group' => 'characteristics',
                'is_required' => false, 'is_filterable' => true, 'is_sortable' => false, 'visibility_settings' => ['admin' => true, 'b2b' => true, 'channels' => []], 'sort_order' => 1, 'status' => AttributeStatus::Active, 'field_definition_id' => $definition->id]);
            ProductTypeFieldPlacement::query()->firstOrCreate(['product_type_id' => $basic->id, 'field_binding_id' => $binding->id], [...$ids, 'product_type_group_placement_id' => $group->id, 'sort_order' => 90, 'required_for_completeness' => false]);
        }
        $asked = fn (): array => array_values(array_intersect(array_column(app(AttributeFields::class)->of($basic), 'code'), ['common_thing', 'dpi']));

        // A shop with one type for everything: all its fields are its own.
        $this->assertEqualsCanonicalizing(['common_thing', 'dpi'], $asked());

        // «dpi» stands in no special type any more or never did; whose it is cannot be told, so it is not asked.
        ProductType::query()->create([...$ids, 'code' => 'mice', 'localized_labels' => ['uk' => 'Миші'], 'status' => 'active', 'is_default' => false, 'structure_revision' => 1]);
        $this->assertSame(['common_thing'], $asked());
    }
}
