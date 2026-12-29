<?php

namespace App\Filament\Pages\Ai;

use App\Enums\BuyerVoiceStatus;
use App\Filament\Resources\ProductResource\Support\ProductWorkspaceFieldEditor;
use App\Models\Product;
use App\Models\ProductTypeFieldPlacement;
use App\Services\Ai\BuyerVoice\BuyerVoiceReader;
use App\Services\Ai\BuyerVoice\BuyerVoiceTexts;
use App\Services\Ai\BuyerVoice\BuyerVoiceTrial;
use App\Services\Ai\BuyerVoice\ProductFacts;
use App\Services\Ai\BuyerVoice\ProductQuestions;
use App\Services\Ai\BuyerVoice\QuestionSettings;
use App\Services\Fields\Exceptions\FieldValueWriterException;
use App\Services\Localization\ContentLocaleResolver;
use App\Services\Workspace\WorkspaceAuthorization;
use App\Support\Workspace\WorkspacePermissions;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Support\Enums\Width;

/** Rules of the questions of buyers: which are taken, how an answer sounds and who decides. */
class ManageQuestions extends BuyerVoicePage
{
    /** A characteristic is worth filling when buyers of so many products ask about it. */
    private const ASKED_IN = 3;

    /** So many products are filled in one window. */
    private const FILLED_AT_ONCE = 25;

    protected static ?string $slug = 'ai/questions';

    protected string $view = 'filament.pages.ai.manage-questions';

    protected static function settingsClass(): string
    {
        return QuestionSettings::class;
    }

    protected function groups(): array
    {
        return QuestionSettings::GROUPS;
    }

    protected function texts(): string
    {
        return 'ai.questions';
    }

    protected function always(): array
    {
        return ['collect' => ['from_staff', 'no_impressions'], 'answer' => ['only_facts', 'follows_facts'], 'decide' => ['keeps_person']];
    }

    protected function soon(): array
    {
        return ['collect' => ['from_chat']];
    }

    /** Fills one characteristic for the products whose buyers ask about it. */
    public function fillFactAction(): Action
    {
        return Action::make('fillFact')
            ->label(__('ai.questions.fill.action'))
            ->color('gray')
            ->size('sm')
            ->visible($this->canFill(...))
            ->slideOver()
            ->modalWidth(Width::TwoExtraLarge)
            ->modalHeading(fn (array $arguments): string => $this->wanted()[$arguments['code'] ?? '']['label'] ?? '')
            ->modalDescription(__('ai.questions.fill.hint', ['count' => self::FILLED_AT_ONCE]))
            ->modalSubmitActionLabel(__('ai.questions.fill.save'))
            ->schema(function (array $arguments): array {
                $products = $this->toFill((string) ($arguments['code'] ?? ''));

                return array_map(
                    static fn (array $row) => app(ProductWorkspaceFieldEditor::class)->fieldComponent($row['placement'], 'values.'.$row['product']->id)
                        ->label($row['product']->name)->helperText($row['product']->sku),
                    $products,
                );
            })
            ->action(function (array $data, array $arguments): void {
                abort_unless($this->canFill(), 403);
                $filled = $failed = 0;
                foreach ($this->toFill((string) ($arguments['code'] ?? '')) as ['product' => $product, 'placement' => $placement]) {
                    try {
                        if (app(ProductWorkspaceFieldEditor::class)->fillEmpty($product, $placement, $data['values'][$product->id] ?? null)) {
                            app(BuyerVoiceTexts::class)->fill(self::workspace(), $product->id);
                            $filled++;
                        }
                    } catch (FieldValueWriterException) {
                        $failed++;
                    }
                }
                $this->read = [];
                $notification = Notification::make()->title(__('ai.questions.fill.saved', ['count' => $filled]));
                $failed === 0 ? $notification->success() : $notification->warning()->body(__('ai.questions.fill.failed', ['count' => $failed]));
                $notification->send();
            });
    }

    /** @return array<int, ProductQuestions> by product */
    protected function results(string $version): array
    {
        $settings = QuestionSettings::from($version === 'active' ? $this->active() : $this->edited());

        // Other settings of the screen are another result.
        return $this->once('results.'.md5(serialize($settings)), static fn (): array => app(BuyerVoiceReader::class)->questions(self::workspace(), $settings));
    }

    protected function trial(): BuyerVoiceTrial
    {
        $settings = QuestionSettings::inForce(self::workspace());

        return $this->once('trial', static fn (): BuyerVoiceTrial => BuyerVoiceTrial::ofQuestions($settings, app(BuyerVoiceReader::class)->questions(self::workspace(), $settings)));
    }

    protected function nextToCheck(): ?array
    {
        $id = $this->trial()->unchecked[0] ?? null;
        $questions = $id === null ? null : app(BuyerVoiceReader::class)->question(self::workspace(), (int) $id);

        return $questions === null ? null : ['subject' => $questions, 'name' => (string) Product::query()->whereKey($id)->value('name')];
    }

