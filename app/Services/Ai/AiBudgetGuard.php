<?php

namespace App\Services\Ai;

use App\Enums\AiFailure;
use App\Enums\AiUsageOutcome;
use App\Models\AiConnection;
use App\Models\AiModel;
use App\Models\AiUsageEntry;
use App\Models\AiWorkspaceSettings;
use Illuminate\Support\Facades\DB;

/**
 * One budget per workspace, shared by all its connections. The estimate is committed as a `reserved` row
 * while the settings row is locked, before any HTTP request, so parallel jobs cannot overspend together.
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
        $workspaceId = (string) $call->model->workspace_id;
        self::ensureSettings($workspaceId);

        [$entry, $model, $failure] = DB::transaction(function () use ($call, $connection, $workspaceId): array {
            $settings = AiWorkspaceSettings::withoutWorkspaceScope()
                ->where('workspace_id', $workspaceId)
                ->lockForUpdate()
                ->firstOrFail();
            // Read again under the lock: the switches or the price may have changed since the job was queued.
            $freshConnection = AiConnection::withoutWorkspaceScope()->findOrFail($connection->id);
            $model = AiModel::withoutWorkspaceScope()->findOrFail($call->model->id);

            $failure = $this->refusal($call, $settings, $freshConnection, $model);
            $estimate = $failure === null
                ? AiCost::of($model, $call->estimatedInputTokens(), $call->maxOutputTokens)
                : '0';

            if ($failure === null
                && bccomp(bcadd($this->spent($workspaceId), $estimate, 6), (string) $settings->budget_total_usd, 6) > 0) {
                $failure = AiFailure::BudgetExceeded;
            }

            $entry = AiUsageEntry::query()->create([
                'workspace_id' => $workspaceId,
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

    /** Reserved rows count at their estimate. */
    public function spent(string $workspaceId): string
    {
        $sum = AiUsageEntry::withoutWorkspaceScope()->where('workspace_id', $workspaceId)->sum('cost_usd');

        return is_string($sum) ? $sum : number_format((float) $sum, 6, '.', '');
    }

    public static function ensureSettings(string $workspaceId): AiWorkspaceSettings
    {
        return AiWorkspaceSettings::withoutWorkspaceScope()->createOrFirst(['workspace_id' => $workspaceId]);
    }

    private function refusal(
        AiCall $call,
        AiWorkspaceSettings $settings,
        AiConnection $connection,
        AiModel $model,
    ): ?AiFailure {
        return match (true) {
            ! $settings->is_enabled => AiFailure::WorkspaceDisabled,
            ! $connection->is_enabled => AiFailure::ConnectionDisabled,
            ! $model->is_enabled => AiFailure::ModelDisabled,
            ! $model->hasPrice() => AiFailure::ModelWithoutPrice,
            $settings->budget_total_usd === null => AiFailure::BudgetNotSet,
            $call->estimatedInputTokens() > (int) config('ai_gateway.limits.max_input_tokens'),
            $call->maxOutputTokens < 1,
            $call->maxOutputTokens > (int) config('ai_gateway.limits.max_output_tokens') => AiFailure::InputTooLarge,
            default => null,
        };
    }

    private static function blockedOutcome(AiFailure $failure): AiUsageOutcome
    {
        return match ($failure) {
            AiFailure::BudgetNotSet, AiFailure::BudgetExceeded, AiFailure::ModelWithoutPrice => AiUsageOutcome::BudgetBlocked,
            AiFailure::InputTooLarge => AiUsageOutcome::ScopeBlocked,
            default => AiUsageOutcome::DisabledBlocked,
        };
    }
}
