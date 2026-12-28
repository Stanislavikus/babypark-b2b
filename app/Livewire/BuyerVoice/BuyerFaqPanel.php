<?php

namespace App\Livewire\BuyerVoice;

use App\Enums\AttributeDataType;
use App\Enums\BuyerVoiceStatus;
use App\Enums\LocalizedProductField;
use App\Filament\Resources\ProductResource\Support\ProductWorkspaceFieldEditor;
use App\Models\FieldDefinition;
use App\Models\ProductTypeFieldPlacement;
use App\Services\Ai\BuyerVoice\BuyerVoiceDecisions;
use App\Services\Ai\BuyerVoice\ProductFacts;
use App\Services\Ai\BuyerVoice\ProductQuestions;
use App\Services\Fields\Exceptions\FieldValueWriterException;
use Illuminate\Contracts\View\View;

/** «Питання та відповіді»: a plain list of questions to read, change, hide and move; what waits for data stands below it. */
final class BuyerFaqPanel extends BuyerVoicePanel
{
    /** The key of a question that does not exist yet. */
    public const ADDED = 'new';

    public string $question = '';

    public string $answer = '';

    /** @var array<string, mixed> code => value typed by the person */
    public array $values = [];

    protected static function field(): LocalizedProductField
    {
        return LocalizedProductField::Faq;
    }

    public function decide(string $key, bool $isShown): void
    {
        $this->change($key, $isShown ? ['is_shown' => true, 'is_hidden' => false] : ['is_hidden' => true, 'is_shown' => false]);
    }

    public function forget(string $key): void
    {
        $this->change($key, ['is_hidden' => false, 'is_shown' => false]);
    }

    public function reportError(string $key): void
    {
        $this->product();
        app(BuyerVoiceDecisions::class)->reportError($this->questions(), $this->item($key)['key']);
        $this->decide($key, false);
    }

    public function edit(string $key): void
    {
        $item = $key === self::ADDED ? null : $this->item($key);
        $this->open = $key;
        $this->question = $item['question'][$this->language] ?? '';
        $this->answer = $item['answer'][$this->language] ?? '';
        $this->editing = $key;
    }

    public function save(): void
    {
        $product = $this->product();
        $isNew = $this->editing === self::ADDED;
        $this->validate(
            ['question' => ['required', 'string', 'max:300'], 'answer' => [$isNew ? 'nullable' : 'required', 'string', 'max:2000']],
            attributes: ['question' => __('buyer_voice.panel.question'), 'answer' => __('buyer_voice.panel.answer')],
        );
        $question = [$this->language => trim($this->question)];
        $answer = array_filter([$this->language => trim($this->answer)]);
        if ($isNew) {
            app(BuyerVoiceDecisions::class)->addQuestion(self::workspace(), $product->id, $question, $answer);
            $this->follow(__('buyer_voice.panel.saved'));

            return;
        }
        $item = $this->item($this->editing);
        // An untouched answer goes on following its characteristic.
        $change = array_filter([
            'question' => $question === [$this->language => $item['question'][$this->language] ?? ''] ? null : [...$item['is_own'] ? $item['question'] : $this->saved($item['key'], 'question'), ...$question],
            'answer' => $answer === [$this->language => $item['answer'][$this->language] ?? ''] ? null : [...$item['is_own'] ? $item['answer'] : $this->saved($item['key'], 'answer'), ...$answer],
        ]);
        if (isset($change['answer'])) {
            // The answer is true for these values; with other ones a person looks at it again.
            $change['values'] = [...$this->saved($item['key'], 'values'), $this->language => $item['values']];
        }
        $change === [] ? $this->stop() : $this->change($item['key'], $change);
    }

    /** The characteristic has changed, the words of the person are still right. */
    public function keepAnswer(string $key, string $language): void
    {
        $item = $this->item($key);
        abort_unless(in_array($language, $item['outdated'], true), 404);
        $this->change($key, ['values' => [...$this->saved($key, 'values'), $language => $item['values']]]);
    }

    /** Back to the answer that follows its characteristic, in one language: words of a person in another one stay. */
    public function followFact(string $key, string $language): void
    {
        abort_unless(isset($this->item($key)['automatic'][$language]), 404);
        $this->change($key, [
            'answer' => array_diff_key($this->saved($key, 'answer'), [$language => true]),
            'values' => array_diff_key($this->saved($key, 'values'), [$language => true]),
        ]);
    }

    /** For good; the cross only hides. */
    public function delete(string $key): void
    {
        $this->product();
        $item = $this->item($key);
        abort_unless($item['is_own'], 404);
        app(BuyerVoiceDecisions::class)->deleteQuestion($this->questions()->work, $item['key']);
        $this->follow(__('buyer_voice.panel.saved'));
    }

