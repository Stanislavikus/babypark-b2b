<?php

namespace App\Services\Ai\BuyerVoice;

use App\Models\BuyerVoiceDecision;
use App\Models\BuyerVoiceInsight;
use App\Models\BuyerVoiceQuestions;
use App\Models\Workspace;
use App\Services\Localization\ContentLocaleResolver;
use Illuminate\Support\Collection;

/** Everything collected for a shop, seen through the given rules. Reads only and pays for nothing. */
final class BuyerVoiceReader
{
    /** Products whose characteristics are read at once. */
    private const PORTION = 200;

    public function __construct(
        private readonly ProductFacts $facts,
        private readonly ContentLocaleResolver $locales,
    ) {}

    /** @return Collection<int, BuyerVoiceDecision> */
    public function decisions(Workspace $workspace): Collection
    {
        return BuyerVoiceDecision::withoutWorkspaceScope()->where('workspace_id', $workspace->id)->oldest()->orderBy('id')->get();
    }

    public function summary(Workspace $workspace, string $modelKey, ?ReviewSettings $settings = null): ?ReviewSummary
    {
        return $this->summaries($workspace, $settings ?? ReviewSettings::inForce($workspace), [$modelKey])[$modelKey] ?? null;
    }

    /**
     * @param  list<string>|null  $modelKeys  null for all analysed models
     * @return array<string, ReviewSummary> by key of the model
     */
    public function summaries(Workspace $workspace, ReviewSettings $settings, ?array $modelKeys = null): array
    {
        $decisions = $this->decisions($workspace);
        $summaries = [];
        $insights = BuyerVoiceInsight::withoutWorkspaceScope()->where('workspace_id', $workspace->id)->whereNotNull('themes')
            ->when($modelKeys !== null, static fn ($query) => $query->whereIn('model_key', array_map(strval(...), $modelKeys)))
            ->where('model_key', 'not like', SavedReviews::ASIDE.'%')->orderBy('model_key')->get();
        foreach ($insights as $insight) {
            $summaries[$insight->model_key] = ReviewSummary::of($insight, $settings, $decisions);
        }

        return $summaries;
    }

    public function question(Workspace $workspace, int $productId, ?QuestionSettings $settings = null): ?ProductQuestions
    {
        return $this->questions($workspace, $settings ?? QuestionSettings::inForce($workspace), [$productId])[$productId] ?? null;
    }

    /**
     * @param  list<int>|null  $productIds  null for all products with an analysis or a question of the staff
     * @return array<int, ProductQuestions> by product
     */
    public function questions(Workspace $workspace, QuestionSettings $settings, ?array $productIds = null): array
    {
        $decisions = $this->decisions($workspace);
        $languages = $this->locales->enabled($workspace);
        $result = [];
        $works = BuyerVoiceQuestions::withoutWorkspaceScope()->where('workspace_id', $workspace->id)
            ->where(static fn ($query) => $query->whereNotNull('items')->orWhereNotNull('edits'))
            ->when($productIds !== null, static fn ($query) => $query->whereIn('product_id', $productIds))->orderBy('product_id')->get();
        foreach ($works->chunk(self::PORTION) as $portion) {
            $facts = $this->facts->of($workspace, $portion->pluck('product_id')->map(intval(...))->values()->all());
            // Some questions are answered by the experience of buyers, seen through the rules of the reviews.
            $summaries = $this->summaries($workspace, ReviewSettings::inForce($workspace), $portion->pluck('model_key')->filter()->unique()->values()->all());
            foreach ($portion as $work) {
                $result[(int) $work->product_id] = ProductQuestions::of($work, $settings, $facts[(int) $work->product_id] ?? [], $decisions, $languages, $summaries[$work->model_key] ?? null);
            }
        }

        return $result;
    }
}
