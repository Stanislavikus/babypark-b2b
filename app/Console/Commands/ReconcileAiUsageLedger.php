<?php

namespace App\Console\Commands;

use App\Enums\AiUsageOutcome;
use App\Models\AiUsageEntry;
use Illuminate\Console\Command;

class ReconcileAiUsageLedger extends Command
{
    protected $signature = 'ai:ledger-reconcile';

    protected $description = 'Close AI calls whose worker died; their estimated cost stays counted';

    public function handle(): int
    {
        $closed = AiUsageEntry::withoutWorkspaceScope()
            ->where('outcome', AiUsageOutcome::Reserved)
            ->where('created_at', '<', now()->subMinutes((int) config('ai_gateway.stale_reservation_minutes')))
            ->update(['outcome' => AiUsageOutcome::Timeout]);

        $this->info("Closed: {$closed}");

        return self::SUCCESS;
    }
}
