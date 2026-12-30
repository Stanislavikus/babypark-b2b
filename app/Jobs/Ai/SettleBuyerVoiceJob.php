<?php

namespace App\Jobs\Ai;

use App\Models\Workspace;
use App\Services\Ai\BuyerVoice\SavedReviews;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** Gives paid reviews to their cards again after the dictionary has changed. Asks no service and pays for nothing. */
final class SettleBuyerVoiceJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public function __construct(private readonly string $workspaceId)
    {
        // Reads every card of the shop once.
        $this->onConnection('database_connectors')->onQueue('connectors');
    }

    public function handle(SavedReviews $saved): void
    {
        $workspace = Workspace::query()->find($this->workspaceId);
        if ($workspace !== null) {
            $saved->settle($workspace, onlyAside: true, withLost: true);
        }
    }
}
