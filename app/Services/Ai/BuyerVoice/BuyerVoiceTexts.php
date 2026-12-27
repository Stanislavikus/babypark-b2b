<?php

namespace App\Services\Ai\BuyerVoice;

use App\Enums\LocalizedProductField;
use App\Enums\LocalizedValueOrigin;
use App\Models\BuyerVoiceInsight;
use App\Models\BuyerVoiceQuestions;
use App\Models\Product;
use App\Models\ProductLocalizedValueProvenance;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Localization\ContentLocaleResolver;
use App\Services\Localization\ProductLocalizedValueWriter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Lang;

/**
 * The two fields of a product for buyers: what others say about the model, and questions with answers. The analysis fills
 * them, the platform writes the markup. A text a person has written, corrected or emptied is never touched.
 */
final class BuyerVoiceTexts
{
    /** @var list<LocalizedProductField> */
    public const FIELDS = [LocalizedProductField::BuyerSummary, LocalizedProductField::Faq];

    public function __construct(
        private readonly ContentLocaleResolver $locales,
        private readonly ProductLocalizedValueWriter $writer,
    ) {}

    /**
     * Brings the fields in line with the analysis. A text of an earlier analysis that is not fit any more is taken away.
     *
     * @param  User  $actor  who asked for the reviews and so for the texts
     * @return int number of changed texts
     */
    public function fill(Workspace $workspace, int $productId, BuyerVoiceInsight $insight, BuyerVoiceQuestions $questions, User $actor): int
    {
        return DB::transaction(function () use ($workspace, $productId, $insight, $questions, $actor): int {
            $product = Product::withoutWorkspaceScope()->where('workspace_id', $workspace->id)->whereKey($productId)->lockForUpdate()->first();
            // Read after the lock: a person may have emptied a text while the analysis was running.
            $questions->refresh();
            $changed = 0;
            foreach ($product === null ? [] : $this->locales->enabled($workspace) as $locale) {
                foreach (self::FIELDS as $field) {
                    $text = $field === LocalizedProductField::Faq ? self::faq($questions, $locale) : self::summary($insight, $locale);
                    $now = $product->{$field->translationsColumn()}[$locale] ?? '';
                    if ($text === $now || in_array($field->value.'.'.$locale, $questions->emptied ?? [], true) || ($now !== '' && $this->origins($product)[$field->value][$locale] !== LocalizedValueOrigin::AiAccepted)) {
                        continue;
                    }
                    $this->writer->set($product, $field, $locale, $text, LocalizedValueOrigin::AiAccepted, actorId: $actor->id);
                    $changed++;
                }
            }

            return $changed;
        });
    }

    /**
     * Saves what a person has changed. An untouched text stays marked as written by AI, so the next analysis renews it.
     *
     * @param  array<string, array<string, string|null>>  $before  field => language => text the person saw
     * @param  array<string, array<string, string|null>>  $after
     */
    public function edit(Product $product, array $before, array $after, User $actor): void
    {
        DB::transaction(function () use ($product, $before, $after, $actor): void {
            // The product first, as in fill(): an analysis must not write between the text and its mark.
            Product::withoutWorkspaceScope()->whereKey($product->getKey())->lockForUpdate()->first();
            $questions = BuyerVoiceQuestions::withoutWorkspaceScope()->where('workspace_id', $product->workspace_id)->where('product_id', $product->getKey())->first();
            $emptied = $questions->emptied ?? [];
            foreach (self::FIELDS as $field) {
                foreach ($this->locales->enabled((string) $product->workspace_id) as $locale) {
                    $text = self::orEmpty($after[$field->value][$locale] ?? null);
                    if ($text === self::orEmpty($before[$field->value][$locale] ?? null)) {
                        continue;
                    }
                    $this->writer->set($product, $field, $locale, $text, LocalizedValueOrigin::Manual, actorId: $actor->id);
                    $key = $field->value.'.'.$locale;
                    $emptied = $text === '' ? [...$emptied, $key] : array_diff($emptied, [$key]);
                }
            }
            $questions?->update(['emptied' => array_values(array_unique($emptied))]);
        });
    }

    /** @return array<string, array<string, LocalizedValueOrigin|null>> field => language => who wrote the text */
    public function origins(Product $product): array
    {
        $origins = array_fill_keys(
            array_column(self::FIELDS, 'value'),
            array_fill_keys($this->locales->enabled((string) $product->workspace_id), null),
        );
        $rows = ProductLocalizedValueProvenance::withoutWorkspaceScope()
            ->where('workspace_id', $product->workspace_id)->where('product_id', $product->getKey())->whereIn('field', self::FIELDS)->get();
        foreach ($rows as $row) {
            $origins[$row->field->value][$row->locale] = $row->origin;
        }

        return $origins;
    }

    /** Only what buyers may see without a person: repeated and not about health or safety. */
    private static function summary(BuyerVoiceInsight $insight, string $locale): string
    {
        // Headings in another language would spoil the page, so a language without them gets no text.
        if (! $insight->isFitForBuyers() || ! Lang::hasForLocale('buyer_texts.note', $locale)) {
            return '';
        }
        $html = '';
        foreach (['likes' => true, 'complaints' => false] as $heading => $isLike) {
            $themes = array_filter($insight->repeatedThemes(), static fn (array $theme): bool => $theme['is_like'] === $isLike && filled($theme['texts'][$locale] ?? null));
            if ($themes !== []) {
                $html .= '<h3>'.e(__('buyer_texts.'.$heading, [], $locale)).'</h3><ul>'
                    .implode('', array_map(static fn (array $theme): string => '<li><p>'.e($theme['texts'][$locale]).'</p></li>', $themes)).'</ul>';
            }
        }

        return $html === '' ? '' : $html.'<p><em>'.e(__('buyer_texts.note', ['count' => $insight->reviews], $locale)).'</em></p>';
    }

    /** An answer about safety is written into the field by a person. */
    private static function faq(BuyerVoiceQuestions $questions, string $locale): string
    {
        $items = array_filter($questions->answered(), static fn (array $item): bool => ! $item['is_safety']
            && filled($item['question'][$locale] ?? null) && filled($item['answer'][$locale] ?? null));

        return implode('', array_map(static fn (array $item): string => '<h3>'.e($item['question'][$locale]).'</h3><p>'.e($item['answer'][$locale]).'</p>', $items));
    }

    /** An editor without words still sends its empty paragraph. */
    private static function orEmpty(?string $html): string
    {
        return trim(html_entity_decode(strip_tags((string) $html)), " \n\r\t\u{A0}") === '' ? '' : (string) $html;
    }
}
