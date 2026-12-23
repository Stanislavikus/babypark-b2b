<?php

namespace Tests\Feature\Ai;

use App\Enums\UserRole;
use App\Models\AiConnection;
use App\Models\AiModel;
use App\Models\AiPlatformSettings;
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

    /** Runs one workspace. */
    protected User $manager;

    /** Runs the platform and the default workspace. */
    protected User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        $this->seed(WorkspaceSeeder::class);
        $this->seed(WorkspacePermissionSeeder::class);
        $this->seed(WorkspaceRbacPermissionSeeder::class);
        $this->workspace = Workspace::query()->where('is_default', true)->sole();
        $this->manager = $this->staff([WorkspacePermissions::MANAGE_CONNECTOR_ACCOUNTS]);
        $this->owner = $this->staff([WorkspacePermissions::MANAGE_CONNECTOR_ACCOUNTS]);
        $this->owner->forceFill(['is_platform_owner' => true])->save();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    /** @param list<string> $permissions */
    protected function staff(array $permissions): User
    {
        $user = $this->createStaffUser(UserRole::Admin);
        $this->grantExactWorkspacePermissions($this->workspace, $user, $permissions);

        return $user;
    }

    /** Opens platform connections to the workspace; its own limit is the one under test. */
    protected function budget(?string $usd, bool $enabled = true, ?Workspace $workspace = null, ?string $platformLimit = '1000'): void
    {
        $this->platformBudget('1000');
        AiBudgetGuard::ensureSettings((string) ($workspace ?? $this->workspace)->id)
            ->update(['is_enabled' => $enabled, 'budget_total_usd' => $usd, 'platform_limit_usd' => $platformLimit]);
    }

    protected function platformBudget(?string $usd, bool $enabled = true): void
    {
        AiPlatformSettings::current()->update(['is_enabled' => $enabled, 'budget_total_usd' => $usd]);
    }

    protected function otherWorkspace(): Workspace
    {
        return Workspace::query()->create(['name' => 'Other', 'is_default' => false]);
    }

    /** Owned by the platform unless a workspace is given. */
    protected function aiModel(string $driver = 'anthropic', string $key = self::KEY, ?Workspace $ownedBy = null): AiModel
    {
        $connection = AiConnection::query()->create([
            'workspace_id' => $ownedBy?->id,
            'driver' => $driver,
            'label' => $driver.' '.Str::random(6),
            'credentials' => ['api_key' => $key],
            'is_enabled' => true,
        ])->refresh();

        return AiModel::query()->create([
            'owner_key' => $connection->owner_key,
            'ai_connection_id' => $connection->id,
            'model_id' => ['gemini' => 'gemini-3.5-flash', 'openai' => 'gpt-6-luna'][$driver] ?? 'claude-sonnet-5-6',
            'display_name' => 'Model',
            'input_price_per_mtok' => '2',
            'output_price_per_mtok' => '10',
            'is_enabled' => true,
            'source' => AiModel::SOURCE_API,
        ]);
    }

    protected function aiCall(AiModel $model, string $prompt = 'Secret prompt text', int $maxOutputTokens = 1_000, ?Workspace $workspace = null): AiCall
    {
        return new AiCall(
            model: $model,
            workspaceId: (string) ($workspace ?? $this->workspace)->id,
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
