<?php

namespace App\Services\Ai\BuyerVoice;

use App\Enums\AiFailure;
use App\Enums\BuyerVoiceState;
use App\Enums\BuyerVoiceStep;
use App\Jobs\Ai\PrepareBuyerVoiceJob;
use App\Models\BuyerVoiceInsight;
use App\Models\BuyerVoiceLookup;
use App\Models\BuyerVoiceQuestions;
use App\Models\Product;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Ai\AiCallFailed;
use App\Services\Ai\Names\NameCatalog;
use App\Services\Ai\Names\NameProduct;
use App\Services\Localization\ContentLocaleResolver;
use Illuminate\Database\Eloquent\Builder;

/** From a click to a result in the card: search, analysis of the model, answers for each product. */
final class BuyerVoiceWork
{
    /** One job never pays for more products. */
    public const MAX_PRODUCTS = 50;

    /** Work without a sign of life for so long was lost together with its worker. */
    private const LOST_MINUTES = 30;

    /** Shops get new products and reviews, so after this time «not found» is worth asking again. */
    private const ASK_AGAIN_DAYS = 30;

    /**
     * After so many seconds one run starts nothing more. A model thinks longer than that, so a run makes one slow step and
     * gives the queue back: checks and transfers of products wait in the same one.
     */
    private const SECONDS = 5;

    public function __construct(
        private readonly BuyerVoiceCollector $collector,
        private readonly BuyerVoiceAnalyst $analyst,
        private readonly BuyerVoiceTexts $texts,
        private readonly SavedReviews $saved,
        private readonly NameCatalog $catalog,
        private readonly ContentLocaleResolver $locales,
    ) {}

    /**
     * Takes products into work. Those already in work are left out.
     *
     * @param  list<int>  $productIds
     * @param  User|null  $actor  who has asked: the texts are written in the name of this person, without one they stay as they are
     * @return int how many were taken
     */
    public function start(Workspace $workspace, array $productIds, ?User $actor = null, BuyerVoiceStep $step = BuyerVoiceStep::All): int
    {
        if (! ReviewSettings::inForce($workspace)->outside) {
            return 0;
        }
        $taken = [];
        foreach (Product::withoutWorkspaceScope()->where('workspace_id', $workspace->id)->whereKey($productIds)->limit(self::MAX_PRODUCTS)->pluck('id') as $id) {
            $row = BuyerVoiceQuestions::withoutWorkspaceScope()->createOrFirst(['workspace_id' => $workspace->id, 'product_id' => $id], ['is_waiting' => true, 'started_by' => $actor?->id]);
            $isTaken = $row->wasRecentlyCreated || BuyerVoiceQuestions::withoutWorkspaceScope()->whereKey($row->id)
                ->where(static fn (Builder $query) => $query->where('is_waiting', false)->orWhere('updated_at', '<', now()->subMinutes(self::LOST_MINUTES)))
                ->update(['is_waiting' => true, 'failure' => null, 'started_by' => $actor?->id]) === 1;
            if ($isTaken) {
                $taken[] = (int) $id;
            }
        }
        if ($taken !== []) {
            // Reviews paid for earlier may have found their model since: then they are not bought again.
            $this->saved->settle($workspace, onlyAside: true);
            $this->saved->follow($workspace, $taken);
            $keys = $this->collector->models($workspace, count($taken), $taken)['products'];
            $models = array_values(array_unique($keys));
            if ($step->searches()) {
                $this->forgetSearches($workspace, $models);
            }
            if ($step === BuyerVoiceStep::All || $step === BuyerVoiceStep::Analyse) {
                $this->forgetAnalyses($workspace, $models);
            }
            PrepareBuyerVoiceJob::dispatch((string) $workspace->id, $taken, step: $step, agreed: $this->agreed($workspace, $keys));
        }

        return count($taken);
    }

    /**
     * What the start may pay for, by the same rule as its price. The work waits in a queue, and cards change in the meantime.
     *
     * @param  array<int, string>  $keys  of models by product
     * @return array{keys: array<int, string>, analyses: list<string>, answers: list<int>}
     */
    private function agreed(Workspace $workspace, array $keys): array
    {
        $models = array_values(array_unique($keys));

        return [
            'keys' => $keys,
            'analyses' => array_values(array_diff($models, array_map(strval(...), array_keys($this->analyst->current($workspace, $models))))),
            'answers' => $this->analyst->unanswered($workspace, $keys),
        ];
    }

