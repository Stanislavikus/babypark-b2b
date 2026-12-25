<?php

namespace App\Console\Commands;

use App\Enums\BuyerVoiceKind;
use App\Enums\BuyerVoiceState;
use App\Models\BuyerVoiceLookup;
use App\Models\Product;
use App\Models\Workspace;
use App\Services\Ai\AiBudgetGuard;
use App\Services\Ai\AiCallFailed;
use App\Services\Ai\BuyerVoice\BuyerVoiceCollector;
use Illuminate\Console\Command;

/** Trial of the search for reviews and questions. Nothing is paid without `--confirm`; it changes no product. */
final class CollectBuyerVoice extends Command
{
    protected $signature = 'buyer-voice:collect
        {--workspace= : the default workspace when empty}
        {--sku=* : products to take, the newest when empty}
        {--limit=20 : how many different models}
        {--countries=UA,DE}
        {--reviews=50 : how many reviews of one model in one country}
        {--max-usd=1 : limit for all runs together}
        {--confirm : send paid requests}';

    protected $description = 'Search the internet for reviews and questions about models of a workspace';

    public function handle(BuyerVoiceCollector $collector, AiBudgetGuard $budget): int
    {
        $workspace = Workspace::query()
            ->when($this->option('workspace'), static fn ($query, $id) => $query->whereKey($id), static fn ($query) => $query->where('is_default', true))
            ->firstOrFail();
        $countries = array_values(array_unique(array_filter(explode(',', strtoupper((string) $this->option('countries'))))));
        $limit = (string) $this->option('max-usd');
        $reviews = min(500, max(10, (int) $this->option('reviews')));

        if (array_diff($countries, array_keys(BuyerVoiceCollector::LANGUAGES)) !== [] || $countries === [] || preg_match('/^\d+(\.\d{1,6})?$/', $limit) !== 1) {
            $this->error('Unknown country or limit.');

            return self::FAILURE;
        }

        $ids = $this->option('sku') === [] ? null : Product::withoutWorkspaceScope()
            ->where('workspace_id', $workspace->id)->whereIn('sku', $this->option('sku'))->pluck('id')->all();
        ['models' => $models, 'unknown' => $unknown] = $collector->models($workspace, max(1, (int) $this->option('limit')), $ids);

        foreach ($models as $model) {
            $this->line('  '.$model->query());
        }
        $this->line(sprintf('Models: %d. Without a brand or a model: %d.', count($models), count($unknown)));
        $this->line('At most $'.BuyerVoiceCollector::estimate(count($models), count($countries), $reviews).' for models never asked before.');

        if (! $this->option('confirm')) {
            $this->warn('Nothing was sent. Add --confirm to pay for it.');

            return self::SUCCESS;
        }

        $failure = null;
        $waiting = 0;
        foreach ([
            static fn () => $collector->start($workspace, $models, $countries, $limit),
            static function () use ($collector, $workspace, $reviews, $limit, &$waiting): void {
                $waiting = $collector->advance($workspace, $reviews, $limit);
            },
        ] as $step) {
            try {
                $step();
            } catch (AiCallFailed $exception) {
                $failure = $exception;
                $this->error($exception->reason->message());
            }
        }

        $this->report($collector, $workspace);
        $this->line('Spent on this work: $'.$budget->spentOnTask((string) $workspace->id, BuyerVoiceCollector::TASK));
        if ($waiting > 0) {
            $this->warn("Answers still being prepared: {$waiting}. Run the same command again later.");
        }

        return $failure === null ? self::SUCCESS : self::FAILURE;
    }

    private function report(BuyerVoiceCollector $collector, Workspace $workspace): void
    {
        $this->table(['Model', 'Country', 'What', 'State', 'Collected', 'Named by the service', 'Found product'], $collector->lookups($workspace)
            ->map(static fn (BuyerVoiceLookup $lookup): array => [
                $lookup->brand.' '.$lookup->model,
                $lookup->country,
                $lookup->kind->value,
                $lookup->state === BuyerVoiceState::Failed ? 'failed: '.$lookup->failure?->value : $lookup->state->value,
                $lookup->records_count,
                $lookup->kind === BuyerVoiceKind::Reviews ? $lookup->found_reviews : '',
                mb_strimwidth((string) $lookup->found_title, 0, 60, '…'),
            ])->all());
    }
}
