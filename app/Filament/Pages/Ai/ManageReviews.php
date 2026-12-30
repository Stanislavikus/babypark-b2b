<?php

namespace App\Filament\Pages\Ai;

use App\Enums\BuyerVoiceStatus;
use App\Models\BuyerVoiceQuestions;
use App\Services\Ai\BuyerVoice\BuyerVoiceReader;
use App\Services\Ai\BuyerVoice\BuyerVoiceTrial;
use App\Services\Ai\BuyerVoice\ReviewSettings;
use App\Services\Ai\BuyerVoice\ReviewSummary;
use App\Services\Localization\ContentLocaleResolver;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ViewField;

/** Rules of the summary of reviews: what is collected, what is enough to be shown, how it looks and who decides. */
class ManageReviews extends BuyerVoicePage
{
    protected static ?string $slug = 'ai/reviews';

    protected string $view = 'filament.pages.ai.manage-reviews';

    protected static function settingsClass(): string
    {
        return ReviewSettings::class;
    }

    protected function groups(): array
    {
        return ReviewSettings::GROUPS;
    }

    protected function texts(): string
    {
        return 'ai.reviews';
    }

    protected function always(): array
    {
        return ['show' => ['faults_beside', 'signature'], 'decide' => ['keeps_person']];
    }

    protected function soon(): array
    {
        return ['collect' => ['own_reviews']];
    }

    /** @param list<string> $blocks */
    public function setBlocks(array $blocks): void
    {
        $this->data['blocks'] = ReviewSettings::normalize(['blocks' => $blocks])['blocks'];
    }

    protected function component(string $key): Field
    {
        return match ($key) {
            'min_reviews', 'min_shops', 'min_repeats' => TextInput::make($key)->integer()->minValue(ReviewSettings::LEAST[$key])->maxValue(1_000)->required(),
            'blocks' => ViewField::make($key)->view('filament.pages.ai.partials.review-blocks'),
            default => parent::component($key),
        };
    }

    protected function display(string $key, mixed $value): string
    {
        return $key === 'blocks' ? implode(', ', array_map(static fn (string $block): string => __('ai.reviews.block.'.$block), $value)) : parent::display($key, $value);
    }

    /** @return array<string, ReviewSummary> by key of the model */
    protected function results(string $version): array
    {
        $settings = ReviewSettings::from($version === 'active' ? $this->active() : $this->edited());

        // Other settings of the screen are another result.
        return $this->once('results.'.md5(serialize($settings)), static fn (): array => app(BuyerVoiceReader::class)->summaries(self::workspace(), $settings));
    }

    protected function trial(): BuyerVoiceTrial
    {
        $settings = ReviewSettings::inForce(self::workspace());

        return $this->once('trial', static fn (): BuyerVoiceTrial => BuyerVoiceTrial::ofReviews($settings, app(BuyerVoiceReader::class)->summaries(self::workspace(), $settings)));
    }

    protected function nextToCheck(): ?array
    {
        $key = $this->trial()->unchecked[0] ?? null;
        $summary = $key === null ? null : app(BuyerVoiceReader::class)->summary(self::workspace(), (string) $key);

        return $summary === null ? null : ['subject' => $summary, 'name' => $this->nameOf((string) $key)];
    }

    protected function toCheck(array $item, string $locale): array
    {
        return [
            'statement' => ($item['is_like'] ? '+ ' : '− ').($item['texts'][$locale] ?? reset($item['texts'])).' ('.$item['count'].')',
            'proof' => array_map(static fn (string $quote): string => '«'.$quote.'»', array_slice($item['quotes'], 0, 6)),
        ];
    }

    /** @return array<string, list<array{id: int, name: string}>> products by key of the model */
    protected function productsOfModels(): array
    {
        return $this->once('models', static fn (): array => BuyerVoiceQuestions::withoutWorkspaceScope()->where('buyer_voice_questions.workspace_id', self::workspace()->id)
            ->whereNotNull('model_key')->join('products', 'products.id', '=', 'buyer_voice_questions.product_id')
            ->orderBy('products.id')->get(['model_key', 'products.id as product_id', 'products.name as title'])
            ->groupBy('model_key')->map(static fn ($rows): array => $rows->map(static fn ($row): array => ['id' => (int) $row->product_id, 'name' => (string) $row->title])->all())->all());
    }

    protected function productIds(): array
    {
        return array_merge(...array_values(array_map(
            static fn (array $products): array => array_column($products, 'id'),
            array_intersect_key($this->productsOfModels(), $this->results('active')),
        )));
    }

    protected function nameOf(string $modelKey): string
    {
        return $this->productsOfModels()[$modelKey][0]['name'] ?? $modelKey;
    }

