<?php

namespace Tests\Feature\Ai;

use App\Enums\AiFailure;
use App\Filament\Pages\Ai\ManageAi;
use App\Models\AiConnection;
use App\Models\AiModel;
use App\Models\AiUsageEntry;
use App\Services\Ai\AiConnectionService;
use App\Support\Workspace\WorkspacePermissions;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Lang;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

final class ManageAiTest extends AiTestCase
{
    private const MODELS = 'api.anthropic.com/v1/models*';

    #[Test]
    public function the_owner_connects_a_provider_sets_a_price_and_a_budget_and_sends_a_test_request(): void
    {
        Http::fake([
            self::MODELS => Http::response(['data' => [
                ['id' => 'claude-haiku-5-5', 'display_name' => 'Claude Haiku 5.5'],
                ['id' => 'claude-unknown', 'display_name' => 'Claude Unknown'],
            ]]),
            self::ANTHROPIC => Http::response($this->anthropicAnswer()),
        ]);

        $page = Livewire::actingAs($this->owner)->test(ManageAi::class, ['tab' => 'connections'])
            ->assertSee(__('ai.connections.empty'))
            ->callAction('connect', ['driver' => 'anthropic', 'label' => 'Main', 'api_key' => ' '.self::KEY.' '])
            ->assertHasNoActionErrors()
            ->assertNotified(__('ai.notifications.connected'))
            ->assertSee('Claude Haiku 5.5')
            ->assertDontSee('Claude Unknown')
            ->assertDontSee(self::KEY)
            ->toggle('showAllModels')
            ->assertSee('Claude Unknown');
        Http::assertSent(fn (Request $request): bool => $request->hasHeader('x-api-key', self::KEY));
        $model = AiModel::query()->where('model_id', 'claude-haiku-5-5')->sole();
        $this->assertFalse($model->is_enabled);

        $page->callAction('platformSettings', ['is_enabled' => true, 'budget_total_usd' => '10'])
            ->assertHasNoActionErrors()
            ->callAction('workspaceLimit', ['platform_limit_usd' => '5'], ['workspace' => $this->workspace->id])
            ->assertHasNoActionErrors()
            ->callAction('settings', ['is_enabled' => true, 'budget_total_usd' => null])
            ->assertHasNoActionErrors()
            ->mountAction('configureModel', ['model' => $model->id])
            ->assertActionDataSet(['input_price' => '0.10', 'output_price' => '0.50'])
            ->setActionData(['is_enabled' => true])
            ->callMountedAction()
            ->assertHasNoActionErrors()
            ->callAction('testModel', arguments: ['model' => $model->id])
            ->assertNotified(__('ai.notifications.test_ok', ['text' => 'Привіт', 'cost' => '0.000035']))
            ->set('tab', 'usage')
            ->assertSee('0.000035')
            ->assertDontSee('Привіт');

        $this->assertSame('ok', AiUsageEntry::query()->sole()->outcome->value);
    }

    #[Test]
    public function a_rejected_key_is_not_stored_and_does_not_replace_a_working_one(): void
    {
        $this->aiModel();
        Http::fake([self::MODELS => Http::response(['type' => 'error', 'error' => ['type' => 'authentication_error']], 401)]);

        Livewire::actingAs($this->owner)->test(ManageAi::class, ['tab' => 'connections'])
            ->callAction('connect', ['driver' => 'anthropic', 'label' => 'Second', 'api_key' => 'test-key-not-real-bad'])
            ->assertNotified(AiFailure::InvalidKey->message());
        Livewire::actingAs($this->owner)->test(ManageAi::class, ['tab' => 'connections'])
            ->callAction('replaceKey', ['api_key' => 'test-key-not-real-bad'], ['connection' => AiConnection::query()->sole()->id])
            ->assertNotified(AiFailure::InvalidKey->message());

        $this->assertSame(self::KEY, AiConnection::query()->sole()->credentials['api_key']);
    }

