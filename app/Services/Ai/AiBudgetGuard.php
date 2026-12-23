<?php

namespace App\Services\Ai;

use App\Enums\AiFailure;
use App\Enums\AiUsageOutcome;
use App\Models\AiConnection;
use App\Models\AiModel;
use App\Models\AiPlatformSettings;
use App\Models\AiUsageEntry;
use App\Models\AiWorkspaceSettings;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * A call through a platform connection must fit three limits: of the whole platform, of the workspace on platform
 * connections, and the workspace's own. Through its own connection only the last one applies. The estimate is
 * committed as a `reserved` row while the settings rows are locked, before any HTTP request, so parallel jobs cannot
 * overspend together.
 */
final class AiBudgetGuard
{
    /**
     * @return array{AiUsageEntry, AiModel} the reserved row and the model as priced under the lock,
     *                                      so the real cost is settled with the same prices as the estimate
     *
     * @throws AiCallFailed when the call must not be sent
     */
    public function reserve(AiCall $call, AiConnection $connection): array
    {
        $workspaceId = $call->workspaceId;
        self::ensureSettings($workspaceId);

        [$entry, $model, $failure] = DB::transaction(function () use ($call, $connection, $workspaceId): array {
            // Always the platform row first, so parallel calls of different workspaces cannot deadlock.
            $platform = $connection->isPlatformOwned()
                ? AiPlatformSettings::query()->lockForUpdate()->findOrFail(AiPlatformSettings::ID)
                : null;
            $settings = AiWorkspaceSettings::withoutWorkspaceScope()
                ->where('workspace_id', $workspaceId)
                ->lockForUpdate()
                ->firstOrFail();
            // Read again under the lock: the switches or the price may have changed since the job was queued.
            $freshConnection = AiConnection::usableBy($workspaceId)->findOrFail($connection->id);
            $model = $freshConnection->models()->findOrFail($call->model->id);

            $failure = $this->refusal($call, $platform, $settings, $freshConnection, $model);
            $estimate = $failure === null
                ? AiCost::of($model, $call->estimatedInputTokens(), $call->maxOutputTokens)
                : '0';

            $failure ??= $this->exceeded($workspaceId, $estimate, $platform, $settings);

            $entry = AiUsageEntry::query()->create([
                'workspace_id' => $workspaceId,
                'connection_owner_key' => $freshConnection->owner_key,
                'ai_connection_id' => $connection->id,
                'ai_model_id' => $model->id,
                'product_id' => $call->productId,
                'batch_id' => $call->batchId,
                'task' => $call->task,
                'driver' => $connection->driver,
                'model_id' => $model->model_id,
                'cost_usd' => $failure === null ? $estimate : '0',
                'outcome' => $failure === null ? AiUsageOutcome::Reserved : self::blockedOutcome($failure),
                'failure' => $failure,
                'prompt_version' => $call->promptVersion,
                'request_hash' => $call->requestHash(),
            ]);

            return [$entry, $model, $failure];
        });

        if ($failure !== null) {
            throw new AiCallFailed($failure);
        }

        return [$entry, $model];
    }

    /** All spending of a workspace, whoever pays the provider. Reserved rows count at their estimate. */
    public function spent(string $workspaceId): string
    {
        return $this->sum(AiUsageEntry::withoutWorkspaceScope()->where('workspace_id', $workspaceId));
    }

    /** Spending through platform connections: of one workspace, or of the whole platform. */
    public function spentOnPlatform(?string $workspaceId = null): string
    {
        return $this->sum(AiUsageEntry::withoutWorkspaceScope()
            ->where('connection_owner_key', AiConnection::PLATFORM_OWNER)
            ->when($workspaceId !== null, fn (Builder $query) => $query->where('workspace_id', $workspaceId)));
    }

    public static function ensureSettings(string $workspaceId): AiWorkspaceSettings
    {
        return AiWorkspaceSettings::withoutWorkspaceScope()->createOrFirst(['workspace_id' => $workspaceId]);
    }

    private function exceeded(string $workspaceId, string $estimate, ?AiPlatformSettings $platform, AiWorkspaceSettings $settings): ?AiFailure
    {
        $over = static fn (string $spent, mixed $limit): bool => bccomp(bcadd($spent, $estimate, 6), (string) $limit, 6) > 0;

        return match (true) {
            $platform !== null && $over($this->spentOnPlatform(), $platform->budget_total_usd),
            $platform !== null && $over($this->spentOnPlatform($workspaceId), $settings->platform_limit_usd) => AiFailure::PlatformLimitExceeded,
            $settings->budget_total_usd !== null && $over($this->spent($workspaceId), $settings->budget_total_usd) => AiFailure::BudgetExceeded,
            default => null,
        };
    }

    private function sum(Builder $entries): string
    {
        $sum = $entries->sum('cost_usd');

        return is_string($sum) ? $sum : number_format((float) $sum, 6, '.', '');
    }

    private function refusal(
        AiCall $call,
        ?AiPlatformSettings $platform,
        AiWorkspaceSettings $settings,
        AiConnection $connection,
        AiModel $model,
    ): ?AiFailure {
        return match (true) {
            $platform !== null && ! $platform->is_enabled => AiFailure::PlatformDisabled,
            ! $settings->is_enabled => AiFailure::WorkspaceDisabled,
            ! $connection->is_enabled => AiFailure::ConnectionDisabled,
            ! $model->is_enabled => AiFailure::ModelDisabled,
            ! $model->hasPrice() => AiFailure::ModelWithoutPrice,
            $platform !== null && ($platform->budget_total_usd === null || $settings->platform_limit_usd === null) => AiFailure::PlatformLimitNotSet,
            // On platform connections the platform limit already applies; own keys have no other brake.
            $platform === null && $settings->budget_total_usd === null => AiFailure::BudgetNotSet,
            $call->estimatedInputTokens() > (int) config('ai_gateway.limits.max_input_tokens'),
            $call->maxOutputTokens < 1,
            $call->maxOutputTokens > (int) config('ai_gateway.limits.max_output_tokens') => AiFailure::InputTooLarge,
            default => null,
        };
    }

    private static function blockedOutcome(AiFailure $failure): AiUsageOutcome
    {
        return match ($failure) {
            AiFailure::PlatformLimitNotSet, AiFailure::PlatformLimitExceeded,
            AiFailure::BudgetNotSet, AiFailure::BudgetExceeded, AiFailure::ModelWithoutPrice => AiUsageOutcome::BudgetBlocked,
            AiFailure::InputTooLarge => AiUsageOutcome::ScopeBlocked,
            default => AiUsageOutcome::DisabledBlocked,
        };
    }
}