    /** @return array{active: ReviewSummary, edited: ReviewSummary}|null of the chosen product */
    protected function chosen(): ?array
    {
        $id = $this->productKey();
        $key = $id === null ? null : array_find_key($this->productsOfModels(), static fn (array $products): bool => in_array($id, array_column($products, 'id'), true));

        return $key === null ? null : ['active' => $this->results('active')[$key], 'edited' => $this->results('edited')[$key]];
    }

    protected function locale(): string
    {
        return app(ContentLocaleResolver::class)->primary(self::workspace());
    }

    /**
     * What other settings take away from buyers.
     *
     * @return list<array{text: string, why: string}>
     */
    protected function gone(ReviewSummary $active, ReviewSummary $edited): array
    {
        $shown = array_column($active->having(BuyerVoiceStatus::Shown), null, 'key');
        $gone = [];
        foreach ($edited->statements as $statement) {
            if ($statement['status'] !== BuyerVoiceStatus::Shown && isset($shown[$statement['key']])) {
                $gone[] = [
                    'text' => $statement['texts'][$this->locale()] ?? reset($statement['texts']),
                    'why' => $statement['status'] === BuyerVoiceStatus::Few
                        ? __('ai.reviews.why.few', ['count' => $statement['voices'], 'least' => $edited->settings->minRepeats])
                        : $statement['status']->label(),
                ];
            }
        }

        return $gone;
    }

    protected function obstacle(ReviewSummary $summary): ?string
    {
        $obstacle = $summary->obstacle();

        return $obstacle === null ? null : __('buyer_voice.obstacle.'.$obstacle, ['reviews' => $summary->settings->minReviews, 'repeats' => $summary->settings->minRepeats, 'shops' => $summary->settings->minShops]);
    }

    /** @return array{ready: int, was: int, lost: int, shorter: int, asks: int} the edited settings on everything collected */
    protected function comparison(): array
    {
        $active = $this->results('active');
        $edited = $this->results('edited');
        $count = static fn (callable $is): int => count(array_filter(array_keys($edited), static fn (string|int $key): bool => $is($active[$key], $edited[$key])));

        return [
            'ready' => $count(static fn (ReviewSummary $a, ReviewSummary $e): bool => $e->isReady()),
            'was' => $count(static fn (ReviewSummary $a): bool => $a->isReady()),
            'lost' => $count(self::isLost(...)),
            'shorter' => $count(static fn (ReviewSummary $a, ReviewSummary $e): bool => $a->isReady() && $e->isReady() && count($e->having(BuyerVoiceStatus::Shown)) < count($a->having(BuyerVoiceStatus::Shown))),
            'asks' => $count(static fn (ReviewSummary $a, ReviewSummary $e): bool => $e->needsPerson()),
        ];
    }

    /** @return array{rows: list<array{name: string, id: int|null, active: ReviewSummary, edited: ReviewSummary}>, counts: array<string, int>, pages: int} */
    protected function table(): array
    {
        $active = $this->results('active');
        $edited = $this->results('edited');
        $filters = [
            'all' => static fn (): bool => true,
            'changed' => static fn (ReviewSummary $a, ReviewSummary $e): bool => array_column($a->having(BuyerVoiceStatus::Shown), 'key') !== array_column($e->having(BuyerVoiceStatus::Shown), 'key') || $a->isReady() !== $e->isReady(),
            'ready' => static fn (ReviewSummary $a, ReviewSummary $e): bool => $e->isReady(),
            'asks' => static fn (ReviewSummary $a, ReviewSummary $e): bool => $e->needsPerson(),
            'errors' => static fn (ReviewSummary $a): bool => ($a->insight->checked['errors'] ?? []) !== [] || ($a->insight->checked['safety'] ?? []) !== [],
            'nothing' => static fn (ReviewSummary $a, ReviewSummary $e): bool => ! $e->isReady() && ! $e->needsPerson(),
        ];
        $having = array_map(static fn (callable $is): array => array_filter(array_keys($edited), static fn (string|int $key): bool => $is($active[$key], $edited[$key])), $filters);
        $keys = $having[$this->filter] ?? $having['all'];

        return [
            'rows' => array_map(fn (string|int $key): array => [
                'name' => $this->nameOf((string) $key),
                'id' => $this->productsOfModels()[$key][0]['id'] ?? null,
                'active' => $active[$key],
                'edited' => $edited[$key],
            ], array_slice($keys, (max(1, $this->page) - 1) * self::PER_PAGE, self::PER_PAGE)),
            'counts' => array_map(count(...), $having),
            'pages' => max(1, (int) ceil(count($keys) / self::PER_PAGE)),
        ];
    }

    protected static function isLost(ReviewSummary $active, ReviewSummary $edited): bool
    {
        return $active->isReady() && ! $edited->isReady();
    }
}