    #[Test]
    public function google_reports_a_bad_key_with_status_400(): void
    {
        Http::fake([self::GEMINI => Http::response(['error' => ['code' => 400, 'details' => [['reason' => 'API_KEY_INVALID']]]], 400)]);

        Livewire::actingAs($this->owner)->test(ManageAi::class, ['tab' => 'connections'])
            ->callAction('connect', ['driver' => 'gemini', 'label' => 'Google', 'api_key' => self::KEY])
            ->assertNotified(AiFailure::InvalidKey->message());
    }

    #[Test]
    public function refreshing_adds_new_models_switched_off_and_keeps_prices_and_missing_models(): void
    {
        $model = $this->aiModel();
        Http::fake([self::MODELS => Http::response(['data' => [['id' => 'claude-next', 'display_name' => 'Next']]])]);

        Livewire::actingAs($this->owner)->test(ManageAi::class, ['tab' => 'connections'])
            ->call('check', $model->ai_connection_id)
            ->assertNotified(__('ai.notifications.check_ok'));

        $this->assertTrue($model->fresh()->is_enabled);
        $this->assertSame('2.000000', (string) $model->fresh()->input_price_per_mtok);
        $next = AiModel::query()->where('model_id', 'claude-next')->sole();
        $this->assertFalse($next->is_enabled);
        $this->assertFalse($next->hasPrice());
    }

    #[Test]
    public function a_duplicate_label_and_an_enabled_ai_without_budget_are_refused(): void
    {
        $label = $this->aiModel()->aiConnection->label;
        Http::fake();

        Livewire::actingAs($this->owner)->test(ManageAi::class, ['tab' => 'connections'])
            ->callAction('connect', ['driver' => 'anthropic', 'label' => $label, 'api_key' => self::KEY])
            ->assertHasActionErrors(['label']);
        Livewire::actingAs($this->owner)->test(ManageAi::class, ['tab' => 'connections'])
            ->callAction('platformSettings', ['is_enabled' => true, 'budget_total_usd' => null])
            ->assertHasActionErrors(['budget_total_usd']);
        Http::assertNothingSent();
    }

    #[Test]
    public function only_staff_who_manage_connections_may_open_or_change_the_section(): void
    {
        $other = $this->staff([WorkspacePermissions::MANAGE_PRODUCTS]);

        Livewire::actingAs($other)->test(ManageAi::class, ['tab' => 'connections'])->assertForbidden();

        $this->expectException(AuthorizationException::class);
        app(AiConnectionService::class)->updateWorkspace($other, $this->workspace, true, '10');
    }

    #[Test]
    public function a_workspace_manager_sees_the_service_but_not_the_connection_and_cannot_change_it(): void
    {
        $model = $this->aiModel();
        $this->budget(null, platformLimit: '3');

        Livewire::actingAs($this->manager)->test(ManageAi::class, ['tab' => 'connections'])
            ->assertSee('Anthropic (Claude)')
            ->assertSee(__('ai.connections.platform_hint'))
            ->assertDontSee($model->aiConnection->label)
            ->assertDontSee(self::KEY)
            ->assertActionHidden('connect')
            ->assertActionHidden('platformSettings')
            ->set('tab', 'workspaces')
            ->assertDontSee(__('ai.workspaces.hint'))
            ->callAction('settings', ['is_enabled' => true, 'budget_total_usd' => '2'])
            ->assertHasNoActionErrors();

        // Hidden actions cannot be mounted, so their forms never read another workspace or the connection.
        $page = Livewire::actingAs($this->manager)->test(ManageAi::class, ['tab' => 'connections']);
        foreach ([
            ['workspaceLimit', ['workspace' => $this->otherWorkspace()->id]],
            ['replaceKey', ['connection' => $model->ai_connection_id]],
            ['addModel', ['connection' => $model->ai_connection_id]],
            ['configureModel', ['model' => $model->id]],
            ['testModel', ['model' => $model->id]],
        ] as [$action, $arguments]) {
            $page->call('mountAction', $action, $arguments)->assertSet('mountedActions', []);
        }

        $service = app(AiConnectionService::class);
        foreach ([
            fn () => $service->connect($this->manager, 'anthropic', 'Mine', ['api_key' => self::KEY]),
            fn () => $service->replaceCredentials($this->manager, $model->ai_connection_id, ['api_key' => 'x']),
            fn () => $service->check($this->manager, $model->ai_connection_id),
            fn () => $service->setConnectionEnabled($this->manager, $model->ai_connection_id, false),
            fn () => $service->addModel($this->manager, $model->ai_connection_id, 'x'),
            fn () => $service->configureModel($this->manager, $model->id, '1', '1', true),
            fn () => $service->updatePlatform($this->manager, true, '100'),
            fn () => $service->setWorkspaceLimit($this->manager, $this->workspace, '100'),
        ] as $forbidden) {
            $refused = false;
            try {
                $forbidden();
            } catch (AuthorizationException) {
                $refused = true;
            }
            $this->assertTrue($refused);
        }
    }

