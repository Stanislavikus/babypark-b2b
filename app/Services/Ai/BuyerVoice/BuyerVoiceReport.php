<?php

namespace App\Services\Ai\BuyerVoice;

use App\Enums\BuyerVoiceState;
use App\Models\BuyerVoiceInsight;
use App\Models\BuyerVoiceQuestions;
use App\Models\BuyerVoiceRecord;
use App\Models\Workspace;
use App\Services\Localization\ContentLocaleResolver;
use Illuminate\Support\Collection;

/** What the card of a product shows about its reviews. Reads only. */
final readonly class BuyerVoiceReport
{
    /**
     * @param  Collection<int, BuyerVoiceRecord>  $reviews
     * @param  list<string>  $languages  the main one first
     */
    private function __construct(
        public ?BuyerVoiceQuestions $work,
        public ?BuyerVoiceInsight $insight,
        public Collection $reviews,
        public ?string $foundTitle,
        public array $languages,
    ) {}

    public static function of(Workspace $workspace, int $productId): self
    {
        $collector = app(BuyerVoiceCollector::class);
        $work = BuyerVoiceQuestions::withoutWorkspaceScope()->where('workspace_id', $workspace->id)->where('product_id', $productId)->first();
        $key = $work?->model_key;
        $settings = app(ContentLocaleResolver::class)->settings($workspace);

        return new self(
            $work,
            $key === null ? null : BuyerVoiceInsight::withoutWorkspaceScope()
                ->where('workspace_id', $workspace->id)->where('model_key', $key)->whereNotNull('themes')->first(),
            $key === null ? collect() : $collector->reviews($workspace, $key),
            $key === null ? null : $collector->lookups($workspace, [$key => true])->firstWhere('state', BuyerVoiceState::Done)?->found_title,
            array_values(array_unique([$settings->primary, ...$settings->enabled])),
        );
    }

    public function isWaiting(): bool
    {
        return (bool) $this->work?->is_waiting;
    }

    /** Key of the text that explains why there is nothing to show, null when there is something. */
    public function emptyReason(): ?string
    {
        return match (true) {
            $this->insight !== null => null,
            $this->work === null => 'not_asked',
            $this->work->failure !== null => null,
            $this->work->model_key === null => 'no_model',
            default => 'not_found',
        };
    }

    /** @return list<array{is_like: bool, texts: array<string, string>, question: string, is_safety: bool, reviews: list<int>, quotes?: list<string>}> */
    public function themes(bool $isLike): array
    {
        return array_values(array_filter($this->insight?->themes ?? [], static fn (array $theme): bool => $theme['is_like'] === $isLike));
    }

    /** Why the summary may not be shown to buyers, null when it may. */
    public function obstacle(): ?string
    {
        return match (true) {
            $this->insight === null, $this->insight->isFitForBuyers() => null,
            ! $this->insight->isCurrent() => 'outdated',
            $this->insight->doubt !== null => $this->insight->doubt->value,
            $this->insight->reviews < BuyerVoiceInsight::MIN_REVIEWS => 'few_reviews',
            $this->insight->shops < BuyerVoiceInsight::MIN_SHOPS => 'one_shop',
            default => 'no_repeats',
        };
    }
}
