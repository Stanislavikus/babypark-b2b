<?php

namespace App\Services\Ai;

use App\Models\AiConnection;
use App\Models\AiModel;
use App\Models\AiWorkspaceSettings;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Connectors\ConnectorAuthorization;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Settings of the AI section. Provider keys are credentials of an external service, so they follow the existing
 * `manage_connector_accounts` permission instead of a new one.
 */
final class AiConnectionService
{
    public function __construct(
        private readonly ConnectorAuthorization $authorization,
        private readonly AiTransport $transport,
    ) {}

    public function canManage(User $user, Workspace $workspace): bool
    {
        return $this->authorization->canManage($user, $workspace);
    }

    public function updateWorkspace(User $user, Workspace $workspace, bool $enabled, ?string $budgetUsd): AiWorkspaceSettings
    {
        $this->authorize($user, $workspace);
        $settings = AiBudgetGuard::ensureSettings((string) $workspace->id);
        $settings->update(['is_enabled' => $enabled, 'budget_total_usd' => $budgetUsd]);

        return $settings;
    }

    /**
     * The key is stored only after the provider accepts it.
     *
     * @throws AiCallFailed
     */
    public function connect(User $user, Workspace $workspace, string $driver, string $label, #[\SensitiveParameter] string $apiKey): AiConnection
    {
        $this->authorize($user, $workspace);

        if (! array_key_exists($driver, config('ai_gateway.drivers'))) {
            throw new InvalidArgumentException('Unknown AI driver.');
        }

        $models = $this->transport->listModels($driver, trim($apiKey));

        return DB::transaction(function () use ($workspace, $driver, $label, $apiKey, $models): AiConnection {
            $connection = AiConnection::query()->create([
                'workspace_id' => $workspace->id,
                'driver' => $driver,
                'label' => $label,
                'credentials' => ['api_key' => trim($apiKey)],
                'is_enabled' => true,
            ]);
            $this->recordCheck($connection, $models);

            return $connection;
        });
    }

    /**
     * The working key stays in place when the provider rejects the new one.
     *
     * @throws AiCallFailed
     */
    public function replaceKey(User $user, Workspace $workspace, string $connectionId, #[\SensitiveParameter] string $apiKey): void
    {
        $this->authorize($user, $workspace);
        $connection = $this->connection($workspace, $connectionId);
        $models = $this->transport->listModels($connection->driver, trim($apiKey));

        DB::transaction(function () use ($connection, $apiKey, $models): void {
            $connection->update(['credentials' => ['api_key' => trim($apiKey)]]);
            $this->recordCheck($connection, $models);
        });
    }

    /**
     * Checks the stored key and refreshes the model list with the same free request.
     *
     * @throws AiCallFailed
     */
    public function check(User $user, Workspace $workspace, string $connectionId): void
    {
        $this->authorize($user, $workspace);
        $connection = $this->connection($workspace, $connectionId);

        try {
            $models = $this->transport->listModels($connection->driver, (string) ($connection->credentials['api_key'] ?? ''));
        } catch (AiCallFailed $failure) {
            $connection->update(['last_check_at' => now(), 'last_check_status' => $failure->reason->value]);

            throw $failure;
        }

        DB::transaction(fn () => $this->recordCheck($connection, $models));
    }

    public function setConnectionEnabled(User $user, Workspace $workspace, string $connectionId, bool $enabled): void
    {
        $this->authorize($user, $workspace);
        $this->connection($workspace, $connectionId)->update(['is_enabled' => $enabled]);
    }

    public function addModel(User $user, Workspace $workspace, string $connectionId, string $modelId): AiModel
    {
        $this->authorize($user, $workspace);
        $connection = $this->connection($workspace, $connectionId);

        return AiModel::withoutWorkspaceScope()->createOrFirst(
            ['ai_connection_id' => $connection->id, 'model_id' => trim($modelId)],
            ['workspace_id' => $workspace->id, 'display_name' => trim($modelId), 'source' => AiModel::SOURCE_MANUAL],
        );
    }

    public function configureModel(User $user, Workspace $workspace, string $modelId, string $inputPrice, string $outputPrice, bool $enabled): void
    {
        $this->authorize($user, $workspace);
        $model = $this->model($workspace, $modelId);
        $hint = self::priceHint($model->model_id);
        $isHint = $hint !== null && bccomp($hint[0], $inputPrice, 6) === 0 && bccomp($hint[1], $outputPrice, 6) === 0;

        $model->update([
            'input_price_per_mtok' => $inputPrice,
            'output_price_per_mtok' => $outputPrice,
            'price_source' => $isHint ? AiModel::PRICE_HINT : AiModel::PRICE_MANUAL,
            'is_enabled' => $enabled,
        ]);
    }

    public function model(Workspace $workspace, string $modelId): AiModel
    {
        return AiModel::withoutWorkspaceScope()->where('workspace_id', $workspace->id)->findOrFail($modelId);
    }

    /** @return array{0: string, 1: string}|null */
    public static function priceHint(string $modelId): ?array
    {
        // Providers may list a dated release such as "name-20261015" of the same model.
        return config('ai_gateway.default_price_hints')[preg_replace('/-\d{8}$/', '', $modelId)] ?? null;
    }

    private function connection(Workspace $workspace, string $connectionId): AiConnection
    {
        return AiConnection::withoutWorkspaceScope()->where('workspace_id', $workspace->id)->findOrFail($connectionId);
    }

    /** @param list<array{id: string, name: string}> $models */
    private function recordCheck(AiConnection $connection, array $models): void
    {
        $now = now();
        $connection->update([
            'last_check_at' => $now,
            'last_check_status' => AiConnection::CHECK_OK,
            'models_synced_at' => $now,
        ]);

        foreach ($models as $listed) {
            // New models arrive switched off and without a price; models gone from the list are kept.
            $model = AiModel::withoutWorkspaceScope()->firstOrNew(
                ['ai_connection_id' => $connection->id, 'model_id' => $listed['id']],
                ['workspace_id' => $connection->workspace_id, 'source' => AiModel::SOURCE_API],
            );
            $model->fill(['display_name' => $listed['name'], 'last_seen_at' => $now])->save();
        }
    }

    private function authorize(User $user, Workspace $workspace): void
    {
        if (! $this->canManage($user, $workspace)) {
            throw new AuthorizationException;
        }
    }
}