    #[Test]
    public function the_browser_cannot_call_the_readers_of_the_page(): void
    {
        $public = array_map(
            fn (\ReflectionMethod $method): string => $method->getName(),
            array_filter(
                (new \ReflectionClass(ManageAi::class))->getMethods(\ReflectionMethod::IS_PUBLIC),
                fn (\ReflectionMethod $method): bool => $method->getDeclaringClass()->getName() === ManageAi::class
                    && $method->getFileName() === (new \ReflectionClass(ManageAi::class))->getFileName()
                    && ! $method->isStatic()
                    && ! str_ends_with($method->getName(), 'Action'),
            ),
        );

        $this->assertEqualsCanonicalizing(['getTitle', 'check', 'toggleConnection'], array_values($public));
    }

    #[Test]
    public function a_connection_owned_by_a_workspace_is_neither_shown_nor_managed_by_the_platform_owner(): void
    {
        $foreign = $this->aiModel(key: 'test-key-not-real-other', ownedBy: $this->otherWorkspace());

        Livewire::actingAs($this->owner)->test(ManageAi::class, ['tab' => 'connections'])->assertSee(__('ai.connections.empty'));

        $this->expectException(ModelNotFoundException::class);
        app(AiConnectionService::class)->setConnectionEnabled($this->owner, $foreign->ai_connection_id, false);
    }

    #[Test]
    public function the_platform_owner_sees_the_limits_and_amounts_of_every_workspace(): void
    {
        $other = $this->otherWorkspace();
        $this->budget(null, platformLimit: '7');

        Livewire::actingAs($this->owner)->test(ManageAi::class, ['tab' => 'connections'])
            ->set('tab', 'workspaces')
            ->assertSee($this->workspace->name)
            ->assertSee('$7.00')
            ->assertSee('Other')
            ->assertSee(__('ai.workspaces.closed'))
            ->callAction('workspaceLimit', ['platform_limit_usd' => '4'], ['workspace' => $other->id])
            ->assertHasNoActionErrors()
            ->assertSee('$4.00');
    }

