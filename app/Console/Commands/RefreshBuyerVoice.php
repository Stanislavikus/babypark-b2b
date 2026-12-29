<?php

namespace App\Console\Commands;

use App\Services\Ai\BuyerVoice\BuyerVoiceTexts;
use App\Support\Workspace\WorkspaceContext;
use Illuminate\Console\Command;

/** Brings texts for buyers in line with changed characteristics, rules and decisions. Asks no AI and pays for nothing. */
final class RefreshBuyerVoice extends Command
{
    protected $signature = 'buyer-voice:refresh {--limit=200 : how many products at once}';

    protected $description = 'Renew texts for buyers after a characteristic, a rule or a decision has changed';

    public function handle(BuyerVoiceTexts $texts, WorkspaceContext $context): int
    {
        // Products are read in the current workspace only (GAP-004), so another one cannot be chosen here.
        $this->line('Products looked through: '.$texts->refresh($context->current(), max(1, (int) $this->option('limit'))).'.');

        return self::SUCCESS;
    }
}
