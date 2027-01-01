<?php

namespace App\Filament\Pages\Ai;

use App\Enums\AiKeywordDecision;
use App\Enums\AiKeywordReason;
use App\Enums\AiSearchIntent;
use App\Services\Ai\Keywords\DemandRequestPlan;
use App\Services\Ai\Keywords\DemoKeywords;
use App\Services\Ai\Keywords\KeywordResult;
use App\Services\Ai\Keywords\KeywordRow;
use App\Services\Ai\Keywords\KeywordSettings;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Illuminate\Contracts\Support\Htmlable;
use Livewire\Attributes\Url;

/**
 * Keywords of a product. The screen works on demonstration data and sends no request.
 */
class ManageKeywords extends ProcessFormPage
{
    protected static ?string $slug = 'ai/keywords';

    protected string $view = 'filament.pages.ai.manage-keywords';

    #[Url]
    public string $product = '';

    public string $testedVersion = 'draft';

    public bool $onlyLeftOut = false;

    public function getTitle(): string|Htmlable
    {
        return __('ai.keywords.title');
    }

    public function getSubheading(): string|Htmlable|null
    {
        return __('ai.keywords.subtitle');
    }

    /** @return array<string, string> */
    public function getBreadcrumbs(): array
    {
        return [ManageAi::getUrl() => __('ai.page.title'), __('ai.keywords.title')];
    }

    protected static function settingsClass(): string
    {
        return KeywordSettings::class;
    }

    /** Adds an exception to the draft, so the phrase stays next time as well. */
    public function keepPhrase(string $phrase): void
    {
        $known = array_filter(
            $this->result('draft')->rows,
            static fn (KeywordRow $row): bool => $row->phrase === $phrase && self::canBeKept($row),
        );
        abort_if($known === [], 404);

        $this->data['always_keep'] = [...(array) ($this->data['always_keep'] ?? []), $phrase];
        $this->saveInput();
        $this->notify('kept');
    }

    // Readers used by the view are protected: Livewire lets the browser call any public method and returns its result.

    protected static function canBeKept(KeywordRow $row): bool
    {
        return in_array($row->decision, [AiKeywordDecision::Removed, AiKeywordDecision::OtherPage], true)
            && ! in_array($row->reason, [AiKeywordReason::Duplicate, AiKeywordReason::Noise, AiKeywordReason::LanguageOff], true);
    }

    /** @return array<string, string> */
    protected function products(): array
    {
        return app(DemoKeywords::class)->names();
    }

    protected function productKey(): string
    {
        return array_key_exists($this->product, $this->products()) ? $this->product : (string) array_key_first($this->products());
    }

    protected function result(string $version, ?string $product = null): KeywordResult
    {
        return app(DemoKeywords::class)->select(
            $product ?? $this->productKey(),
            KeywordSettings::from($version === 'active' ? $this->active() : $this->edited()),
        );
    }

    /** @return array{added: list<KeywordRow>, gone: list<KeywordRow>} what the edited settings change in the result */
    protected function difference(KeywordResult $active, KeywordResult $edited): array
    {
        $chosen = static fn (KeywordResult $result): array => collect($result->having(AiKeywordDecision::Selected))
            ->keyBy(static fn (KeywordRow $row): string => $row->language.'|'.$row->phrase)->all();
        $all = static fn (KeywordResult $result): array => collect($result->rows)
            ->reject(static fn (KeywordRow $row): bool => $row->reason === AiKeywordReason::Duplicate)
            ->keyBy(static fn (KeywordRow $row): string => $row->language.'|'.$row->phrase)->all();

        return [
            'added' => array_values(array_diff_key($chosen($edited), $chosen($active))),
            // Taken from the edited result, because it knows why the phrase is gone.
            'gone' => array_values(array_intersect_key($all($edited), array_diff_key($chosen($active), $chosen($edited)))),
        ];
    }

    /** @return array{active: int, edited: int} selected phrases on all demonstration products */
    protected function totals(): array
    {
        $count = fn (string $version): int => array_sum(array_map(
            fn (string $key): int => $this->result($version, $key)->funnel['selected'],
            array_keys($this->products()),
        ));

        return ['active' => $count('active'), 'edited' => $count('draft')];
    }

    /** What a paid check of all demonstration products would send. Nothing is sent. */
    protected function demandPlan(): DemandRequestPlan
    {
        $settings = KeywordSettings::from($this->edited());
        $phrases = [];
        foreach (array_keys($this->products()) as $key) {
            foreach ($this->result('draft', $key)->having(AiKeywordDecision::Selected, AiKeywordDecision::Faq) as $row) {
                $phrases[] = ['phrase' => $row->phrase, 'language' => $row->language];
            }
        }

        return DemandRequestPlan::make($phrases, $settings);
    }

    protected function groups(): array
    {
        return KeywordSettings::GROUPS;
    }

    protected function texts(): string
    {
        return 'ai.keywords';
    }

    protected function isCollapsed(string $group): bool
    {
        return $group === 'words';
    }

    protected function component(string $key): Field
    {
        return match ($key) {
            'country' => Select::make($key)
                ->options(array_combine(array_keys(KeywordSettings::COUNTRIES), array_map(
                    static fn (string $code): string => __('ai.country.'.$code),
                    array_keys(KeywordSettings::COUNTRIES),
                )))
                ->selectablePlaceholder(false)
                ->required(),
            'languages' => CheckboxList::make($key)
                ->options(array_combine(KeywordSettings::LANGUAGES, array_map(
                    static fn (string $code): string => __('ai.language.'.$code),
                    KeywordSettings::LANGUAGES,
                )))
                ->columns(3)
                ->required(),
            'intents' => CheckboxList::make($key)
                ->options(collect([AiSearchIntent::Buy, AiSearchIntent::Compare, AiSearchIntent::Learn])
                    ->mapWithKeys(static fn (AiSearchIntent $intent): array => [$intent->value => $intent->label()])->all())
                ->columns(3),
            'min_demand' => TextInput::make($key)->integer()->minValue(0)->maxValue(1_000_000)->required(),
            'demand_max_age_days' => TextInput::make($key)->integer()->minValue(1)->maxValue(365)->required(),
            'competitor_phrases', 'remove_foreign_brands', 'use_category_phrases', 'merge_similar' => Toggle::make($key),
            default => TagsInput::make($key)->placeholder(__('ai.keywords.add_word'))->nestedRecursiveRules(['string', 'max:80'])->rules(['max:500']),
        };
    }

    protected function display(string $key, mixed $value): string
    {
        return match (true) {
            $key === 'country' => __('ai.country.'.$value),
            $key === 'languages' => implode(', ', array_map(static fn (string $code): string => __('ai.language.'.$code), $value)),
            $key === 'intents' => implode(', ', array_map(
                static fn (string $intent): string => AiSearchIntent::from($intent)->label(),
                $value,
            )) ?: __('ai.keywords.none'),
            default => parent::display($key, $value),
        };
    }
}
