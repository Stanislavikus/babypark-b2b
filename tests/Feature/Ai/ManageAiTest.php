<?php

namespace Tests\Feature\Ai;

use App\Enums\AiFailure;
use App\Filament\Pages\Ai\ManageAi;
use App\Models\AiConnection;
use App\Models\AiModel;
use App\Models\AiUsageEntry;
use App\Models\Workspace;
use App\Services\Ai\AiConnectionService;
use App\Support\Workspace\WorkspacePermissions;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Lang;
use Livewire\Livewire;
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

        $page = Livewire::actingAs($this->manager)->test(ManageAi::class)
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

        $page->callAction('settings', ['is_enabled' => true, 'budget_total_usd' => '10'])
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

        Livewire::actingAs($this->manager)->test(ManageAi::class)
            ->callAction('connect', ['driver' => 'anthropic', 'label' => 'Second', 'api_key' => 'test-key-not-real-bad'])
            ->assertNotified(AiFailure::InvalidKey->message());
        Livewire::actingAs($this->manager)->test(ManageAi::class)
            ->callAction('replaceKey', ['api_key' => 'test-key-not-real-bad'], ['connection' => AiConnection::query()->sole()->id])
            ->assertNotified(AiFailure::InvalidKey->message());

        $this->assertSame(self::KEY, AiConnection::query()->sole()->credentials['api_key']);
    }

    #[Test]
    public function google_reports_a_bad_key_with_status_400(): void
    {
        Http::fake([self::GEMINI => Http::response(['error' => ['code' => 400, 'details' => [['reason' => 'API_KEY_INVALID']]]], 400)]);

        Livewire::actingAs($this->manager)->test(ManageAi::class)
            ->callAction('connect', ['driver' => 'gemini', 'label' => 'Google', 'api_key' => self::KEY])
            ->assertNotified(AiFailure::InvalidKey->message());
    }

    #[Test]
    public function refreshing_adds_new_models_switched_off_and_keeps_prices_and_missing_models(): void
    {
        $model = $this->aiModel();
        Http::fake([self::MODELS => Http::response(['data' => [['id' => 'claude-next', 'display_name' => 'Next']]])]);

        Livewire::actingAs($this->manager)->test(ManageAi::class)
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

        Livewire::actingAs($this->manager)->test(ManageAi::class)
            ->callAction('connect', ['driver' => 'anthropic', 'label' => $label, 'api_key' => self::KEY])
            ->assertHasActionErrors(['label']);
        Livewire::actingAs($this->manager)->test(ManageAi::class)
            ->callAction('settings', ['is_enabled' => true, 'budget_total_usd' => null])
            ->assertHasActionErrors(['budget_total_usd']);
        Http::assertNothingSent();
    }

    #[Test]
    public function only_staff_who_manage_connections_may_open_or_change_the_section(): void
    {
        $other = $this->staff([WorkspacePermissions::MANAGE_PRODUCTS]);

        Livewire::actingAs($other)->test(ManageAi::class)->assertForbidden();

        $this->expectException(AuthorizationException::class);
        app(AiConnectionService::class)->updateWorkspace($other, $this->workspace, true, '10');
    }

    #[Test]
    public function another_workspace_is_neither_shown_nor_reachable(): void
    {
        $workspace = Workspace::query()->create(['name' => 'Other', 'slug' => 'other', 'is_default' => false]);
        $foreign = $this->aiModel(key: 'test-key-not-real-other', workspace: $workspace);

        Livewire::actingAs($this->manager)->test(ManageAi::class)->assertSee(__('ai.connections.empty'));

        $this->expectException(ModelNotFoundException::class);
        app(AiConnectionService::class)->setConnectionEnabled($this->manager, $this->workspace, $foreign->ai_connection_id, false);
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