    protected function toCheck(array $item, string $locale): array
    {
        return ['statement' => $this->in($item['question'], $locale), 'proof' => [$this->in($item['answer'], $locale), implode(', ', $item['facts'])]];
    }

    protected function productIds(): array
    {
        return array_keys($this->results('active'));
    }

    /** @return array{active: ProductQuestions, edited: ProductQuestions}|null of the chosen product */
    protected function chosen(): ?array
    {
        $id = $this->productKey();

        return $id === null ? null : ['active' => $this->results('active')[$id], 'edited' => $this->results('edited')[$id]];
    }

    protected function locale(): string
    {
        return app(ContentLocaleResolver::class)->primary(self::workspace());
    }

    /** @param array<string, string> $texts */
    protected function in(array $texts, string $locale): string
    {
        return $texts[$locale] ?? (string) (reset($texts) ?: '');
    }

    /**
     * Characteristics buyers ask about most and products do not have.
     *
     * @return array<string, array{label: string, question: string, products: list<int>, is_field: bool, is_safety: bool}>
     */
    protected function wanted(int $askedIn = self::ASKED_IN): array
    {
        $wanted = $this->once('wanted', function (): array {
            $wanted = [];
            foreach ($this->results('active') as $id => $questions) {
                foreach ($questions->having(BuyerVoiceStatus::Missing) as $item) {
                    $names = $item['empty'] !== []
                        ? array_combine($item['empty'], array_intersect_key(array_combine($item['codes'], $item['facts']), array_flip($item['empty'])))
                        : ($item['codes'] === [] && ! $item['is_own'] && $item['missing'] !== '' ? ['name:'.mb_strtolower($item['missing']) => $item['missing']] : []);
                    foreach ($names as $code => $label) {
                        $wanted[$code] ??= ['label' => $label, 'question' => $this->in($item['question'], $this->locale()), 'products' => [], 'is_field' => $item['empty'] !== [], 'is_safety' => false];
                        $wanted[$code]['products'][] = (int) $id;
                        $wanted[$code]['is_safety'] = $wanted[$code]['is_safety'] || $item['is_safety'];
                    }
                }
            }
            array_walk($wanted, static function (array &$row): void {
                $row['products'] = array_values(array_unique($row['products']));
            });
            uasort($wanted, static fn (array $a, array $b): int => count($b['products']) <=> count($a['products']));

            return $wanted;
        });

        return array_filter($wanted, static fn (array $row): bool => count($row['products']) >= $askedIn);
    }

    protected function canFill(): bool
    {
        return app(WorkspaceAuthorization::class)->allows($this->user(), self::workspace(), WorkspacePermissions::MANAGE_PRODUCTS);
    }

    /** @return array{rows: list<array{name: string, id: int, questions: ProductQuestions}>, counts: array<string, int>, pages: int} */
    protected function table(): array
    {
        $results = $this->results('edited');
        $having = [
            'all' => $results,
            'ready' => array_filter($results, static fn (ProductQuestions $questions): bool => $questions->isReady()),
            'missing' => array_filter($results, static fn (ProductQuestions $questions): bool => $questions->having(BuyerVoiceStatus::Missing) !== []),
            'asks' => array_filter($results, static fn (ProductQuestions $questions): bool => $questions->needsPerson()),
            'errors' => array_filter($results, static fn (ProductQuestions $questions): bool => ($questions->work->checked['errors'] ?? []) !== [] || ($questions->work->checked['safety'] ?? []) !== []),
        ];
        $chosen = $having[$this->filter] ?? $having['all'];
        $rows = array_slice($chosen, (max(1, $this->page) - 1) * self::PER_PAGE, self::PER_PAGE, true);
        $names = Product::query()->whereKey(array_keys($rows))->pluck('name', 'id');

        return [
            'rows' => array_values(array_map(static fn (ProductQuestions $questions, int $id): array => ['name' => (string) ($names[$id] ?? $id), 'id' => $id, 'questions' => $questions], $rows, array_keys($rows))),
            'counts' => array_map(count(...), $having),
            'pages' => max(1, (int) ceil(count($chosen) / self::PER_PAGE)),
        ];
    }

    /** @return list<array{product: Product, placement: ProductTypeFieldPlacement}> */
    private function toFill(string $code): array
    {
        $wanted = $this->wanted(1)[$code] ?? null;
        abort_if($wanted === null || ! $wanted['is_field'], 404);
        $ids = array_slice($wanted['products'], 0, self::FILLED_AT_ONCE);
        $facts = app(ProductFacts::class)->of(self::workspace(), $ids);
        $products = Product::query()->whereKey($ids)->orderBy('name')->get();
        $placements = ProductTypeFieldPlacement::query()->with('fieldBinding.fieldDefinition')
            ->whereKey(array_filter(array_map(static fn (int $id): ?string => $facts[$id][$code]['placement'] ?? null, $ids)))->get()->keyBy('id');

        return $products->map(static fn (Product $product): ?array => ($placement = $placements->get($facts[$product->id][$code]['placement'] ?? '')) === null
            ? null : ['product' => $product, 'placement' => $placement])->filter()->values()->all();
    }
}
