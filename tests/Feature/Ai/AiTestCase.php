<?php

namespace Tests\Feature\Ai;

use App\Enums\UserRole;
use App\Models\AiConnection;
use App\Models\AiModel;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Ai\AiBudgetGuard;
use App\Services\Ai\AiCall;
use App\Support\Workspace\WorkspacePermissions;
use Database\Seeders\WorkspacePermissionSeeder;
use Database\Seeders\WorkspaceRbacPermissionSeeder;
use Database\Seeders\WorkspaceSeeder;
use Filament\Facades\Filament;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesConnectorAccountFixtures;
use Tests\TestCase;

abstract class AiTestCase extends TestCase
{
    use CreatesConnectorAccountFixtures;
    use RefreshDatabase;

    protected const KEY = 'test-key-not-real-1';

    protected const ANTHROPIC = 'api.anthropic.com/v1/messages*';

    protected const GEMINI = 'generativelanguage.googleapis.com/*';

    protected Workspace $workspace;

    protected User $manager;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        $this->seed(WorkspaceSeeder::class);
        $this->seed(WorkspacePermissionSeeder::class);
        $this->seed(WorkspaceRbacPermissionSeeder::class);
        $this->workspace = Workspace::query()->where('is_default', true)->sole();
        $this->manager = $this->staff([WorkspacePermissions::MANAGE_CONNECTOR_ACCOUNTS]);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    /** @param list<string> $permissions */
    protected function staff(array $permissions): User
    {
        $user = $this->createStaffUser(UserRole::Admin);
        $this->grantExactWorkspacePermissions($this->workspace, $user, $permissions);

        return $user;
    }

    protected function budget(?string $usd, bool $enabled = true, ?Workspace $workspace = null): void
    {
        AiBudgetGuard::ensureSettings((string) ($workspace ?? $this->workspace)->id)
            ->update(['is_enabled' => $enabled, 'budget_total_usd' => $usd]);
    }

    protected function aiModel(string $driver = 'anthropic', string $key = self::KEY, ?Workspace $workspace = null): AiModel
    {
        $workspaceId = ($workspace ?? $this->workspace)->id;
        $connection = AiConnection::withoutWorkspaceScope()->create([
            'workspace_id' => $workspaceId,
            'driver' => $driver,
            'label' => $driver.' '.Str::random(6),
            'credentials' => ['api_key' => $key],
            'is_enabled' => true,
        ]);

        return AiModel::withoutWorkspaceScope()->create([
            'workspace_id' => $workspaceId,
            'ai_connection_id' => $connection->id,
            'model_id' => $driver === 'gemini' ? 'gemini-3.5-flash' : 'claude-sonnet-5-6',
            'display_name' => 'Model',
            'input_price_per_mtok' => '2',
            'output_price_per_mtok' => '10',
            'is_enabled' => true,
            'source' => AiModel::SOURCE_API,
        ]);
    }

    protected function aiCall(AiModel $model, string $prompt = 'Secret prompt text', int $maxOutputTokens = 1_000): AiCall
    {
        return new AiCall(
            model: $model,
            task: 'connection_check',
            instructions: 'Answer briefly.',
            prompt: $prompt,
            schema: static fn (JsonSchema $schema): array => ['value' => $schema->string()->required()],
            maxOutputTokens: $maxOutputTokens,
        );
    }

    /** @return array<string, mixed> */
    protected function anthropicAnswer(string $text = '{"value":"Привіт"}', int $input = 100, int $output = 50): array
    {
        return [
            'id' => 'msg_1',
            'type' => 'message',
            'role' => 'assistant',
            'model' => 'claude-sonnet-5-6',
            'content' => [['type' => 'text', 'text' => $text]],
            'stop_reason' => 'end_turn',
            'usage' => ['input_tokens' => $input, 'output_tokens' => $output],
        ];
    }

    /** @return array<string, mixed> */
    protected function geminiAnswer(): array
    {
        return [
            'id' => 'int_1',
            'model' => 'gemini-3.5-flash',
            'status' => 'completed',
            'steps' => [[
                'type' => 'model_output',
                'status' => 'done',
                'content' => [['type' => 'text', 'text' => '{"value":"Привіт"}']],
            ]],
            'usage' => ['total_input_tokens' => 100, 'total_output_tokens' => 50, 'total_thought_tokens' => 30, 'total_tokens' => 180],
        ];
    }
}
