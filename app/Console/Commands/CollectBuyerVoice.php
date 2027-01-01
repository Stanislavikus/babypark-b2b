<?php

namespace App\Console\Commands;

use App\Enums\BuyerVoiceState;
use App\Enums\BuyerVoiceStep;
use App\Models\BuyerVoiceLookup;
use App\Models\Product;
use App\Services\Ai\AiBudgetGuard;
use App\Services\Ai\BuyerVoice\BuyerVoiceCollector;
use App\Services\Ai\BuyerVoice\BuyerVoiceWork;
use App\Support\Workspace\WorkspaceContext;
use Illuminate\Console\Command;

/** The same work as the button of a product, for many products, with a table of what was found. Nothing is paid without `--confirm`. */
final class CollectBuyerVoice extends Command
{
    protected $signature = 'buyer-voice:collect
        {--sku=* : products to take, the newest when empty}
        {--limit=20 : how many products, at most 50}
        {--only-collect : save the reviews and ask no AI model, the analysis is started later}
        {--confirm : send paid requests}';

    protected $description = 'Find and analyse reviews of products of the shop';

    public function handle(BuyerVoiceCollector $collector, BuyerVoiceWork $work, AiBudgetGuard $budget, WorkspaceContext $context): int
    {
        // Products are read in the current workspace only (GAP-004), so another one cannot be chosen here.
        $workspace = $context->current();
        $ids = Product::withoutWorkspaceScope()->where('workspace_id', $workspace->id)
            ->when($this->option('sku') !== [], fn ($query) => $query->whereIn('sku', $this->option('sku')))
            ->latest('id')->limit(min(BuyerVoiceWork::MAX_PRODUCTS, max(1, (int) $this->option('limit'))))->pluck('id')->map(intval(...))->all();
        ['models' => $models, 'unknown' => $unknown] = $collector->models($workspace, count($ids), $ids);

        $this->table(['Model', 'Country', 'By', 'State', 'Collected', 'Found product'], $collector->lookups($workspace, $models)
            ->map(static fn (BuyerVoiceLookup $lookup): array => [
                $lookup->brand.' '.$lookup->model,
                $lookup->country,
                $lookup->search_by->value,
                $lookup->state === BuyerVoiceState::Failed ? 'failed: '.$lookup->failure?->value : $lookup->state->value,
                $lookup->records_count,
                mb_strimwidth((string) $lookup->found_title, 0, 60, '…'),
            ])->all());
        $this->line(sprintf('Models: %d. Without a brand or a model: %d.', count($models), count($unknown)));
        $this->line('The search costs at most $'.BuyerVoiceCollector::estimate(count($models)).' for models never asked before.');
        $this->line('Spent on this work: $'.$budget->spentOnTask((string) $workspace->id, BuyerVoiceCollector::TASK));

        if (! $this->option('confirm')) {
            $this->warn('Nothing was sent. Add --confirm to pay for it.');

            return self::SUCCESS;
        }
        $this->info('Taken into work: '.$work->start($workspace, $ids, step: $this->option('only-collect') ? BuyerVoiceStep::Collect : BuyerVoiceStep::All).'. Run the command without --confirm to see the result.');

        return self::SUCCESS;
    }
}