    #[Test]
    public function dataforseo_is_checked_for_free_with_a_login_and_a_password(): void
    {
        Http::fake(['api.dataforseo.com/v3/appendix/user_data' => Http::response([
            'status_code' => 20000,
            'tasks' => [['status_code' => 20000, 'result' => [['money' => ['total' => 50, 'balance' => 12.5]]]]],
        ])]);

        Livewire::actingAs($this->owner)->test(ManageAi::class, ['tab' => 'connections'])
            ->callAction('connect', ['driver' => 'dataforseo', 'label' => 'Demand', 'login' => 'user', 'password' => self::KEY])
            ->assertHasNoActionErrors()
            ->assertNotified(__('ai.notifications.data_checked'))
            ->assertSee(__('ai.status.balance', ['balance' => '12.50']))
            ->assertDontSee(self::KEY);

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool => $request->hasHeader('Authorization', 'Basic '.base64_encode('user:'.self::KEY)));
        $this->assertSame(0, AiModel::query()->count());
    }

    #[Test]
    #[DataProvider('dataServiceErrors')]
    public function dataforseo_errors_are_explained_and_nothing_is_stored(int $status, int $code, AiFailure $expected): void
    {
        Http::fake(['api.dataforseo.com/*' => Http::response(['status_code' => $code, 'tasks' => null], $status)]);

        Livewire::actingAs($this->owner)->test(ManageAi::class, ['tab' => 'connections'])
            ->callAction('connect', ['driver' => 'dataforseo', 'label' => 'Demand', 'login' => 'user', 'password' => self::KEY])
            ->assertNotified($expected->message());

        $this->assertSame(0, AiConnection::query()->count());
    }

    /** @return iterable<string, array{int, int, AiFailure}> */
    public static function dataServiceErrors(): iterable
    {
        yield 'wrong password' => [401, 40100, AiFailure::InvalidKey];
        yield 'account not verified, reported with HTTP 200' => [200, 40104, AiFailure::InvalidKey];
        yield 'no money' => [402, 40200, AiFailure::NoCredits];
        yield 'too many requests' => [200, 40202, AiFailure::RateLimited];
        yield 'service is down' => [503, 0, AiFailure::Overloaded];
        yield 'another error' => [200, 40400, AiFailure::ProviderRejected];
    }

    #[Test]
    public function a_service_without_a_free_check_is_saved_as_unchecked_and_receives_no_request(): void
    {
        Http::fake();

        Livewire::actingAs($this->owner)->test(ManageAi::class, ['tab' => 'connections'])
            ->callAction('connect', ['driver' => 'serper', 'label' => 'Questions', 'api_key' => self::KEY])
            ->assertHasNoActionErrors()
            ->assertNotified(__('ai.notifications.data_unchecked'))
            ->assertSee(__('ai.status.unchecked'));

        Http::assertNothingSent();
    }

    #[Test]
    public function openai_lists_only_text_models(): void
    {
        Http::fake(['api.openai.com/v1/models' => Http::response(['data' => [
            ['id' => 'gpt-6-luna'], ['id' => 'gpt-6-image'], ['id' => 'text-embedding-4'], ['id' => 'gpt-4o-mini-tts'],
        ]])]);

        Livewire::actingAs($this->owner)->test(ManageAi::class, ['tab' => 'connections'])
            ->callAction('connect', ['driver' => 'openai', 'label' => 'GPT', 'api_key' => self::KEY])
            ->assertHasNoActionErrors();

        Http::assertSent(fn (Request $request): bool => $request->hasHeader('Authorization', 'Bearer '.self::KEY));
        $this->assertSame(['gpt-6-luna'], AiModel::query()->pluck('model_id')->all());
    }

    #[Test]
    public function every_text_is_translated_in_all_languages(): void
    {
        $keys = [];
        foreach ([app_path('Filament/Pages/Ai/ManageAi.php'), resource_path('views/filament/pages/ai/manage-ai.blade.php')] as $file) {
            preg_match_all("/__\\('(ai\\.[a-z_.]+[a-z_])'/", file_get_contents($file), $found);
            $keys = [...$keys, ...$found[1]];
        }
        foreach (AiFailure::cases() as $failure) {
            $keys[] = 'ai.failure.'.$failure->value;
        }

        foreach (['uk', 'ru', 'en'] as $locale) {
            foreach (array_unique($keys) as $key) {
                $this->assertTrue(Lang::hasForLocale($key, $locale), "{$locale}: {$key}");
            }
        }
    }
}