    /**
     * One run: one slow step and everything that takes no time.
     *
     * @param  list<int>  $productIds
     * @param  array{keys: array<int, string>, analyses: list<string>, answers: list<int>}|null  $agreed  what may be paid for, null for work started before this was kept
     * @return array{waiting: list<int>, has_more: bool} products that still wait, and whether some of them can go on at once
     */
    public function advance(Workspace $workspace, array $productIds, BuyerVoiceStep $step = BuyerVoiceStep::All, ?array $agreed = null): array
    {
        if (! ReviewSettings::inForce($workspace)->outside) {
            // Switched off while the products were waiting: nothing more is paid for.
            array_walk($productIds, fn (int $id) => $this->finish($workspace, $id));

            return ['waiting' => [], 'has_more' => false];
        }
        $this->saved->follow($workspace, $productIds);
        ['models' => $models, 'products' => $keys] = $this->collector->models($workspace, count($productIds), $productIds);
        foreach (array_diff($productIds, array_keys($keys)) as $unknown) {
            $this->finish($workspace, $unknown);
        }
        foreach ($agreed === null ? [] : $keys as $id => $key) {
            if (($agreed['keys'][$id] ?? null) !== $key) {
                // Another model than the one whose price was shown.
                $this->finish($workspace, $id, $key, AiFailure::ChangedSince);
                unset($keys[$id]);
            }
        }
        $models = array_intersect_key($models, array_flip($keys));
        if ($models === []) {
            return ['waiting' => [], 'has_more' => false];
        }

        $refusal = null;
        try {
            if ($step->searches()) {
                $this->collector->advance($workspace, $models);
            }
        } catch (AiCallFailed $failure) {
            $refusal = $failure->reason;
        }
        $lookups = $this->collector->lookups($workspace, $models)->groupBy('model_key');
        $products = collect($this->catalog->products($workspace, count($keys), array_keys($keys)))->keyBy(static fn (NameProduct $product): string => $product->key);

        // Counted from here, so every run gets at least one step further.
        $deadline = now()->addSeconds(self::SECONDS);
        $waiting = [];
        $hasMore = false;
        foreach ($keys as $id => $key) {
            $states = $lookups->get($key)?->pluck('state') ?? collect();
            $isDone = $states->contains(BuyerVoiceState::Done);
            if (! $isDone && $refusal !== null) {
                $this->finish($workspace, $id, $key, $refusal);

                continue;
            }
            $isSearching = $step->searches() && ! $isDone && $states->contains(static fn (BuyerVoiceState $state): bool => $state->isWaiting() || $state === BuyerVoiceState::Planned || $state === BuyerVoiceState::Ordering);
            if ($isDone && ($step === BuyerVoiceStep::Collect || $step === BuyerVoiceStep::Free)) {
                // What is not ready stays as it is: the next start shows its price.
                $isAnswered = $step === BuyerVoiceStep::Free && $this->analyst->answerForFree($workspace, $products[(string) $id], $key, $this->row($workspace, $id));
                $this->finish($workspace, $id, $key);
                if ($isAnswered) {
                    $this->texts->fill($workspace, $id);
                }

                continue;
            }
            if ($isSearching || now() >= $deadline) {
                $waiting[] = $id;
                $hasMore = $hasMore || ! $isSearching;

                continue;
            }
            if (! $isDone) {
                $this->finish($workspace, $id, $key, $lookups->get($key)?->whereNotNull('failure')->last()?->failure);

                continue;
            }
            $isAnswerAgreed = $agreed === null || in_array($id, $agreed['answers'], true);
            if (($agreed !== null && ! in_array($key, $agreed['analyses'], true) && $this->analyst->current($workspace, [$key]) === [])
                || (! $isAnswerAgreed && ! $this->analyst->answerForFree($workspace, $products[(string) $id], $key, $this->row($workspace, $id)))) {
                $this->finish($workspace, $id, $key, AiFailure::ChangedSince);

                continue;
            }
            try {
                $insight = $this->analyst->insight($workspace, $key);
                if ($insight === null) {
                    $waiting[] = $id;

                    continue;
                }
                if (now() >= $deadline) {
                    $waiting[] = $id;
                    $hasMore = true;

                    continue;
                }
                $questions = $this->row($workspace, $id);
                $this->analyst->answer($workspace, $products[(string) $id], $insight, $questions);
                $this->finish($workspace, $id, $key);
                $this->texts->fill($workspace, $id);
            } catch (AiCallFailed $failure) {
                $this->finish($workspace, $id, $key, $failure->reason);
            }
        }
        BuyerVoiceQuestions::withoutWorkspaceScope()->where('workspace_id', $workspace->id)->whereIn('product_id', $waiting)->update(['updated_at' => now()]);

        return ['waiting' => $waiting, 'has_more' => $hasMore];
    }

