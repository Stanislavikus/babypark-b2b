<?php

namespace Tests\Feature\Ai;

use App\Enums\AiFailure;
use App\Enums\AiUsageOutcome;
use App\Models\AiConnection;
use App\Models\AiModel;
use App\Models\AiUsageEntry;
use App\Services\Ai\AiBudgetGuard;
use App\Services\Ai\AiCall;
use App\Services\Ai\AiCallFailed;
use App\Services\Ai\AiGateway;
use Closure;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Finder\Finder;

final class AiGatewayTest extends AiTestCase
{
    #[Test]
    public function anthropic_receives_the_connection_key_and_schema_and_the_real_cost_is_recorded(): void
    {
        $this->budget('10');
        Http::fake([self::ANTHROPIC => Http::response($this->anthropicAnswer())]);

        $result = app(AiGateway::class)->run($this->aiCall($this->aiModel()));

        $this->assertSame(['value' => 'Привіт'], $result->data);
        // 100 * $2 + 50 * $10 per million tokens.
        $this->assertSame('0.000700', $result->costUsd);
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool => $request->hasHeader('x-api-key', self::KEY)
            && $request['model'] === 'claude-sonnet-5-6'
            && $request['max_tokens'] === 1_000
            && str_contains($request->body(), '"value"'));
        $entry = AiUsageEntry::withoutWorkspaceScope()->sole();
        $this->assertSame(AiUsageOutcome::Ok, $entry->outcome);
        $this->assertSame('0.000700', (string) $entry->cost_usd);
        $this->assertSame([100, 50], [$entry->input_tokens, $entry->output_tokens]);
    }

    #[Test]
    public function a_price_changed_after_the_call_was_built_is_used_for_the_real_cost(): void
    {
        $this->budget('10');
        Http::fake([self::ANTHROPIC => Http::response($this->anthropicAnswer())]);
        $call = $this->aiCall($this->aiModel());
        AiModel::query()->findOrFail($call->model->id)->update([
            'input_price_per_mtok' => '4',
            'output_price_per_mtok' => '20',
        ]);

        $result = app(AiGateway::class)->run($call);

        $this->assertSame('0.001400', $result->costUsd);
        $this->assertSame('0.001400', (string) AiUsageEntry::withoutWorkspaceScope()->sole()->cost_usd);
    }

    #[Test]
    public function gemini_receives_the_connection_key_and_its_thinking_tokens_are_paid(): void
    {
        $this->budget('10');
        Http::fake([self::GEMINI => Http::response($this->geminiAnswer())]);

        $result = app(AiGateway::class)->run($this->aiCall($this->aiModel('gemini')));

        $this->assertSame(['value' => 'Привіт'], $result->data);
        Http::assertSent(fn (Request $request): bool => $request->hasHeader('x-goog-api-key', self::KEY)
            && ! str_contains($request->url(), self::KEY));
        $entry = AiUsageEntry::withoutWorkspaceScope()->sole();
        $this->assertSame([100, 80, 30], [$entry->input_tokens, $entry->output_tokens, $entry->thinking_tokens]);
        $this->assertSame('0.001000', (string) $entry->cost_usd);
    }

    #[Test]
    public function connections_share_one_budget_and_an_exceeding_call_is_never_sent(): void
    {
        // The reservation of one call is (1 010 * 2 + 1 000 * 10) / 1M, about $0.012.
        $this->budget('0.0125');
        Http::fake([
            self::ANTHROPIC => Http::response($this->anthropicAnswer(input: 100, output: 100)),
            self::GEMINI => Http::response($this->geminiAnswer()),
        ]);

        app(AiGateway::class)->run($this->aiCall($this->aiModel()));
        $this->assertFailure(AiFailure::BudgetExceeded, $this->aiCall($this->aiModel('gemini')));

        Http::assertSentCount(1);
        $this->assertSame(1, AiUsageEntry::withoutWorkspaceScope()->where('outcome', AiUsageOutcome::BudgetBlocked)->count());
    }

    #[Test]
    public function the_estimate_is_reserved_before_the_request_so_a_parallel_call_sees_it(): void
    {
        $this->budget('0.0125');
        $model = $this->aiModel();
        $parallel = null;
        Http::fake([self::ANTHROPIC => function () use ($model, &$parallel) {
            $this->assertSame(1, AiUsageEntry::withoutWorkspaceScope()->where('outcome', AiUsageOutcome::Reserved)->count());
            try {
                app(AiGateway::class)->run($this->aiCall($model));
            } catch (AiCallFailed $failure) {
                $parallel = $failure->reason;
            }

            return Http::response($this->anthropicAnswer());
        }]);

        app(AiGateway::class)->run($this->aiCall($model));

        $this->assertSame(AiFailure::BudgetExceeded, $parallel);
        Http::assertSentCount(1);
    }

    /** @return array<string, array{Closure(AiGatewayTest, AiModel): mixed, AiFailure}> */
    public static function closedSwitches(): array
    {
        return [
            'workspace off' => [fn (self $test) => $test->budget('10', enabled: false), AiFailure::WorkspaceDisabled],
            'closed by the platform' => [fn (self $test) => $test->budget('10', platformLimit: null), AiFailure::PlatformLimitNotSet],
            'connection off' => [fn (self $test, AiModel $model) => $model->aiConnection->update(['is_enabled' => false]), AiFailure::ConnectionDisabled],
            'model off' => [fn (self $test, AiModel $model) => AiModel::query()->find($model->id)->update(['is_enabled' => false]), AiFailure::ModelDisabled],
            'no price' => [fn (self $test, AiModel $model) => AiModel::query()->find($model->id)->update(['output_price_per_mtok' => null]), AiFailure::ModelWithoutPrice],
        ];
    }

    #[Test]
    #[DataProvider('closedSwitches')]
    public function a_closed_switch_stops_the_call_even_when_it_was_built_earlier(Closure $close, AiFailure $expected): void
    {
        $this->budget('10');
        $model = $this->aiModel();
        $call = $this->aiCall($model);
        $close($this, $model);
        Http::fake();

        $this->assertFailure($expected, $call);

        Http::assertNothingSent();
        $this->assertSame('0.000000', (string) AiUsageEntry::withoutWorkspaceScope()->sole()->cost_usd);
    }

    #[Test]
    public function an_oversized_request_is_not_sent(): void
    {
        $this->budget('10');
        Http::fake();

        $this->assertFailure(AiFailure::InputTooLarge, $this->aiCall($this->aiModel(), str_repeat('a', 200_000)));
        Http::assertNothingSent();
    }

    /** @return array<string, array{int, array<string, mixed>, AiFailure}> */
    public static function providerErrors(): array
    {
        $error = fn (string $type): array => ['type' => 'error', 'error' => ['type' => $type, 'message' => 'Provider text']];

        return [
            '400' => [400, $error('invalid_request_error'), AiFailure::ProviderRejected],
            '401' => [401, $error('authentication_error'), AiFailure::InvalidKey],
            '404' => [404, $error('not_found_error'), AiFailure::ModelUnavailable],
            '429' => [429, $error('rate_limit_error'), AiFailure::RateLimited],
            '529' => [529, $error('overloaded_error'), AiFailure::Overloaded],
            // A limit set in the console of the provider is not an empty account: the person must raise the limit, not pay.
            'limit of the workspace at the provider' => [400, ['type' => 'error', 'error' => ['type' => 'invalid_request_error', 'message' => 'You have reached your specified workspace API usage limits. You will regain access on 2027-01-01 at 00:00 UTC.']], AiFailure::ProviderSpendLimit],
            'limit of the organisation at the provider' => [400, ['type' => 'error', 'error' => ['type' => 'invalid_request_error', 'message' => 'You have reached your specified API usage limits.']], AiFailure::ProviderSpendLimit],
            'enforced spend limit' => [429, $error('enforced_spend_limit_reached'), AiFailure::ProviderSpendLimit],
        ];
    }

    /** @param array<string, mixed> $body */
    #[Test]
    #[DataProvider('providerErrors')]
    public function a_rejected_call_costs_nothing_and_is_sent_once(int $status, array $body, AiFailure $expected): void
    {
        $this->budget('10');
        Http::fake([self::ANTHROPIC => Http::response($body, $status)]);

        $this->assertFailure($expected, $this->aiCall($this->aiModel()));

        Http::assertSentCount(1);
        $entry = AiUsageEntry::withoutWorkspaceScope()->sole();
        $this->assertSame([AiUsageOutcome::ProviderError, $status, '0.000000'], [$entry->outcome, $entry->http_status, (string) $entry->cost_usd]);
    }

    #[Test]
    public function an_unanswered_call_keeps_its_estimate(): void
    {
        $this->budget('10');
        Http::fake([self::ANTHROPIC => fn () => throw new ConnectionException('timed out '.self::KEY)]);

        $this->assertFailure(AiFailure::Network, $this->aiCall($this->aiModel()));

        $entry = AiUsageEntry::withoutWorkspaceScope()->sole();
        $this->assertSame(AiUsageOutcome::Timeout, $entry->outcome);
        $this->assertGreaterThan(0.01, (float) $entry->cost_usd);
    }

    #[Test]
    public function an_answer_that_is_not_json_fails_but_is_paid(): void
    {
        $this->budget('10');
        Http::fake([self::ANTHROPIC => Http::response($this->anthropicAnswer('not json'))]);

        $this->assertFailure(AiFailure::InvalidOutput, $this->aiCall($this->aiModel()));

        $entry = AiUsageEntry::withoutWorkspaceScope()->sole();
        $this->assertSame([AiUsageOutcome::InvalidOutput, '0.000700'], [$entry->outcome, (string) $entry->cost_usd]);
    }

    #[Test]
    public function a_replaced_key_is_used_by_the_next_call_of_the_same_process(): void
    {
        $this->budget('10');
        $model = $this->aiModel();
        Http::fake([self::ANTHROPIC => Http::response($this->anthropicAnswer())]);

        app(AiGateway::class)->run($this->aiCall($model));
        AiConnection::query()->sole()->update(['credentials' => ['api_key' => 'test-key-not-real-2']]);
        app(AiGateway::class)->run($this->aiCall($model));

        $this->assertSame(
            [[self::KEY], ['test-key-not-real-2']],
            Http::recorded()->map(fn (array $pair): array => $pair[0]->header('x-api-key'))->all(),
        );
    }

    #[Test]
    public function two_workspaces_share_one_platform_key_but_not_a_budget_or_a_history(): void
    {
        $other = $this->otherWorkspace();
        $this->budget(null);
        $this->budget(null, workspace: $other, platformLimit: '0.001');
        $model = $this->aiModel();
        Http::fake([self::ANTHROPIC => Http::response($this->anthropicAnswer())]);

        app(AiGateway::class)->run($this->aiCall($model));
        $this->assertFailure(AiFailure::PlatformLimitExceeded, $this->aiCall($model, workspace: $other));
        Http::assertSentCount(1);

        $this->budget(null, workspace: $other);
        app(AiGateway::class)->run($this->aiCall($model, workspace: $other));

        $this->assertSame(
            [[self::KEY], [self::KEY]],
            Http::recorded()->map(fn (array $pair): array => $pair[0]->header('x-api-key'))->all(),
        );
        $this->assertSame(1, AiConnection::query()->count());
        $this->assertSame(1, AiUsageEntry::query()->count(), 'The default workspace sees only its own call.');
        $this->assertSame(
            [(string) $this->workspace->id => 1, (string) $other->id => 2],
            AiUsageEntry::withoutWorkspaceScope()->where('connection_owner_key', 'platform')->get()->countBy('workspace_id')->all(),
        );
        $guard = app(AiBudgetGuard::class);
        $this->assertSame(0, bccomp(
            bcadd($guard->spentOnPlatform((string) $this->workspace->id), $guard->spentOnPlatform((string) $other->id), 6),
            $guard->spentOnPlatform(),
            6,
        ));
    }

    #[Test]
    public function the_platform_total_stops_every_workspace_even_when_its_own_limits_allow_the_call(): void
    {
        $other = $this->otherWorkspace();
        $this->budget('100');
        $this->budget('100', workspace: $other);
        $this->platformBudget('0.02');
        $model = $this->aiModel();
        Http::fake([self::ANTHROPIC => Http::response($this->anthropicAnswer(input: 1_000, output: 1_000))]);

        app(AiGateway::class)->run($this->aiCall($model));
        $this->assertFailure(AiFailure::PlatformLimitExceeded, $this->aiCall($model, workspace: $other));

        Http::assertSentCount(1);
    }

    #[Test]
    public function a_workspace_the_platform_has_not_opened_its_keys_to_cannot_spend(): void
    {
        $this->platformBudget('10');
        AiBudgetGuard::ensureSettings((string) $this->workspace->id)->update(['is_enabled' => true, 'budget_total_usd' => '10']);
        $call = $this->aiCall($this->aiModel());
        Http::fake();

        $this->assertFailure(AiFailure::PlatformLimitNotSet, $call);
        $this->platformBudget('10', enabled: false);
        $this->assertFailure(AiFailure::PlatformDisabled, $call);

        Http::assertNothingSent();
    }

    #[Test]
    public function an_own_connection_of_a_workspace_is_used_only_by_it_and_does_not_touch_the_platform_limit(): void
    {
        $other = $this->otherWorkspace();
        $this->budget('10');
        AiBudgetGuard::ensureSettings((string) $other->id)->update(['is_enabled' => true]);
        $this->platformBudget(null, enabled: false);
        $own = $this->aiModel(key: 'test-key-not-real-other', ownedBy: $other);
        Http::fake([self::ANTHROPIC => Http::response($this->anthropicAnswer())]);

        $this->assertFailure(AiFailure::BudgetNotSet, $this->aiCall($own, workspace: $other));
        AiBudgetGuard::ensureSettings((string) $other->id)->update(['budget_total_usd' => '10']);
        app(AiGateway::class)->run($this->aiCall($own, workspace: $other));
        $this->assertSame(0, bccomp(app(AiBudgetGuard::class)->spentOnPlatform(), '0', 6));
        $this->assertFalse(AiUsageEntry::withoutWorkspaceScope()->where('outcome', AiUsageOutcome::Ok)->sole()->isPaidByPlatform());

        try {
            app(AiGateway::class)->run($this->aiCall($own));
            $this->fail('A workspace must not use a connection of another workspace.');
        } catch (ModelNotFoundException) {
            Http::assertSentCount(1);
        }
    }

    #[Test]
    public function the_database_refuses_a_call_through_a_connection_of_another_workspace(): void
    {
        $other = $this->otherWorkspace();
        $own = $this->aiModel(ownedBy: $other);
        $row = [
            'id' => fake()->uuid(), 'workspace_id' => $this->workspace->id, 'ai_connection_id' => $own->ai_connection_id,
            'batch_id' => fake()->uuid(), 'task' => 'connection_check', 'driver' => 'anthropic',
            'outcome' => 'ok', 'request_hash' => str_repeat('a', 64),
        ];

        // Hiding the real owner breaks the foreign key; naming it breaks the check (MySQL only).
        foreach (DB::getDriverName() === 'mysql' ? ['platform', $this->workspace->id, $other->id] : ['platform', $this->workspace->id] as $claimed) {
            $refused = false;
            try {
                DB::table('ai_usage_ledger')->insert([...$row, 'connection_owner_key' => $claimed]);
            } catch (QueryException) {
                $refused = true;
            }
            $this->assertTrue($refused, "Owner: {$claimed}");
        }
    }

    #[Test]
    public function openai_receives_the_connection_key_and_the_real_cost_is_recorded(): void
    {
        $this->budget('10');
        Http::fake(['api.openai.com/v1/responses' => Http::response([
            'id' => 'resp_1',
            'model' => 'gpt-6-luna',
            'status' => 'completed',
            'output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => '{"value":"Привіт"}']]]],
            'usage' => ['input_tokens' => 100, 'output_tokens' => 50],
        ])]);

        $result = app(AiGateway::class)->run($this->aiCall($this->aiModel('openai')));

        $this->assertSame(['value' => 'Привіт'], $result->data);
        $this->assertSame('0.000700', $result->costUsd);
        Http::assertSent(fn (Request $request): bool => $request->hasHeader('Authorization', 'Bearer '.self::KEY)
            && $request['model'] === 'gpt-6-luna');
    }

    #[Test]
    public function the_key_and_the_texts_are_not_stored_or_logged(): void
    {
        $this->budget('10');
        $log = Log::spy();
        $model = $this->aiModel();
        Http::fake([self::ANTHROPIC => Http::sequence()
            ->push($this->anthropicAnswer())
            ->push(['type' => 'error', 'error' => ['type' => 'authentication_error', 'message' => 'bad '.self::KEY]], 401)]);

        app(AiGateway::class)->run($this->aiCall($model));
        try {
            app(AiGateway::class)->run($this->aiCall($model));
            $this->fail('The second call must fail.');
        } catch (AiCallFailed $failure) {
            // The previous exception would carry the provider response into the application log.
            $this->assertNull($failure->getPrevious());
            $this->assertStringNotContainsString(self::KEY, (string) $failure);
        }

        $stored = DB::table('ai_usage_ledger')->get()->toJson(JSON_UNESCAPED_UNICODE)
            .DB::table('ai_connections')->get()->toJson()
            .AiConnection::query()->sole()->toJson();
        foreach ([self::KEY, 'Secret prompt text', 'Привіт'] as $secret) {
            $this->assertStringNotContainsString($secret, $stored);
        }
        $log->shouldNotHaveReceived('error');
        $log->shouldNotHaveReceived('info');
    }

    #[Test]
    public function an_abandoned_reservation_is_closed_and_stays_counted(): void
    {
        $this->budget('10');
        $model = $this->aiModel();
        $row = [
            'workspace_id' => $this->workspace->id, 'connection_owner_key' => 'platform', 'ai_connection_id' => $model->ai_connection_id, 'ai_model_id' => $model->id,
            'batch_id' => fake()->uuid(), 'task' => 'connection_check', 'driver' => 'anthropic', 'model_id' => $model->model_id,
            'cost_usd' => '0.5', 'outcome' => AiUsageOutcome::Reserved, 'request_hash' => str_repeat('a', 64),
        ];
        $running = AiUsageEntry::query()->create($row);
        $this->travel(-16)->minutes();
        $abandoned = AiUsageEntry::query()->create($row);
        $this->travelBack();

        $this->artisan('ai:ledger-reconcile')->expectsOutput('Closed: 1')->assertSuccessful();

        $this->assertSame(AiUsageOutcome::Timeout, $abandoned->fresh()->outcome);
        $this->assertSame('0.500000', (string) $abandoned->fresh()->cost_usd);
        $this->assertSame(AiUsageOutcome::Reserved, $running->fresh()->outcome);
    }

    #[Test]
    public function the_sdk_and_client_specific_words_stay_out_of_the_ai_core(): void
    {
        foreach ((new Finder)->files()->in(app_path())->name('*.php') as $file) {
            $isTransport = str_contains($file->getPathname(), '/Services/Ai/Sdk/');
            $this->assertTrue($isTransport || ! str_contains($file->getContents(), 'Laravel\\Ai\\'), $file->getPathname());
        }

        $core = (new Finder)->files()->in([app_path('Services/Ai'), app_path('Filament/Pages/Ai'), resource_path('views/filament/pages/ai')])
            ->append((new Finder)->files()->in([app_path('Models'), app_path('Enums')])->name('Ai*.php'))
            ->append([config_path('ai_gateway.php')]);
        foreach ($core as $file) {
            $this->assertDoesNotMatchRegularExpression('/odoo|magento|bp_|babypark/i', file_get_contents((string) $file), (string) $file);
        }
    }

    private function assertFailure(AiFailure $expected, AiCall $call): void
    {
        try {
            app(AiGateway::class)->run($call);
            $this->fail('The call must fail with '.$expected->value);
        } catch (AiCallFailed $failure) {
            $this->assertSame($expected, $failure->reason);
        }
    }
}
