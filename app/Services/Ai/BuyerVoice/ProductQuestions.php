<?php

namespace App\Services\Ai\BuyerVoice;

use App\Enums\BuyerVoiceStatus;
use App\Models\BuyerVoiceDecision;
use App\Models\BuyerVoiceQuestions;
use Illuminate\Support\Collection;

/**
 * Questions of buyers for one product with answers put together from its characteristics of this moment. The model has chosen
 * the characteristics and written a sentence with an empty place, the platform puts the value in, so a changed value changes
 * the answer without AI.
 */
final readonly class ProductQuestions
{
    /** @param list<array{key: string, question: array<string, string>, answer: array<string, string>, facts: list<string>, codes: list<string>, missing: string, empty: list<string>, is_safety: bool, topic: string|null, is_own: bool, is_edited: bool, status: BuyerVoiceStatus}> $items */
    private function __construct(public BuyerVoiceQuestions $work, public QuestionSettings $settings, public array $items) {}

    /**
     * @param  array<string, array<string, mixed>>  $facts  of the product, by code
     * @param  Collection<int, BuyerVoiceDecision>  $decisions  of the shop
     * @param  list<string>  $languages
     */
    public static function of(BuyerVoiceQuestions $work, QuestionSettings $settings, array $facts, Collection $decisions, array $languages): self
    {
        $edits = $work->edits ?? [];
        $hidden = $decisions->where('process', QuestionSettings::PROCESS)->where('model_key', '')->where('is_shown', false)->pluck('subject')->all();
        $items = [];
        foreach ($settings->fromReviews ? $work->items ?? [] : [] as $item) {
            $key = self::keyOf($item);
            // Two questions about one characteristic are told apart by their order.
            while (isset($items[$key])) {
                $key .= '#';
            }
            // In the order of the codes, which is the order of the sentence.
            $chosen = array_filter(array_replace(array_fill_keys($item['codes'], null), array_intersect_key($facts, array_flip($item['codes']))));
            $isKnown = $item['codes'] !== [] && count($chosen) === count($item['codes']);
            $empty = $isKnown ? array_keys(array_filter($chosen, static fn (array $fact): bool => $fact['value'] === '')) : [];
            $labels = array_column($chosen, 'label');
            $lacksUnit = $isKnown && $empty === [] && ($item['is_measure'] || array_any($chosen, static fn (array $fact): bool => $fact['lacks_unit']));
            $answer = ! $isKnown || $empty !== [] || $lacksUnit ? [] : self::answer($item, $chosen, $settings->fullSentence, $languages);
            $change = $edits['items'][$key] ?? [];
            $question = array_filter($change['question'] ?? []) + $item['question'];
            $answer = array_filter($change['answer'] ?? []) + $answer;
            $topic = self::topicOf($item, $settings, $question);
            $items[$key] = [
                'key' => $key,
                'question' => $question,
                'answer' => $answer,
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
                'is_edited' => array_filter($change['answer'] ?? []) !== [],
                'status' => match (true) {
                    $change['is_hidden'] ?? false, $topic !== null && in_array($topic, $hidden, true) => BuyerVoiceStatus::Hidden,
                    ReviewSettings::wordIn($settings->skipWords, $question) !== null => BuyerVoiceStatus::Skipped,
                    // The buyer sees and chooses it on the page.
                    array_any($chosen, static fn (array $fact): bool => $fact['is_choice']) => BuyerVoiceStatus::Skipped,
                    $answer === [] => BuyerVoiceStatus::Missing,
                    $topic !== null && ! ($change['is_shown'] ?? false) && array_filter($change['answer'] ?? []) === [] => BuyerVoiceStatus::Asks,
                    default => BuyerVoiceStatus::Shown,
                },
            ];
        }
        foreach ($edits['own'] ?? [] as $own) {
            // Asked in the last analysis: it stands among the others now.
            if (($own['is_asked'] ?? false) && $own['answer'] === []) {
                continue;
            }
            $items[$own['key']] = [
                'key' => $own['key'],
                'question' => $own['question'],
                'answer' => $own['answer'],
                'facts' => [],
                'codes' => [],
                'missing' => $own['answer'] === [] ? __('buyer_voice.own_waits') : '',
                'empty' => [],
                'is_safety' => false,
                'topic' => null,
                'is_own' => true,
                'is_edited' => true,
                'status' => $own['answer'] === [] ? BuyerVoiceStatus::Missing : BuyerVoiceStatus::Shown,
            ];
        }
        $order = array_flip($edits['order'] ?? []);
        uksort($items, static fn (string $a, string $b): int => ($order[$a] ?? PHP_INT_MAX) <=> ($order[$b] ?? PHP_INT_MAX));

        return new self($work, $settings, array_values($items));
    }

    /** The same characteristics mean the same question, in whatever words a new analysis asks it. */
    public static function keyOf(array $item): string
    {
        if ($item['codes'] !== []) {
            $codes = $item['codes'];
            sort($codes);

            return 'fields:'.implode('+', $codes);
        }
        $question = $item['question'];
        ksort($question);

        return 'question:'.substr(hash('sha256', (string) reset($question)), 0, 24);
    }

    /** @return list<array<string, mixed>> */
    public function having(BuyerVoiceStatus $status): array
    {
        return array_values(array_filter($this->items, static fn (array $item): bool => $item['status'] === $status));
    }

    public function needsPerson(): bool
    {
        return $this->having(BuyerVoiceStatus::Asks) !== [];
    }

    public function isReady(): bool
    {
        return $this->having(BuyerVoiceStatus::Shown) !== [];
    }

    /** @param list<string>|null $keys  only these questions, null for all that are ready */
    public function html(string $locale, ?array $keys = null): string
    {
        $items = array_filter($this->having(BuyerVoiceStatus::Shown), static fn (array $item): bool => ($keys === null || in_array($item['key'], $keys, true))
            && filled($item['question'][$locale] ?? null) && filled($item['answer'][$locale] ?? null));

        return implode('', array_map(static fn (array $item): string => '<h3>'.e($item['question'][$locale]).'</h3><p>'.e($item['answer'][$locale]).'</p>', $items));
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
            if ($asSentence && $sentence !== '') {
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
