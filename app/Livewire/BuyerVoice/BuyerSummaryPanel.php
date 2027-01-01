<?php

namespace App\Livewire\BuyerVoice;

use App\Enums\LocalizedProductField;
use App\Services\Ai\BuyerVoice\BuyerVoiceDecisions;
use App\Services\Ai\BuyerVoice\ReviewSummary;
use Illuminate\Contracts\View\View;

/** «Що кажуть покупці»: the summary as a buyer reads it and its statements as chips to change, take away and bring back. */
final class BuyerSummaryPanel extends BuyerVoicePanel
{
    public string $text = '';

    public string $short = '';

    protected static function field(): LocalizedProductField
    {
        return LocalizedProductField::BuyerSummary;
    }

    public function decide(string $key, bool $isShown): void
    {
        $this->product();
        $summary = $this->summary();
        app(BuyerVoiceDecisions::class)->decideStatement(self::workspace(), $summary->insight->model_key, $this->statement($summary, $key), $isShown, $this->user());
        $this->follow(__('buyer_voice.panel.saved'));
    }

    /** Back to the rules of the shop. */
    public function forget(string $key): void
    {
        $this->product();
        $summary = $this->summary();
        app(BuyerVoiceDecisions::class)->forgetStatement(self::workspace(), $summary->insight->model_key, $this->statement($summary, $key));
        $this->follow(__('buyer_voice.panel.saved'));
    }

    /** Back to the prepared words in this language; other languages and the decision to show it stay. */
    public function forgetText(string $key): void
    {
        $this->product();
        $summary = $this->summary();
        $statement = $this->statement($summary, $key);
        app(BuyerVoiceDecisions::class)->decideStatement(
            self::workspace(), $summary->insight->model_key, $statement, true, $this->user(),
            array_map(fn (array $texts): array => array_diff_key($texts, [$this->language => true]), $statement['written']),
        );
        $this->follow(__('buyer_voice.panel.saved'));
    }

    /** Not what the reviews say: it is taken away and counted against the automation. */
    public function reportError(string $key): void
    {
        $this->product();
        $summary = $this->summary();
        $statement = $this->statement($summary, $key);
        app(BuyerVoiceDecisions::class)->reportError($summary, $key);
        app(BuyerVoiceDecisions::class)->decideStatement(self::workspace(), $summary->insight->model_key, $statement, false, $this->user());
        $this->follow(__('buyer_voice.panel.error_counted'));
    }

    public function edit(string $key): void
    {
        $statement = $this->statement($this->summary(), $key);
        $this->text = $statement['texts'][$this->language] ?? '';
        $this->short = $statement['short'][$this->language] ?? '';
        $this->editing = $key;
    }

    public function save(): void
    {
        $this->product();
        $this->validate(['text' => ['required', 'string', 'max:300'], 'short' => ['nullable', 'string', 'max:80']], attributes: ['text' => __('buyer_voice.panel.statement'), 'short' => __('buyer_voice.panel.short_words')]);
        $summary = $this->summary();
        $statement = $this->statement($summary, $this->editing);
        app(BuyerVoiceDecisions::class)->decideStatement(self::workspace(), $summary->insight->model_key, $statement, true, $this->user(), [
            // Only the words of this language belong to the person.
            'texts' => [...$statement['written']['texts'] ?? [], $this->language => trim($this->text)],
            'short' => array_filter([...$statement['written']['short'] ?? [], $this->language => trim($this->short)]),
        ]);
        $this->follow(__('buyer_voice.panel.saved'));
    }

    /** The person has looked at the new analysis. */
    public function forgetLost(): void
    {
        $this->product();
        app(BuyerVoiceDecisions::class)->forgetLost($this->summary());
        $this->changed(__('buyer_voice.panel.saved'));
    }

    public function render(): View
    {
        return view('livewire.buyer-voice.summary-panel', ['report' => $this->report(), 'field' => self::field()]);
    }

    private function summary(): ReviewSummary
    {
        return $this->report()->summary ?? abort(404);
    }

    /** @return array<string, mixed> */
    private function statement(ReviewSummary $summary, string $key): array
    {
        return array_find($summary->statements, static fn (array $statement): bool => $statement['key'] === $key) ?? abort(404);
    }
}
