<?php

namespace App\Services\Ai;

use App\Models\AiConnection;
use App\Models\AiModel;
use App\Models\AiPlatformSettings;
use App\Models\AiWorkspaceSettings;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Connectors\ConnectorAuthorization;
use App\Support\Platform\PlatformAdminAuthorization;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Settings of the AI section. Connections, models, prices and limits given to workspaces belong to the platform owner.
 * A workspace manager (the existing `manage_connector_accounts` permission) switches AI on and sets the own limit.
 */
final class AiConnectionService
{
    public function __construct(
        private readonly ConnectorAuthorization $authorization,
        private readonly AiTransport $transport,
        private readonly DataServiceCheck $dataCheck,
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

    public function updatePlatform(User $user, bool $enabled, ?string $budgetUsd): void
    {
        $this->authorizePlatform($user);
        AiPlatformSettings::current()->update(['is_enabled' => $enabled, 'budget_total_usd' => $budgetUsd]);
    }

    /** Null closes platform connections for the workspace. */
    public function setWorkspaceLimit(User $user, Workspace $workspace, ?string $limitUsd): void
    {
        $this->authorizePlatform($user);
        AiBudgetGuard::ensureSettings((string) $workspace->id)->update(['platform_limit_usd' => $limitUsd]);
    }

    /**
     * Credentials are stored only after the service accepts them, unless it has no free way to check them.
     *
     * @param  array<string, string>  $credentials
     *
     * @throws AiCallFailed
     */
    public function connect(User $user, string $driver, string $label, #[\SensitiveParameter] array $credentials): AiConnection
    {
        $this->authorizePlatform($user);

        if (! array_key_exists($driver, config('ai_gateway.drivers'))) {
            throw new InvalidArgumentException('Unknown AI driver.');
        }

        $connection = new AiConnection([
            'driver' => $driver,
            'label' => $label,
            'credentials' => array_map(trim(...), $credentials),
            'is_enabled' => true,
        ]);
        $check = $this->probe($connection);

        return DB::transaction(function () use ($connection, $check): AiConnection {
            $connection->save();
            $this->recordCheck($connection->refresh(), $check);

            return $connection;
        });
    }

    /**
     * The working credentials stay in place when the service rejects the new ones.
     *
     * @param  array<string, string>  $credentials
     *
     * @throws AiCallFailed
     */
    public function replaceCredentials(User $user, string $connectionId, #[\SensitiveParameter] array $credentials): void
    {
        $connection = $this->connection($user, $connectionId);
        $connection->credentials = array_map(trim(...), $credentials);
        $check = $this->probe($connection);

        DB::transaction(function () use ($connection, $check): void {
            $connection->save();
            $this->recordCheck($connection, $check);
        });
    }

    /**
     * Checks the stored credentials with a free request and refreshes the model list or the balance.
     *
     * @throws AiCallFailed
     */
    public function check(User $user, string $connectionId): void
    {
        $connection = $this->connection($user, $connectionId);

        try {
            $check = $this->probe($connection);
        } catch (AiCallFailed $failure) {
            $connection->update(['last_check_at' => now(), 'last_check_status' => $failure->reason->value]);

            throw $failure;
        }

        DB::transaction(fn () => $this->recordCheck($connection, $check));
    }

    public function setConnectionEnabled(User $user, string $connectionId, bool $enabled): void
    {
        $this->connection($user, $connectionId)->update(['is_enabled' => $enabled]);
    }

    public function addModel(User $user, string $connectionId, string $modelId): AiModel
    {
        $connection = $this->connection($user, $connectionId);

        return AiModel::query()->createOrFirst(
            ['ai_connection_id' => $connection->id, 'model_id' => trim($modelId)],
            ['owner_key' => $connection->owner_key, 'display_name' => trim($modelId), 'source' => AiModel::SOURCE_MANUAL],
        );
    }

    public function configureModel(User $user, string $modelId, string $inputPrice, string $outputPrice, bool $enabled): void
    {
        $model = $this->model($user, $modelId);
        $hint = self::priceHint($model->model_id);
        $isHint = $hint !== null && bccomp($hint[0], $inputPrice, 6) === 0 && bccomp($hint[1], $outputPrice, 6) === 0;

        $model->update([
            'input_price_per_mtok' => $inputPrice,
            'output_price_per_mtok' => $outputPrice,
            'price_source' => $isHint ? AiModel::PRICE_HINT : AiModel::PRICE_MANUAL,
            'is_enabled' => $enabled,
        ]);
    }

    public function model(User $user, string $modelId): AiModel
    {
        $this->authorizePlatform($user);

        return AiModel::query()->where('owner_key', AiConnection::PLATFORM_OWNER)->findOrFail($modelId);
    }

    /** @return array{0: string, 1: string}|null */
    public static function priceHint(string $modelId): ?array
    {
        // Providers may list a dated release such as "name-20261015" of the same model.
        return config('ai_gateway.default_price_hints')[preg_replace('/-\d{8}$/', '', $modelId)] ?? null;
    }

    private function connection(User $user, string $connectionId): AiConnection
    {
        $this->authorizePlatform($user);

        return AiConnection::ownedByPlatform()->findOrFail($connectionId);
    }

    /**
     * @return array{checked: bool, balance: ?string, models: list<array{id: string, name: string}>}
     *
     * @throws AiCallFailed
     */
    private function probe(AiConnection $connection): array
    {
        $credentials = $connection->credentials;

        return match (true) {
            $connection->providesModels() => [
                'checked' => true,
                'balance' => null,
                'models' => $this->transport->listModels($connection->driver, $credentials['api_key'] ?? ''),
            ],
            DataServiceCheck::isAvailable($connection->driver) => [
                'checked' => true,
                'balance' => $this->dataCheck->balance($connection->driver, $credentials),
                'models' => [],
            ],
            default => ['checked' => false, 'balance' => null, 'models' => []],
        };
    }

    /** @param array{checked: bool, balance: ?string, models: list<array{id: string, name: string}>} $check */
    private function recordCheck(AiConnection $connection, array $check): void
    {
        $now = now();
        $connection->update([
            'last_check_at' => $check['checked'] ? $now : null,
            'last_check_status' => $check['checked'] ? AiConnection::CHECK_OK : null,
            'balance_usd' => $check['balance'],
            'models_synced_at' => $connection->providesModels() ? $now : null,
        ]);

        foreach ($check['models'] as $listed) {
            // New models arrive switched off and without a price; models gone from the list are kept.
            $model = AiModel::query()->firstOrNew(
                ['ai_connection_id' => $connection->id, 'model_id' => $listed['id']],
                ['owner_key' => $connection->owner_key, 'source' => AiModel::SOURCE_API],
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

    private function authorizePlatform(User $user): void
    {
        if (! PlatformAdminAuthorization::canManage($user)) {
            throw new AuthorizationException;
        }
    }
}
