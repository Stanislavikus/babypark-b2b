<?php

namespace App\Services\Ai;

use App\Models\AiConnection;
use App\Models\AiModel;
use App\Models\Workspace;
use Illuminate\Support\Collection;

/** Which model a process uses while nobody has chosen one for it. */
final class AiModelChoice
{
    /** A model of the shop itself goes first, then the cheapest one that is switched on. */
    public static function for(Workspace $workspace): ?AiModel
    {
        return self::usable($workspace)->first();
    }

    /**
     * Models of different providers, so that equal answers are a sign and not one opinion repeated.
     *
     * @return list<AiModel>
     */
    public static function independent(Workspace $workspace, int $count): array
    {
        return self::usable($workspace)->unique(static fn (AiModel $model): string => $model->aiConnection->driver)->take($count)->values()->all();
    }

    /** @return Collection<int, AiModel> */
    private static function usable(Workspace $workspace): Collection
    {
        return AiModel::query()
            ->whereIn('ai_connection_id', AiConnection::usableBy((string) $workspace->id)->where('is_enabled', true)->select('id'))
            ->where('is_enabled', true)->whereNotNull('input_price_per_mtok')->whereNotNull('output_price_per_mtok')
            ->with('aiConnection:id,workspace_id,driver')->get()
            ->sortBy([
                static fn (AiModel $a, AiModel $b): int => ($a->aiConnection->workspace_id === null) <=> ($b->aiConnection->workspace_id === null),
                static fn (AiModel $a, AiModel $b): int => (float) $a->output_price_per_mtok <=> (float) $b->output_price_per_mtok,
            ]);
    }
}
