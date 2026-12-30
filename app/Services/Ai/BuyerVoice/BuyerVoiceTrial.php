<?php

namespace App\Services\Ai\BuyerVoice;

use App\Enums\BuyerVoiceMode;
use App\Enums\BuyerVoiceStatus;
use App\Models\BuyerVoiceInsight;
use App\Models\BuyerVoiceQuestions;
use App\Models\Workspace;
use Illuminate\Support\Facades\Cache;

/**
 * Whether texts may go into cards without a person. A person checks what the platform has prepared; the automation may be
 * switched on only inside the limits, and it stops by itself as soon as the errors found leave them.
 */
final readonly class BuyerVoiceTrial
{
    /** So many prepared results are checked before the start; a smaller shop checks all it has. */
    public const CHECKED = 100;

    /** Fewer prove nothing. */
    public const LEAST_CHECKED = 10;

    /** Percent of results that need no decision of a person. */
    public const WITHOUT_PERSON = 95;

    private const KEPT_MINUTES = 10;

    /** Percent of wrong statements or answers. */
    public const ERRORS = 2;

    /**
     * @param  int  $ready  results with something to show
     * @param  int  $asks  of them wait for a decision of a person
     * @param  int  $checked  results a person has checked just as the rules show them now
     * @param  int  $made  results a person has ever checked, also those that have changed since
     * @param  int  $items  statements or answers in them
     * @param  int  $errors  of them wrong
     * @param  int  $dangers  of them about safety and not marked so
     * @param  list<string|int>  $unchecked  keys of models or products still to be checked
     */
    private function __construct(
        public BuyerVoiceMode $mode,
        public int $ready,
        public int $asks,
        public int $checked,
        public int $made,
        public int $items,
        public int $errors,
        public int $dangers,
        public array $unchecked,
    ) {}

    /** @param array<string, ReviewSummary> $summaries  by the settings in force */
    public static function ofReviews(ReviewSettings $settings, array $summaries): self
    {
        $current = array_filter($summaries, static fn (ReviewSummary $summary): bool => $summary->insight->isCurrent());
        $ready = array_filter($current, static fn (ReviewSummary $summary): bool => $summary->isReady() || $summary->needsPerson());

        return self::count(
            $settings->mode,
            $ready,
            array_map(static fn (ReviewSummary $summary): ?array => $summary->insight->checked, $current),
            $current,
        );
    }

    /** @param array<int, ProductQuestions> $questions  by the settings in force */
    public static function ofQuestions(QuestionSettings $settings, array $questions): self
    {
        return self::count(
            $settings->mode,
            array_filter($questions, static fn (ProductQuestions $product): bool => $product->needsPerson()
                || array_any($product->having(BuyerVoiceStatus::Shown), static fn (array $item): bool => ! $item['is_edited'])),
            array_map(static fn (ProductQuestions $product): ?array => $product->work->checked, $questions),
            $questions,
        );
    }

    /** Whether texts of this process go into cards by themselves now. */
    public static function isAutomatic(Workspace $workspace, string $process): bool
    {
        $isReviews = $process === ReviewSettings::PROCESS;
        $mode = $isReviews ? ReviewSettings::inForce($workspace)->mode : QuestionSettings::inForce($workspace)->mode;
        if ($mode !== BuyerVoiceMode::Auto) {
            return false;
        }
        $reader = app(BuyerVoiceReader::class);
        // The whole shop is counted again only after a check or a change of the rules.
        $settings = $isReviews ? ReviewSettings::inForce($workspace) : QuestionSettings::inForce($workspace);
        $checks = $isReviews
            ? BuyerVoiceInsight::withoutWorkspaceScope()->where('workspace_id', $workspace->id)->where('version', BuyerVoiceAnalyst::VERSION)->where('model_key', 'not like', SavedReviews::ASIDE.'%')->whereNotNull('checked')->pluck('checked')
            : BuyerVoiceQuestions::withoutWorkspaceScope()->where('workspace_id', $workspace->id)->whereNotNull('checked')->pluck('checked');

        return Cache::remember(
            'buyer-voice-automatic:'.md5(serialize([$workspace->id, $settings, $checks->all()])),
            now()->addMinutes(self::KEPT_MINUTES),
            static fn (): bool => ($isReviews
                ? self::ofReviews($settings, $reader->summaries($workspace, $settings))
                : self::ofQuestions($settings, $reader->questions($workspace, $settings)))->isWithinLimits(),
        );
    }

    public function needed(): int
    {
        return min(self::CHECKED, max(self::LEAST_CHECKED, $this->ready));
    }

    public function withoutPerson(): float
    {
        return $this->ready === 0 ? 0.0 : floor(1000 * ($this->ready - $this->asks) / $this->ready) / 10;
    }

    public function errorPercent(): float
    {
        return $this->items === 0 ? 0.0 : ceil(1000 * $this->errors / $this->items) / 10;
    }

    /**
     * The errors found so far let the automation go on. When other rules or a new analysis have changed most of what was checked,
     * the check proves nothing about the texts of today.
     */
    public function isWithinLimits(): bool
    {
        return $this->checked >= self::LEAST_CHECKED && $this->checked * 2 >= $this->made && $this->errors * 100 <= $this->items * self::ERRORS && $this->dangers === 0;
    }

    public function canStart(): bool
    {
        return $this->isWithinLimits() && $this->checked >= $this->needed() && ($this->ready - $this->asks) * 100 >= $this->ready * self::WITHOUT_PERSON;
    }

    public function isStopped(): bool
    {
        return $this->mode === BuyerVoiceMode::Auto && ! $this->isWithinLimits();
    }

    /**
     * @param  array<string|int, ReviewSummary|ProductQuestions>  $ready
     * @param  array<string|int, array{seen: list<string>, errors: list<string>, safety: list<string>}|null>  $checks
     * @param  array<string|int, ReviewSummary|ProductQuestions>  $results  everything the checks belong to
     */
    private static function count(BuyerVoiceMode $mode, array $ready, array $checks, array $results): self
    {
        $checks = array_filter($checks);
        // Other rules may show something nobody has looked at: such a result has to be checked again, the rest stays checked.
        $valid = array_filter($checks, static fn (string|int $key): bool => BuyerVoiceDecisions::unseen($results[$key]) === [], ARRAY_FILTER_USE_KEY);

        return new self(
            mode: $mode,
            ready: count($ready),
            asks: count(array_filter($ready, static fn (ReviewSummary|ProductQuestions $result): bool => $result->needsPerson())),
            checked: count($valid),
            made: count($checks),
            items: array_sum(array_map(static fn (array $check): int => count($check['seen']), $checks)),
            errors: array_sum(array_map(static fn (array $check): int => count(array_unique([...$check['errors'], ...$check['safety']])), $checks)),
            dangers: array_sum(array_map(static fn (array $check): int => count($check['safety']), $checks)),
            unchecked: array_values(array_keys(array_diff_key($ready, $valid))),
        );
    }
}