    /**
     * Ends the work without a result.
     *
     * @param  list<int>  $productIds
     */
    public function giveUp(Workspace $workspace, array $productIds, AiFailure $failure): void
    {
        BuyerVoiceQuestions::withoutWorkspaceScope()->where('workspace_id', $workspace->id)->whereIn('product_id', $productIds)
            ->where('is_waiting', true)->update(['is_waiting' => false, 'failure' => $failure]);
    }

    private function finish(Workspace $workspace, int $productId, ?string $modelKey = null, ?AiFailure $failure = null): void
    {
        $this->row($workspace, $productId)->update(['is_waiting' => false, 'failure' => $failure] + ($modelKey === null ? [] : ['model_key' => $modelKey]));
    }

    private function row(Workspace $workspace, int $productId): BuyerVoiceQuestions
    {
        return BuyerVoiceQuestions::withoutWorkspaceScope()->createOrFirst(['workspace_id' => $workspace->id, 'product_id' => $productId]);
    }

    /**
     * A person has asked again: what failed, was lost or was not found long ago may be paid for once more.
     *
     * @param  list<string>  $modelKeys
     */
    private function forgetSearches(Workspace $workspace, array $modelKeys): void
    {
        $lost = now()->subMinutes(self::LOST_MINUTES);
        BuyerVoiceLookup::withoutWorkspaceScope()->where('workspace_id', $workspace->id)->whereIn('model_key', array_map(strval(...), $modelKeys))
            ->where(static fn (Builder $query) => $query->where('state', BuyerVoiceState::Failed)
                ->orWhere(static fn (Builder $query) => $query->whereIn('state', [BuyerVoiceState::Planned, BuyerVoiceState::Ordering])->where('updated_at', '<', $lost))
                ->orWhere(static fn (Builder $query) => $query->whereIn('state', [BuyerVoiceState::NotFound, BuyerVoiceState::Nothing])->where('updated_at', '<', now()->subDays(self::ASK_AGAIN_DAYS))))
            ->delete();
    }

    /**
     * The same for analyses. Those made by older instructions or without a language of the shop are made again.
     *
     * @param  list<string>  $modelKeys
     */
    private function forgetAnalyses(Workspace $workspace, array $modelKeys): void
    {
        $modelKeys = array_map(strval(...), $modelKeys);
        $lost = now()->subMinutes(self::LOST_MINUTES);
        BuyerVoiceInsight::withoutWorkspaceScope()->where('workspace_id', $workspace->id)->whereIn('model_key', $modelKeys)
            ->where(static fn (Builder $query) => $query->whereNotNull('failure')
                ->orWhere(static fn (Builder $query) => $query->whereNull('themes')->where('updated_at', '<', $lost)))
            ->delete();
        // The shop has added a language since, or the instructions have become better.
        $languages = $this->locales->enabled($workspace);
        BuyerVoiceInsight::withoutWorkspaceScope()->where('workspace_id', $workspace->id)->whereIn('model_key', $modelKeys)->get()
            ->reject(static fn (BuyerVoiceInsight $insight): bool => $insight->isCurrent() && $insight->isWrittenIn($languages))->each->delete();
    }
}
