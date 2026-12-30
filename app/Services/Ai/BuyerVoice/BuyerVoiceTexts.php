<?php

namespace App\Services\Ai\BuyerVoice;

use App\Enums\BuyerVoiceState;
use App\Enums\LocalizedProductField;
use App\Enums\LocalizedValueOrigin;
use App\Models\BuyerVoiceLookup;
use App\Models\BuyerVoiceQuestions;
use App\Models\Product;
use App\Models\ProductLocalizedValueProvenance;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Ai\Texts\TextRules;
use App\Services\Localization\ContentLocaleResolver;
use App\Services\Localization\ProductLocalizedValueWriter;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * The two fields of a product for buyers: what others say about the model, and questions with answers. The platform puts
 * them together from the analysis and the characteristics and writes the markup. A text a person has written, corrected or emptied is never touched.
 */
final class BuyerVoiceTexts
{
    /** @var list<LocalizedProductField> */
    public const FIELDS = [LocalizedProductField::BuyerSummary, LocalizedProductField::Faq];

    public function __construct(
        private readonly ContentLocaleResolver $locales,
        private readonly ProductLocalizedValueWriter $writer,
        private readonly BuyerVoiceReader $reader,
        private readonly SavedReviews $saved,
    ) {}

    /**
     * Brings the fields of one product in line with the reviews, the characteristics, the rules and the decisions of today.
     *
     * With the automation everything ready is written. Without it only a text a person has accepted before follows the card: an
     * answer gets the new value of its characteristic, and what may not be shown any more is taken away.
     *
     * @return int number of changed texts
     */
    public function fill(Workspace $workspace, int $productId): int
    {
        $product = Product::withoutWorkspaceScope()->where('workspace_id', $workspace->id)->find($productId);
        if ($product === null) {
            return 0;
        }
        // Switched off for the shop, a brand, a category or this product: like without the automation, a person still may accept the text.
        $rules = app(TextRules::class)->for($workspace, [$product])[$product->id];

        return $this->write($workspace, $productId, static fn (LocalizedProductField $field): string => $rules[$field->value]->isOn && BuyerVoiceTrial::isAutomatic($workspace, self::processOf($field)) ? 'all' : 'accepted');
    }

    /**
     * A person puts the prepared text into the card. The summary belongs to the model, so every product of it gets the same one.
     *
     * @param  bool  $replaces  also a text the person has written or emptied before
     * @return int number of changed texts
     */
    public function accept(Workspace $workspace, int $productId, LocalizedProductField $field, User $actor, bool $replaces = false): int
    {
        // The card may have been changed since: reviews of its former model are not for it.
        $this->saved->follow($workspace, [$productId]);
        $work = $this->work($workspace, $productId);
        if ($work === null) {
            return 0;
        }
        $products = $field === LocalizedProductField::Faq || $work->model_key === null ? [$productId] : BuyerVoiceQuestions::withoutWorkspaceScope()
            ->where('workspace_id', $workspace->id)->where('model_key', $work->model_key)->pluck('product_id')->map(intval(...))->all();

        return array_sum(array_map(fn (int $id): int => $this->write($workspace, $id, static fn (LocalizedProductField $other): ?string => $other === $field ? 'all' : null, $actor, $replaces && $id === $productId), $products));
    }

    /**
     * Cards that change when the ready texts of the chosen products are put into them. The summary belongs to the model, so other
     * colours of it get it too; questions belong to one product.
     *
     * @param  list<int>  $productIds
     * @return array<int, list<LocalizedProductField>> fields by product, only where something really changes
     */
    public function preview(Workspace $workspace, array $productIds, User $actor): array
    {
        $this->saved->follow($workspace, $productIds);
        $changes = [];
        foreach ($this->targets($workspace, $productIds) as $id => $fields) {
            $product = Product::withoutWorkspaceScope()->where('workspace_id', $workspace->id)->find($id);
            $work = $product === null ? null : $this->work($workspace, $id);
            $found = $work === null ? [] : $this->changes($workspace, $product, $work, static fn (LocalizedProductField $field): ?string => in_array($field, $fields, true) ? 'all' : null, $actor);
            if ($found !== []) {
                $changes[$id] = array_values(array_filter($fields, static fn (LocalizedProductField $field): bool => in_array($field, array_column($found, 0), true)));
            }
        }

        return $changes;
    }

    /**
     * Puts the ready texts into exactly these cards.
     *
     * @param  array<int, list<LocalizedProductField>>  $cards  what `preview` has shown to the person
     * @return int number of changed cards
     */
    public function acceptMany(Workspace $workspace, array $cards, User $actor): int
    {
        $changed = 0;
        foreach ($cards as $id => $fields) {
            $changed += (int) ($this->write($workspace, $id, static fn (LocalizedProductField $field): ?string => in_array($field, $fields, true) ? 'all' : null, $actor) > 0);
        }

        return $changed;
    }

    /**
     * @param  list<int>  $productIds
     * @return array<int, list<LocalizedProductField>>
     */
    private function targets(Workspace $workspace, array $productIds): array
    {
        $rows = BuyerVoiceQuestions::withoutWorkspaceScope()->where('workspace_id', $workspace->id);
        $chosen = (clone $rows)->whereIn('product_id', $productIds)->pluck('model_key', 'product_id');
        $targets = $chosen->map(static fn (): array => self::FIELDS)->all();
        foreach ($rows->whereIn('model_key', $chosen->filter()->unique()->all())->pluck('product_id') as $id) {
            $targets[(int) $id] ??= [LocalizedProductField::BuyerSummary];
        }

        return $targets;
    }

