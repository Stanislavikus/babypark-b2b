<?php

namespace App\Services\Ai\BuyerVoice;

use App\Enums\BuyerVoiceSource;
use App\Enums\BuyerVoiceStatus;
use App\Models\BuyerVoiceDecision;
use App\Models\BuyerVoiceQuestions;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Str;

/**
 * Questions of buyers for one product with answers put together from its characteristics of this moment. The model has chosen
 * the characteristics and written a sentence with an empty place, the platform puts the value in, so a changed value changes
 * the answer without AI.
 */
final readonly class ProductQuestions
{
    /** @param list<array{key: string, question: array<string, string>, answer: array<string, string>, automatic: array<string, string>, written: list<string>, outdated: list<string>, shown: list<string>, resembles: array<string, string>|null, wording: string, values: array<string, string>, source: BuyerVoiceSource|null, mentions: int, is_doubted: bool, facts: list<string>, codes: list<string>, missing: string, empty: list<string>, is_safety: bool, topic: string|null, is_own: bool, is_edited: bool, is_decided: bool, status: BuyerVoiceStatus}> $items */
    private function __construct(public BuyerVoiceQuestions $work, public QuestionSettings $settings, public array $items) {}

    /**
     * @param  array<string, array<string, mixed>>  $facts  of the product, by code
     * @param  Collection<int, BuyerVoiceDecision>  $decisions  of the shop
     * @param  list<string>  $languages
     */
    public static function of(BuyerVoiceQuestions $work, QuestionSettings $settings, array $facts, Collection $decisions, array $languages, ?ReviewSummary $reviews = null): self
    {
        $edits = $work->edits ?? [];
        $hidden = $decisions->where('process', QuestionSettings::PROCESS)->where('model_key', '')->where('is_shown', false)->pluck('subject')->all();
        $items = [];
        foreach ($settings->fromReviews ? $work->items ?? [] : [] as $item) {
            $key = $item['id'];
            // In the order of the codes, which is the order of the sentence.
            $chosen = array_filter(array_replace(array_fill_keys($item['codes'], null), array_intersect_key($facts, array_flip($item['codes']))));
            $isKnown = $item['codes'] !== [] && count($chosen) === count($item['codes']);
            $empty = $isKnown ? array_keys(array_filter($chosen, static fn (array $fact): bool => $fact['value'] === '')) : [];
            $labels = array_column($chosen, 'label');
            $source = BuyerVoiceSource::tryFrom($item['source'] ?? '') ?? BuyerVoiceSource::Fact;
            $said = $source === BuyerVoiceSource::Experience ? self::said($item['statements'] ?? [], $reviews) : [];
            // The name of the characteristic is read by code: a model sometimes overlooks the unit in it.
            $lacksUnit = $isKnown && $empty === [] && (array_any($chosen, static fn (array $fact): bool => $fact['lacks_unit'])
                || ($item['is_measure'] && ! array_all($chosen, static fn (array $fact): bool => $fact['unit'] !== '')));
            $answer = match (true) {
                $source === BuyerVoiceSource::Experience => self::experience($said, $reviews, $languages),
                ! $isKnown, $empty !== [], $lacksUnit => [],
                default => self::answer($item, self::readable($chosen, $item['names'] ?? []), $settings->fullSentence, $languages),
            };
            $change = $edits['items'][$key] ?? [];
            $automatic = $answer;
            // Every language is written, confirmed and given back on its own.
            $written = array_filter($change['answer'] ?? []);
            $values = self::valuesOf($item['codes'], $facts);
            // Written for other values: buyers would read something that is not true any more.
            $outdated = array_keys(array_filter($written, static fn (string $text, string $language): bool => isset($change['values'][$language])
                && array_filter($change['values'][$language], filled(...)) != array_filter($values, filled(...)), ARRAY_FILTER_USE_BOTH));
            $question = array_filter($change['question'] ?? []) + $item['question'];
            $answer = $written + $answer;
            $topic = self::topicOf($item, $settings, $question);
            // Perhaps a question a person has hidden, in words the model has not recognised.
            $like = $item['resembles'] ?? null;
            $resembles = match (true) {
                $like === null => null,
                $edits['items'][$like]['is_hidden'] ?? false => array_find($work->items ?? [], static fn (array $other): bool => $other['id'] === $like)['question'] ?? null,
                default => array_find($edits['own'] ?? [], static fn (array $own): bool => $own['key'] === $like && ($own['is_hidden'] ?? false))['question'] ?? null,
            };
            $asks = ($topic !== null || $resembles !== null) && ! ($change['is_shown'] ?? false) ? array_keys(array_diff_key($automatic, $written)) : [];
            $status = match (true) {
                $change['is_hidden'] ?? false, $topic !== null && ! ($change['is_shown'] ?? false) && in_array($topic, $hidden, true) => BuyerVoiceStatus::Hidden,
                ReviewSettings::wordIn($settings->skipWords, $question) !== null => BuyerVoiceStatus::Skipped,
                // The buyer sees and chooses it on the page.
                array_any($chosen, static fn (array $fact): bool => $fact['is_choice']) => BuyerVoiceStatus::Skipped,
                $answer === [] => BuyerVoiceStatus::Missing,
                $outdated !== [] => BuyerVoiceStatus::Outdated,
                $asks !== [] => BuyerVoiceStatus::Asks,
                default => BuyerVoiceStatus::Shown,
            };
            $items[$key] = [
                'key' => $key,
                'question' => $question,
                'answer' => $answer,
                'automatic' => $automatic,
                'written' => array_keys($written),
                'outdated' => $outdated,
                'shown' => in_array($status, [BuyerVoiceStatus::Shown, BuyerVoiceStatus::Asks, BuyerVoiceStatus::Outdated], true)
                    ? array_values(array_diff(array_keys($answer), $outdated, $asks)) : [],
                'resembles' => $resembles,
                'wording' => self::wordingOf($item),
                'values' => $values,
                'source' => $source,
                'mentions' => max([0, ...array_column($said, 'voices')]),
                // The number of mentions is not what stands in the way.
                'is_doubted' => $said !== [] && ! $reviews->isTrusted(),
                'facts' => $labels,
                'codes' => $item['codes'],
                'missing' => match (true) {
                    $answer !== [] => '',
                    $empty !== [] => implode(', ', array_map(static fn (string $code): string => $facts[$code]['label'], $empty)),
                    $lacksUnit => __('buyer_voice.no_unit', ['field' => implode(', ', $labels)]),
                    $isKnown => __('buyer_voice.no_translation', ['field' => implode(', ', $labels)]),
                    default => $item['missing'],
                },
                'empty' => $empty,
                'is_safety' => $item['is_safety'],
                'topic' => $topic,
                'is_own' => false,
                'is_edited' => $written !== [],
                'is_decided' => ($change['is_hidden'] ?? false) || ($change['is_shown'] ?? false),
                'status' => $status,
            ];
        }
        foreach ($edits['own'] ?? [] as $own) {
            $isAnswered = $own['answer'] !== [];
            // The analysis has taken it up: it stands among the others now. One that was left out stays here.
            if (! $isAnswered && isset($items[$own['asked_as'] ?? '']) && $items[$own['asked_as']]['status'] !== BuyerVoiceStatus::Skipped) {
                continue;
            }
            $isHidden = $own['is_hidden'] ?? false;
            $items[$own['key']] = [
                'key' => $own['key'],
                'question' => $own['question'],
                'answer' => $own['answer'],
                'automatic' => [],
                'written' => array_keys($own['answer']),
                'outdated' => [],
                'shown' => $isHidden ? [] : array_keys($own['answer']),
                'resembles' => null,
                'wording' => '',
                'values' => [],
                'source' => null,
                'mentions' => 0,
                'is_doubted' => false,
                'facts' => [],
                'codes' => [],
                'missing' => $isAnswered ? '' : __('buyer_voice.own_waits'),
                'empty' => [],
                'is_safety' => false,
                'topic' => null,
                'is_own' => true,
                'is_edited' => true,
                'is_decided' => true,
                'status' => match (true) {
                    $isHidden => BuyerVoiceStatus::Hidden,
                    $isAnswered => BuyerVoiceStatus::Shown,
                    default => BuyerVoiceStatus::Missing,
                },
            ];
        }
        $order = array_flip($edits['order'] ?? []);
        uksort($items, static fn (string $a, string $b): int => ($order[$a] ?? PHP_INT_MAX) <=> ($order[$b] ?? PHP_INT_MAX));

        return new self($work, $settings, array_values($items));
    }

    /**
     * The words a check of a person was made for. MySQL returns the languages in another order.
     *
     * @param  array<string, mixed>  $item
     */
    private static function wordingOf(array $item): string
    {
        $texts = [$item['question'], $item['sentence'] ?? [], $item['negative'] ?? []];
        array_walk($texts, static fn (array &$text): bool => ksort($text));

        return hash('sha256', json_encode([...$texts, ...$item['statements'] ?? []], JSON_THROW_ON_ERROR));
    }

    /** @return list<string> keys of the questions buyers may read in at least one language */
    public function publishable(): array
    {
        return array_column(array_filter($this->items, static fn (array $item): bool => $item['shown'] !== []), 'key');
    }

    /**
     * The values an answer stands on.
     *
     * @param  list<string>  $codes
     * @param  array<string, array<string, mixed>>  $facts
     * @return array<string, string>
     */
    private static function valuesOf(array $codes, array $facts): array
    {
        return array_combine($codes, array_map(static fn (string $code): string => $facts[$code]['value'] ?? '', $codes));
    }

    /** @return list<array<string, mixed>> */
    public function having(BuyerVoiceStatus $status): array
    {
        return array_values(array_filter($this->items, static fn (array $item): bool => $item['status'] === $status));
    }

    public function needsPerson(): bool
    {
        return $this->having(BuyerVoiceStatus::Asks) !== [] || $this->having(BuyerVoiceStatus::Outdated) !== [];
    }

    public function isReady(): bool
    {
        return $this->having(BuyerVoiceStatus::Shown) !== [];
    }

    /** @param list<string>|null $keys  only these questions, null for all that are ready */
    public function html(string $locale, ?array $keys = null): string
    {
        $items = array_filter($this->items, static fn (array $item): bool => in_array($locale, $item['shown'], true) && ($keys === null || in_array($item['key'], $keys, true))
            && filled($item['question'][$locale] ?? null) && filled($item['answer'][$locale] ?? null));

        return implode('', array_map(static fn (array $item): string => '<h3>'.e($item['question'][$locale]).'</h3><p>'.e($item['answer'][$locale]).'</p>', $items));
    }

    /** Why there is no answer, in words of the person who works with the card. */
    public function reason(array $item): string
    {
        return match (true) {
            $item['is_own'] => $item['missing'],
            $item['is_doubted'] => __('buyer_voice.needs_other_reviews'),
            $item['source'] === BuyerVoiceSource::Experience => __('buyer_voice.needs_reviews', ['count' => $item['mentions']]),
            $item['source'] === BuyerVoiceSource::Maker && $item['missing'] !== '' => __('buyer_voice.needs_maker', ['field' => $item['missing']]),
            $item['missing'] === '' => __('buyer_voice.needs_person'),
            default => __('buyer_voice.panel.no_field', ['field' => $item['missing']]),
        };
    }

    /**
     * @param  list<string>  $keys
     * @return list<array<string, mixed>> statements of buyers about the question, the most repeated first
     */
    private static function said(array $keys, ?ReviewSummary $reviews): array
    {
        return array_values(array_filter($reviews->statements ?? [], static fn (array $statement): bool => in_array($statement['key'], $keys, true)));
    }

    /**
     * What buyers say about it, by the same rules as the summary. A complaint that is not shown leaves no answer at all: praise
     * alone would mislead.
     *
     * @param  list<array<string, mixed>>  $said
     * @param  list<string>  $languages
     * @return array<string, string>
     */
    private static function experience(array $said, ?ReviewSummary $reviews, array $languages): array
    {
        $shown = array_filter($said, static fn (array $statement): bool => $statement['status'] === BuyerVoiceStatus::Shown);
        if ($shown === [] || ! $reviews->isTrusted() || array_any($said, static fn (array $statement): bool => ! $statement['is_like']
            && $statement['status'] !== BuyerVoiceStatus::Shown && $statement['voices'] >= ReviewSettings::LEAST['min_repeats'])) {
            return [];
        }
        $answer = [];
        foreach ($languages as $language) {
            if (Lang::hasForLocale('buyer_texts.experience', $language) && array_all($shown, static fn (array $statement): bool => filled($statement['texts'][$language] ?? null))) {
                $answer[$language] = __('buyer_texts.experience', ['items' => implode('; ', array_map(static fn (array $statement): string => rtrim(self::inside($statement['texts'][$language]), '. ')
                    .$reviews->mentions($statement, $language), $shown))], $language);
            }
        }

        return $answer;
    }

    /** A sentence after a colon. A foreign name and an abbreviation keep their capital letters. */
    private static function inside(string $text): string
    {
        return preg_match('/^(?:\p{Latin}|\p{Lu}{2})/u', $text) === 1 ? $text : Str::lcfirst($text);
    }

    /**
     * Leaves out values that were never translated: «Air-Filled» in a Ukrainian text. A name such as «Bluetooth» stays when it
     * was recognised as one; a value that has changed since is looked at as a new one.
     *
     * @param  array<string, array<string, mixed>>  $facts
     * @param  array<string, string>  $names  code => value
     * @return array<string, array<string, mixed>>
     */
    private static function readable(array $facts, array $names): array
    {
        foreach ($facts as $code => $fact) {
            if (! $fact['is_yes_no'] && ($names[$code] ?? null) !== $fact['value']) {
                $facts[$code]['texts'] = array_filter($fact['texts'], static fn (string $text, string $language): bool => ContentScript::fits($text, $language), ARRAY_FILTER_USE_BOTH);
            }
        }

        return $facts;
    }

    /**
     * @param  array<string, mixed>  $item
     * @param  array<string, array<string, mixed>>  $facts  filled ones
     * @param  list<string>  $languages
     * @return array<string, string> only the languages the shop has filled
     */
    private static function answer(array $item, array $facts, bool $asSentence, array $languages): array
    {
        $answer = [];
        foreach ($languages as $language) {
            $values = array_filter(array_map(static fn (array $fact): ?string => $fact['texts'][$language] ?? null, $facts), static fn (?string $text): bool => $text !== null);
            if (count($values) !== count($facts)) {
                continue;
            }
            $first = reset($facts);
            $sentence = $first['is_yes_no'] && ! $first['is_yes'] ? $item['negative'][$language] ?? '' : $item['sentence'][$language] ?? '';
            // The unit stands in the name of the characteristic only, and the sentence has left it out.
            $hasUnits = array_all($facts, static fn (array $fact, string $code): bool => $fact['unit'] === '' || ! is_numeric($fact['value'])
                // A whole word of the language may have another ending: «ab 6 Monaten».
                || preg_match('/\{'.preg_quote($code, '/').'\}\s*(?:'.$fact['unit'].')(?:(?!\p{L})|(?<=\p{L}{4})\p{L}{1,2}(?!\p{L}))/iu', $sentence) === 1);
            if ($asSentence && $sentence !== '' && $hasUnits) {
                $answer[$language] = strtr($sentence, array_combine(array_map(static fn (string $code): string => '{'.$code.'}', array_keys($values)), $values));
            } elseif (array_all($facts, static fn (array $fact): bool => isset($fact['labels'][$language]))) {
                $answer[$language] = implode('. ', array_map(static fn (array $fact): string => $fact['labels'][$language].': '.$fact['texts'][$language], $facts)).'.';
            }
        }

        return $answer;
    }

    /**
     * @param  array<string, mixed>  $item
     * @param  array<string, string>  $question
     */
    private static function topicOf(array $item, QuestionSettings $settings, array $question): ?string
    {
        if ($item['is_safety']) {
            return 'topic:'.($item['topic'] ?? 'other');
        }
        $word = ReviewSettings::wordIn($settings->askWords, $question);

        return $word === null ? null : 'word:'.$word;
    }
}
