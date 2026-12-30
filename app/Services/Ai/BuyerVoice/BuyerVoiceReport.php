<?php

namespace App\Services\Ai\BuyerVoice;

use App\Enums\BuyerVoiceState;
use App\Enums\BuyerVoiceStatus;
use App\Enums\LocalizedProductField;
use App\Enums\LocalizedValueOrigin;
use App\Models\BuyerVoiceQuestions;
use App\Models\BuyerVoiceRecord;
use App\Models\Product;
use App\Models\Workspace;
use App\Services\Localization\ContentLocaleResolver;
use Illuminate\Support\Collection;

/** What the card of a product shows about its texts for buyers. Reads only. */
final readonly class BuyerVoiceReport
{
    /**
     * @param  Collection<int, BuyerVoiceRecord>  $reviews
     * @param  list<string>  $languages  the main one first
     * @param  array<string, array<string, string>>  $texts  field => language => HTML in the card
     * @param  array<string, array<string, LocalizedValueOrigin|null>>  $origins
     * @param  list<string>  $similar  titles that were found and refused, because they do not surely name this model
     * @param  int  $others  other cards of the same model: they share the summary
     */
    private function __construct(
        public ?BuyerVoiceQuestions $work,
        public ?ReviewSummary $summary,
        public ?ProductQuestions $questions,
        public Collection $reviews,
        public ?string $foundTitle,
        public array $languages,
        public array $texts,
        public array $origins,
        public array $similar,
        public int $others,
    ) {}

    public static function of(Workspace $workspace, int $productId): self
    {
        $collector = app(BuyerVoiceCollector::class);
        $reader = app(BuyerVoiceReader::class);
        $product = Product::withoutWorkspaceScope()->where('workspace_id', $workspace->id)->findOrFail($productId);
        $work = BuyerVoiceQuestions::withoutWorkspaceScope()->where('workspace_id', $workspace->id)->where('product_id', $productId)->first();
        $key = $work?->model_key;
        $settings = app(ContentLocaleResolver::class)->settings($workspace);
        $texts = [];
        foreach (BuyerVoiceTexts::FIELDS as $field) {
            $texts[$field->value] = array_filter((array) $product->{$field->translationsColumn()}, filled(...));
        }

        return new self(
            $work,
            $key === null ? null : $reader->summary($workspace, $key),
            $reader->question($workspace, $productId),
            $key === null ? collect() : $collector->reviews($workspace, $key),
            $key === null ? null : $collector->lookups($workspace, [$key => true])->firstWhere('state', BuyerVoiceState::Done)?->found_title,
            array_values(array_unique([$settings->primary, ...$settings->enabled])),
            $texts,
            app(BuyerVoiceTexts::class)->origins($product),
            $key === null ? [] : $collector->lookups($workspace, [$key => true])->where('state', BuyerVoiceState::NotFound)->pluck('found_title')->filter()->unique()->values()->all(),
            $key === null ? 0 : BuyerVoiceQuestions::withoutWorkspaceScope()->where('workspace_id', $workspace->id)->where('model_key', $key)->where('product_id', '!=', $productId)->count(),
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
            $this->summary !== null => null,
            $this->work === null => 'not_asked',
            $this->work->failure !== null => null,
            $this->work->model_key === null => 'no_model',
            $this->foundTitle !== null => 'not_analysed',
            $this->similar !== [] => 'similar',
            default => 'not_found',
        };
    }

    /** Why the summary may not be shown to buyers, null when it may. */
    public function obstacle(): ?string
    {
        return $this->summary?->obstacle();
    }

    /** In words of the person who works with the card. */
    public function obstacleText(): ?string
    {
        $settings = $this->summary?->settings;

        return $this->obstacle() === null ? null : __('buyer_voice.obstacle.'.$this->obstacle(), ['reviews' => $settings->minReviews, 'repeats' => $settings->minRepeats, 'shops' => $settings->minShops]);
    }

    public function has(BuyerVoiceStatus $status): int
    {
        return count($this->questions?->having($status) ?? []);
    }

    public function text(LocalizedProductField $field, string $language): string
    {
        return $this->texts[$field->value][$language] ?? '';
    }

    /** What the rules of today would write. */
    public function prepared(LocalizedProductField $field, string $language): string
    {
        return ($field === LocalizedProductField::Faq ? $this->questions?->html($language) : $this->summary?->html($language)) ?? '';
    }

    public function isOfPerson(LocalizedProductField $field, string $language): bool
    {
        $text = $this->text($field, $language);

        return $text === ''
            ? in_array($field->value.'.'.$language, $this->work?->emptied ?? [], true)
            : $this->origins[$field->value][$language] !== LocalizedValueOrigin::AiAccepted;
    }

    /** `person`: written or emptied by a person; `same`: the prepared text is in the card; `other`: a newer one is prepared; `new`: nothing in the card yet; `none`. */
    public function state(LocalizedProductField $field): string
    {
        $isSame = array_all($this->languages, fn (string $language): bool => $this->text($field, $language) === $this->prepared($field, $language));

        return match (true) {
            array_any($this->languages, fn (string $language): bool => $this->isOfPerson($field, $language)) => 'person',
            $this->texts[$field->value] === [] => $this->prepared($field, $this->languages[0]) === '' ? 'none' : 'new',
            $isSame => 'same',
            default => 'other',
        };
    }
}