    /**
     * Products whose characteristics or rules have changed.
     *
     * @return int number of products looked through
     */
    public function refresh(Workspace $workspace, int $limit): int
    {
        $products = BuyerVoiceQuestions::withoutWorkspaceScope()->where('workspace_id', $workspace->id)->where('is_stale', true)
            ->orderBy('updated_at')->limit($limit)->pluck('product_id');
        $this->saved->follow($workspace, $products->map(intval(...))->all());
        foreach ($products as $productId) {
            // Taken before reading: a change made in the meantime marks the product again.
            BuyerVoiceQuestions::withoutWorkspaceScope()->where('workspace_id', $workspace->id)->where('product_id', $productId)->update(['is_stale' => false]);
            $this->fill($workspace, (int) $productId);
        }

        return $products->count();
    }

    public static function processOf(LocalizedProductField $field): string
    {
        return $field === LocalizedProductField::Faq ? QuestionSettings::PROCESS : ReviewSettings::PROCESS;
    }

    /** @param Closure(LocalizedProductField): (string|null) $scope  `all` that is ready, only what was `accepted`, or null to leave the field alone */
    private function write(Workspace $workspace, int $productId, Closure $scope, ?User $actor = null, bool $replaces = false): int
    {
        return DB::transaction(function () use ($workspace, $productId, $scope, $actor, $replaces): int {
            $product = Product::withoutWorkspaceScope()->where('workspace_id', $workspace->id)->whereKey($productId)->lockForUpdate()->first();
            // Read after the lock: a person may have emptied a text while the analysis was running.
            $work = $product === null ? null : $this->work($workspace, $productId);
            if ($work === null) {
                return 0;
            }
            // Whoever has put the text into the card stands behind its later renewals.
            $work->started_by ??= $actor?->id;
            $changes = $this->changes($workspace, $product, $work, $scope, $actor, $replaces);
            if ($scope(LocalizedProductField::Faq) === 'all' && ($questions = $this->reader->question($workspace, $productId)) !== null) {
                $work->edits = [...$work->edits ?? [], 'accepted' => $questions->publishable()];
            }
            foreach ($changes as [$field, $locale, $text, $author]) {
                $this->writer->set($product, $field, $locale, $text, LocalizedValueOrigin::AiAccepted, actorId: $author?->id);
                $work->emptied = array_values(array_diff($work->emptied ?? [], [$field->value.'.'.$locale])) ?: null;
            }

            $work->save();

            return count($changes);
        });
    }

    /**
     * Texts that differ from those in the card and may be written. Saves nothing.
     *
     * @param  Closure(LocalizedProductField): (string|null)  $scope
     * @return list<array{LocalizedProductField, string, string, User|null}> field, language, text and who stands behind it
     */
    private function changes(Workspace $workspace, Product $product, BuyerVoiceQuestions $work, Closure $scope, ?User $actor = null, bool $replaces = false): array
    {
        $origins = $this->origins($product);
        $changes = [];
        foreach (self::FIELDS as $field) {
            $scopeOfField = $scope($field);
            foreach (($scopeOfField === null ? null : $this->texts($workspace, $work, $field, $scopeOfField === 'all')) ?? [] as $locale => $text) {
                $now = $product->{$field->translationsColumn()}[$locale] ?? '';
                $isOfPerson = in_array($field->value.'.'.$locale, $work->emptied ?? [], true) || ($now !== '' && $origins[$field->value][$locale] !== LocalizedValueOrigin::AiAccepted);
                if ($text === $now || ($now === '' && $scopeOfField !== 'all') || ($isOfPerson && ! ($replaces && $text !== ''))) {
                    continue;
                }
                $author = $actor ?? $work->starter;
                if ($author !== null || $text === '') {
                    $changes[] = [$field, $locale, $text, $author];
                }
            }
        }

        return $changes;
    }

    /** @return array<string, string>|null text by language, null when the field has to stay as it is */
    private function texts(Workspace $workspace, BuyerVoiceQuestions $work, LocalizedProductField $field, bool $isAll): ?array
    {
        $locales = $this->locales->enabled($workspace);
        if ($field === LocalizedProductField::Faq) {
            $questions = $this->reader->question($workspace, (int) $work->product_id);
            if ($questions === null) {
                return null;
            }

            return array_combine($locales, array_map(static fn (string $locale): string => $questions->html($locale, $isAll ? null : $work->edits['accepted'] ?? []), $locales));
        }
        $summary = $work->model_key === null ? null : $this->reader->summary($workspace, $work->model_key);
        if ($summary === null && ! BuyerVoiceLookup::withoutWorkspaceScope()->where('workspace_id', $workspace->id)->where('model_key', (string) $work->model_key)->where('state', BuyerVoiceState::Done)->exists()) {
            // The reviews belong to another model now, and our text made of them goes with them.
            return array_fill_keys($locales, '');
        }
        // Without a decision about what a person has changed before, the text of the last time stays.
        if ($summary === null || $summary->lost !== [] || (! $isAll && $summary->isReady())) {
            return null;
        }

        return array_combine($locales, array_map($summary->html(...), $locales));
    }

    private function work(Workspace $workspace, int $productId): ?BuyerVoiceQuestions
    {
        return BuyerVoiceQuestions::withoutWorkspaceScope()->where('workspace_id', $workspace->id)->where('product_id', $productId)->first();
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

    /** An editor without words still sends its empty paragraph. */
    private static function orEmpty(?string $html): string
    {
        return trim(html_entity_decode(strip_tags((string) $html)), " \n\r\t\u{A0}") === '' ? '' : (string) $html;
    }
}