    /** @param list<string> $keys  the shown questions in their new order */
    public function reorder(array $keys): void
    {
        $this->product();
        $all = array_column($this->questions()->items, 'key');
        $keys = array_values(array_unique(array_intersect($keys, $all)));
        // The moved ones share the places they had, the others stay where they are.
        $places = array_keys(array_intersect($all, $keys));
        foreach ($places as $number => $place) {
            $all[$place] = $keys[$number];
        }
        app(BuyerVoiceDecisions::class)->orderQuestions($this->questions()->work, $all);
        $this->follow(__('buyer_voice.panel.saved'));
    }

    /** @param int $by  -1 is higher, 1 is lower */
    public function move(string $key, int $by): void
    {
        $this->product();
        $keys = array_column($this->questions()->items, 'key');
        $place = array_search($key, $keys, true);
        abort_if($place === false, 404);
        $shown = array_column($this->questions()->having(BuyerVoiceStatus::Shown), 'key');
        $other = $shown[(array_search($key, $shown, true) ?: 0) + ($by < 0 ? -1 : 1)] ?? null;
        if ($other === null) {
            return;
        }
        [$keys[$place], $keys[array_search($other, $keys, true)]] = [$other, $key];
        app(BuyerVoiceDecisions::class)->orderQuestions($this->questions()->work, $keys);
        $this->follow(__('buyer_voice.panel.saved'));
    }

    /** Writes the value into the characteristics of the product; the answer puts itself together. */
    public function fillFact(string $code): void
    {
        $product = $this->product();
        $placement = $this->placements([$code])[$code] ?? abort(404);
        $this->resetErrorBag('values.'.$code);
        $value = $this->values[$code] ?? null;
        $value = match ($placement->fieldBinding->fieldDefinition->data_type) {
            AttributeDataType::Boolean => match ($value) {
                '1' => true, '0' => false, default => null
            },
            AttributeDataType::Number, AttributeDataType::Decimal => is_string($value) ? str_replace([',', ' '], ['.', ''], trim($value)) : $value,
            default => $value,
        };
        try {
            $isFilled = app(ProductWorkspaceFieldEditor::class)->fillEmpty($product, $placement, $value);
        } catch (FieldValueWriterException) {
            $isFilled = false;
        }
        if (! $isFilled) {
            $this->addError('values.'.$code, __('buyer_voice.panel.wrong_value'));

            return;
        }
        unset($this->values[$code]);
        $this->follow(__('buyer_voice.panel.fact_saved'));
    }

    public function render(): View
    {
        $report = $this->report();
        $codes = array_unique(array_merge(...array_column($report->questions->items ?? [], 'empty') ?: [[]]));

        return view('livewire.buyer-voice.faq-panel', [
            'report' => $report,
            'field' => self::field(),
            'inputs' => array_map(static fn (ProductTypeFieldPlacement $placement): FieldDefinition => $placement->fieldBinding->fieldDefinition, $this->placements($codes)),
        ]);
    }

    /** @param array<string, mixed> $change */
    private function change(string $key, array $change): void
    {
        $this->product();
        $item = $this->item($key);
        app(BuyerVoiceDecisions::class)->changeQuestion($this->questions()->work, $item['key'], $change);
        $this->follow(__('buyer_voice.panel.saved'));
    }

    /** @return array<string, mixed> what people have written before, by language */
    private function saved(string $key, string $what): array
    {
        return $this->questions()->work->edits['items'][$key][$what] ?? [];
    }

    private function questions(): ProductQuestions
    {
        return $this->report()->questions ?? abort(404);
    }

    /** @return array<string, mixed> */
    private function item(string $key): array
    {
        return array_find($this->questions()->items, static fn (array $item): bool => $item['key'] === $key) ?? abort(404);
    }

    /**
     * @param  array<string>  $codes
     * @return array<string, ProductTypeFieldPlacement> by code, only those this product may have
     */
    private function placements(array $codes): array
    {
        if ($codes === []) {
            return [];
        }
        $facts = app(ProductFacts::class)->of(self::workspace(), [$this->productId])[$this->productId] ?? [];
        $ids = array_filter(array_map(static fn (string $code): ?string => $facts[$code]['placement'] ?? null, array_combine($codes, $codes)));
        $placements = ProductTypeFieldPlacement::query()->with('fieldBinding.fieldDefinition')->whereKey($ids)->get()->keyBy('id');

        return array_filter(array_map(static fn (string $id): ?ProductTypeFieldPlacement => $placements->get($id), $ids));
    }
}
