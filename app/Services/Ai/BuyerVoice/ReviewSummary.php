<?php

namespace App\Services\Ai\BuyerVoice;

use App\Enums\BuyerVoiceStatus;
use App\Models\BuyerVoiceDecision;
use App\Models\BuyerVoiceInsight;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Lang;

/**
 * What buyers may see of the reviews of one model by the rules of the shop and the decisions of people. Counts and composes
 * without AI, so other rules are tried on everything collected at no cost.
 */
final readonly class ReviewSummary
{
    /** Buyers disagree unless one side has more than so many times the voices of the other. The same for praise and complaints. */
    private const DISPUTED_PART = 3;

    /**
     * @param  list<array{key: string, is_like: bool, texts: array<string, string>, short: array<string, string>, count: int, quotes: list<string>, against: list<string>, mixed: list<string>, voices: int, about: array<string, string>, is_disputed: bool, is_outvoted: bool, is_safety: bool, topic: string|null, wording: string, written: array<string, array<string, string>>, decision: string|null, is_edited: bool, is_decided: bool, status: BuyerVoiceStatus}>  $statements  the most repeated first
     * @param  list<BuyerVoiceDecision>  $lost  decisions about statements a new analysis no longer has
     */
    private function __construct(
        public BuyerVoiceInsight $insight,
        public ReviewSettings $settings,
        public array $statements,
        public array $lost,
    ) {}

    /** @param Collection<int, BuyerVoiceDecision> $decisions  of the shop */
    public static function of(BuyerVoiceInsight $insight, ReviewSettings $settings, Collection $decisions): self
    {
        $decisions = $decisions->where('process', ReviewSettings::PROCESS);
        $hidden = $decisions->where('model_key', '')->where('is_shown', false)->pluck('subject')->all();
        $own = $decisions->where('model_key', $insight->model_key)->values();
        $statements = $used = [];

        foreach ($insight->themes ?? [] as $theme) {
            $key = self::keyOf($theme);
            $decision = $own->firstWhere('subject', $key)
                ?? $own->first(static fn (BuyerVoiceDecision $decision): bool => ! isset($used[$decision->id])
                    && array_intersect($decision->quotes ?? [], $theme['quotes'] ?? []) !== []);
            if ($decision !== null) {
                $used[$decision->id] = true;
            }
            $texts = array_filter($decision->texts['texts'] ?? []) + $theme['texts'];
            $count = count($theme['reviews']);
            $topic = self::topicOf($theme, $settings, $texts);
            $statements[] = [
                'key' => $key,
                'is_like' => $theme['is_like'],
                'texts' => $texts,
                'short' => array_filter($decision->texts['short'] ?? []) + ($theme['short'] ?? []),
                'count' => $count,
                'quotes' => $theme['quotes'] ?? [],
                'against' => $against = $theme['against'] ?? [],
                'mixed' => $mixed = $theme['mixed'] ?? [],
                // How many speak of it as the statement does, at least partly.
                'voices' => $voices = $count + count($mixed),
                'about' => $theme['about'] ?? [],
                'is_disputed' => (count($against) + count($mixed)) * self::DISPUTED_PART >= $count,
                'is_outvoted' => count($against) > $voices * self::DISPUTED_PART,
                'is_safety' => $theme['is_safety'],
                'topic' => $topic,
                'wording' => self::wordingOf($theme),
                'written' => $decision->texts ?? [],
                'decision' => $decision?->id,
                'is_edited' => $decision?->texts !== null,
                'is_decided' => $decision !== null,
                'status' => match (true) {
                    $decision !== null => $decision->is_shown ? BuyerVoiceStatus::Shown : BuyerVoiceStatus::Hidden,
                    // Neither a higher number nor a word of the shop hides a danger from the person who decides.
                    $topic !== null && $voices >= ReviewSettings::LEAST['min_repeats'] => in_array($topic, $hidden, true) ? BuyerVoiceStatus::Hidden : BuyerVoiceStatus::Asks,
                    ReviewSettings::wordIn($settings->skipWords, $texts) !== null => BuyerVoiceStatus::Skipped,
                    $voices < $settings->minRepeats, $topic !== null => BuyerVoiceStatus::Few,
                    default => BuyerVoiceStatus::Shown,
                },
            ];
        }

        return new self($insight, $settings, $statements, $own->reject(static fn (BuyerVoiceDecision $decision): bool => isset($used[$decision->id]))->values()->all());
    }

    /** Stays the same while the analysis does. MySQL returns the languages in another order, so the first by name is taken. */
    public static function keyOf(array $theme): string
    {
        $texts = $theme['texts'];
        ksort($texts);

        return 'statement:'.substr(hash('sha256', ($theme['is_like'] ? '+' : '-').reset($texts)), 0, 24);
    }

    /** The words a check of a person was made for, in all languages. */
    private static function wordingOf(array $theme): string
    {
        $texts = [$theme['texts'], $theme['short'] ?? []];
        array_walk($texts, static fn (array &$text): bool => ksort($text));

        return hash('sha256', json_encode($texts, JSON_THROW_ON_ERROR));
    }

    /** @return list<array<string, mixed>> */
    public function having(BuyerVoiceStatus $status): array
    {
        return array_values(array_filter($this->statements, static fn (array $statement): bool => $statement['status'] === $status));
    }

    /** Why there is nothing for buyers, null when there is a text. */
    public function obstacle(): ?string
    {
        $shown = $this->having(BuyerVoiceStatus::Shown);
        // Said often enough to be a complaint of buyers, whatever the shop has decided about it.
        $complaints = array_filter($this->statements, static fn (array $statement): bool => ! $statement['is_like'] && $statement['voices'] >= ReviewSettings::LEAST['min_repeats']);

        return match (true) {
            ! $this->settings->outside => 'outside_off',
            ! $this->insight->isCurrent() => 'outdated',
            $this->insight->doubt !== null => $this->insight->doubt->value,
            $this->insight->reviews < $this->settings->minReviews => 'few_reviews',
            $this->insight->shops < $this->settings->minShops => 'one_shop',
            $shown === [] => $this->having(BuyerVoiceStatus::Asks) === [] ? 'no_repeats' : 'asks',
            // Praise alone would mislead when buyers have named a fault.
            $complaints !== [] && array_all($shown, static fn (array $statement): bool => $statement['is_like']) => 'only_praise',
            default => null,
        };
    }

    public function isReady(): bool
    {
        return $this->obstacle() === null;
    }

    /** Enough different reviews, and no doubt about them. */
    public function isTrusted(): bool
    {
        return $this->insight->isCurrent() && $this->insight->doubt === null && $this->settings->outside
            && $this->insight->reviews >= $this->settings->minReviews && $this->insight->shops >= $this->settings->minShops;
    }

    /** Only a person can go on: a danger without a decision, or a decision that no longer fits. */
    public function needsPerson(): bool
    {
        return $this->isTrusted() && ($this->having(BuyerVoiceStatus::Asks) !== [] || $this->lost !== []);
    }

    /** The text of the field, empty when there is nothing to show or the language has no headings. */
    public function html(string $locale): string
    {
        // Headings in another language would spoil the page.
        if (! $this->isReady() || ! Lang::hasForLocale('buyer_texts.note', $locale)) {
            return '';
        }
        $html = '';
        foreach ($this->settings->blocks as $block) {
            if ($block === ReviewSettings::BLOCK_SHORT) {
                $short = $this->short($locale);
                $html .= $short === '' ? '' : '<p>'.e($short).'</p>';

                continue;
            }
            foreach (['likes' => true, 'complaints' => false] as $heading => $isLike) {
                $items = array_map(fn (array $statement): string => '<li><p>'.e($statement['texts'][$locale].$this->mentions($statement, $locale)).'</p></li>', $this->shown($isLike, 'texts', $locale));
                $html .= $items === [] ? '' : '<h3>'.e(__('buyer_texts.'.$heading, [], $locale)).'</h3><ul>'.implode('', $items).'</ul>';
            }
        }

        return $html === '' ? '' : $html.'<p><em>'.e(__('buyer_texts.note', ['count' => $this->insight->reviews], $locale)).'</em></p>';
    }

    /**
     * How many buyers say it, with the space before it. That others say the reverse is told whatever the shop has chosen.
     *
     * @param  array<string, mixed>  $statement
     */
    public function mentions(array $statement, string $locale): string
    {
        $counts = ['count' => $statement['count'], 'against' => count($statement['against']), 'mixed' => count($statement['mixed'])];

        return match (true) {
            $statement['is_disputed'] => ' '.__(match (true) {
                ! $this->settings->showCounts => 'buyer_texts.disputed',
                $statement['mixed'] !== [] => 'buyer_texts.disputed_mixed',
                default => 'buyer_texts.disputed_counts',
            }, $counts, $locale),
            $this->settings->showCounts => ' '.__('buyer_texts.mentions', $counts, $locale),
            default => '',
        };
    }

    /** One or two sentences made of the statements that are shown and of nothing else. What buyers disagree about is named without taking a side. */
    public function short(string $locale): string
    {
        if (! Lang::hasForLocale('buyer_texts.short_likes', $locale)) {
            return '';
        }
        $join = static function (array $statements) use ($locale): string {
            $words = array_map(static fn (array $statement): string => $statement['short'][$locale], $statements);
            $last = array_pop($words);

            return $words === [] ? (string) $last : implode(', ', $words).' '.__('buyer_texts.and', [], $locale).' '.$last;
        };
        $agreed = static fn (array $statement): bool => ! $statement['is_disputed'];
        $likes = array_values(array_filter($this->shown(true, 'short', $locale), $agreed));
        $complaints = array_values(array_filter($this->shown(false, 'short', $locale), $agreed));
        // The few against many are told in the list with the numbers of both.
        $disputed = array_filter($this->having(BuyerVoiceStatus::Shown), static fn (array $statement): bool => $statement['is_disputed'] && ! $statement['is_outvoted']);
        $about = array_values(array_unique(array_map(static fn (array $statement): string => mb_strtolower($statement['about'][$locale] ?? ''), $disputed)));
        if (in_array('', $about, true)) {
            return '';
        }
        if ($likes !== [] && $complaints === [] && $about === [] && array_filter($this->shown(false, 'texts', $locale), static fn (array $statement): bool => ! $statement['is_outvoted']) !== []) {
            // The faults have no short words in this language: half of the truth is not a summary.
            return '';
        }

        return implode(' ', array_filter([
            $likes === [] ? '' : __('buyer_texts.short_likes', ['items' => $join($likes)], $locale),
            $complaints === [] ? '' : __($likes === [] ? 'buyer_texts.short_only_complaints' : 'buyer_texts.short_complaints', ['items' => $join($complaints)], $locale),
            $about === [] ? '' : __('buyer_texts.short_disputed', ['items' => implode(', ', $about)], $locale),
        ]));
    }

    /** @return list<array<string, mixed>> */
    private function shown(bool $isLike, string $texts, string $locale): array
    {
        return array_values(array_filter($this->having(BuyerVoiceStatus::Shown), static fn (array $statement): bool => $statement['is_like'] === $isLike && filled($statement[$texts][$locale] ?? null)));
    }

    /**
     * @param  array<string, mixed>  $theme
     * @param  array<string, string>  $texts
     * @return string|null subject of a decision for the whole topic, null when no person has to be asked
     */
    private static function topicOf(array $theme, ReviewSettings $settings, array $texts): ?string
    {
        if ($theme['is_safety']) {
            return 'topic:'.($theme['topic'] ?? 'other');
        }
        $word = ReviewSettings::wordIn($settings->askWords, $texts);

        return $word === null ? null : 'word:'.$word;
    }
}
