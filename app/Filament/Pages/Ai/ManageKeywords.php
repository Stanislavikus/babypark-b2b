<?php

namespace App\Filament\Pages\Ai;

use App\Enums\AiKeywordDecision;
use App\Enums\AiKeywordReason;
use App\Enums\AiProcessVersionStatus;
use App\Enums\AiSearchIntent;
use App\Models\AiProcessVersion;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Ai\Keywords\DemandRequestPlan;
use App\Services\Ai\Keywords\DemoKeywords;
use App\Services\Ai\Keywords\KeywordResult;
use App\Services\Ai\Keywords\KeywordRow;
use App\Services\Ai\Keywords\KeywordSettings;
use App\Services\Ai\Process\ProcessVersions;
use App\Support\Workspace\WorkspaceContext;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Url;

/**
 * The common screen of a content process, first used for keywords: settings on the left, the result on a product on the
 * right, versions in the history. It works on demonstration data and sends no request.
 */
class ManageKeywords extends Page
{
    private const LEVEL_PLATFORM = 'platform';

    private const LEVEL_WORKSPACE = 'workspace';

    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $slug = 'ai/keywords';

    protected string $view = 'filament.pages.ai.manage-keywords';

    #[Url]
    public string $tab = 'settings';

    #[Url]
    public string $level = self::LEVEL_WORKSPACE;

    #[Url]
    public string $product = '';

    public string $testedVersion = 'draft';

    public bool $onlyLeftOut = false;

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    /** @var array<string, mixed> what was read in this request; every field asks for the same rights and versions */
    private array $read = [];

    public static function canAccess(): bool
    {
        return ManageAi::canAccess();
    }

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

    public function mount(): void
    {
        $this->fillForm();
    }

    public function updatedLevel(): void
    {
        $this->fillForm();
    }

    public function form(Schema $schema): Schema
    {
        $sections = [];
        foreach (KeywordSettings::GROUPS as $group => $keys) {
            $sections[] = Section::make(__('ai.keywords.groups.'.$group))
                ->collapsible()
                ->collapsed($group === 'words')
                ->schema(array_map($this->field(...), $keys));
        }

        return $schema->components($sections)->statePath('data');
    }

    /** @return array<Action> */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('discardDraft')
                ->label(__('ai.keywords.actions.discard'))
                ->color('gray')
                ->requiresConfirmation()
                ->visible(fn (): bool => $this->version(AiProcessVersionStatus::Draft) !== null)
                ->action(function (): void {
                    $this->versions()->discardDraft($this->user(), $this->levelWorkspace());
                    $this->fillForm();
                    $this->notify('discarded');
                }),
            Action::make('saveDraft')
                ->label(__('ai.keywords.actions.save'))
                ->color('gray')
                ->action(function (): void {
                    $this->saveForm();
                    $this->notify('saved');
                }),
            Action::make('publish')
                ->label(__('ai.keywords.actions.publish'))
                ->requiresConfirmation()
                ->modalDescription(fn (): string => $this->levelWorkspace() === null
                    ? __('ai.keywords.publish_platform', ['count' => Workspace::query()->count()])
                    : __('ai.keywords.publish_workspace', ['name' => self::workspace()->name]))
                ->visible(fn (): bool => $this->changes() !== [])
                ->action(function (): void {
                    $draft = $this->saveForm();
                    $this->versions()->activate($this->user(), $this->levelWorkspace(), $draft->id);
                    $this->fillForm();
                    $this->notify('published');
                }),
        ];
    }

    public function activateVersionAction(): Action
    {
        return Action::make('activateVersion')
            ->label(__('ai.keywords.actions.activate'))
            ->link()
            ->requiresConfirmation()
            ->action(function (array $arguments): void {
                $this->versions()->activate($this->user(), $this->levelWorkspace(), (string) $arguments['version']);
                $this->fillForm();
                $this->notify('published');
            });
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
        $this->saveForm();
        $this->notify('kept');
    }

    // Readers used by the view are protected: Livewire lets the browser call any public method and returns its result.

    protected static function canBeKept(KeywordRow $row): bool
    {
        return in_array($row->decision, [AiKeywordDecision::Removed, AiKeywordDecision::OtherPage], true)
            && ! in_array($row->reason, [AiKeywordReason::Duplicate, AiKeywordReason::Noise, AiKeywordReason::LanguageOff], true);
    }

    /** @return array<string, string> only the levels this person may change */
    protected function levels(): array
    {
        return $this->read['levels'] ??= array_filter([
            self::LEVEL_WORKSPACE => $this->versions()->canManage($this->user(), self::workspace())
                ? __('ai.keywords.level_workspace', ['name' => self::workspace()->name]) : null,
            self::LEVEL_PLATFORM => $this->versions()->canManage($this->user(), null) ? __('ai.keywords.level_platform') : null,
        ]);
    }

    /** Null is the platform standard. The level comes from the browser, so it counts only when it is allowed. */
    protected function levelWorkspace(): ?Workspace
    {
        $level = array_key_exists($this->level, $this->levels()) ? $this->level : array_key_first($this->levels());

        return $level === self::LEVEL_PLATFORM ? null : self::workspace();
    }

    protected function version(AiProcessVersionStatus $status): ?AiProcessVersion
    {
        return $this->once('version.'.$status->value, fn (): ?AiProcessVersion => $this->versions()->find($this->levelWorkspace(), $status));
    }

    /** @return Collection<int, AiProcessVersion> */
    protected function history(): Collection
    {
        return $this->versions()->history($this->levelWorkspace());
    }

    /** @return array<string, mixed> settings of the screen, saved or not */
    protected function edited(): array
    {
        $base = $this->base();
        $editable = array_filter($this->data ?? [], fn (string $key): bool => ! $this->isLocked($key), ARRAY_FILTER_USE_KEY);

        return KeywordSettings::normalize([...$base, ...$editable]);
    }

    /** @return array<string, mixed> */
    protected function active(): array
    {
        return $this->once('active', fn (): array => $this->versions()->settings($this->levelWorkspace()));
    }

    /** @return array<string, mixed> the level below the chosen one */
    protected function base(): array
    {
        return $this->once('base', fn (): array => $this->versions()->base($this->levelWorkspace()));
    }

    /** @return array<string, array{active: string, edited: string}> settings that differ from the version in force */
    protected function changes(): array
    {
        $changes = [];
        $edited = $this->edited();

        foreach ($this->active() as $key => $value) {
            if ($value !== $edited[$key]) {
                $changes[$key] = is_array($value) && ! in_array($key, ['languages', 'intents'], true)
                    ? [
                        'active' => __('ai.keywords.words_count', ['count' => count($value)]),
                        'edited' => trim(self::wordList('+', array_diff($edited[$key], $value)).' '.self::wordList('−', array_diff($value, $edited[$key]))),
                    ]
                    : ['active' => self::display($key, $value), 'edited' => self::display($key, $edited[$key])];
            }
        }

        return $changes;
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

    private function field(string $key): Field
    {
        $label = __('ai.keywords.fields.'.$key);
        $field = match ($key) {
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

        return $field
            ->label($label)
            ->helperText(__('ai.keywords.hints.'.$key))
            ->live(debounce: 500)
            ->disabled(fn (): bool => $this->isLocked($key))
            ->hint(fn (): string => $this->hintOf($key))
            ->hintColor(fn (): string => $this->isChangedByWorkspace($key) ? 'warning' : 'gray')
            ->hintIcon(fn (): ?string => $this->isLocked($key) ? 'heroicon-m-lock-closed' : null)
            ->hintAction(
                Action::make('reset_'.$key)
                    ->label(__('ai.keywords.actions.reset'))
                    ->visible(fn (): bool => $this->isChangedByWorkspace($key))
                    ->action(function () use ($key): void {
                        $this->data[$key] = $this->base()[$key];
                    }),
            );
    }

    private function isLocked(string $key): bool
    {
        return $this->levelWorkspace() !== null && in_array($key, KeywordSettings::PLATFORM_ONLY, true);
    }

    private function isChangedByWorkspace(string $key): bool
    {
        return $this->levelWorkspace() !== null
            && $this->edited()[$key] !== $this->base()[$key];
    }

    private function hintOf(string $key): string
    {
        return __('ai.keywords.access.'.match (true) {
            $this->isLocked($key) => 'platform',
            $this->isChangedByWorkspace($key) => 'changed',
            $this->levelWorkspace() !== null => 'standard',
            in_array($key, KeywordSettings::PLATFORM_ONLY, true) => 'platform',
            default => 'workspace',
        });
    }

    private static function display(string $key, mixed $value): string
    {
        return match (true) {
            is_bool($value) => $value ? __('ai.keywords.yes') : __('ai.keywords.no'),
            $key === 'country' => __('ai.country.'.$value),
            $key === 'languages' => implode(', ', array_map(static fn (string $code): string => __('ai.language.'.$code), $value)),
            $key === 'intents' => implode(', ', array_map(
                static fn (string $intent): string => AiSearchIntent::from($intent)->label(),
                $value,
            )) ?: __('ai.keywords.none'),
            default => (string) $value,
        };
    }

    /** @param array<string> $words */
    private static function wordList(string $sign, array $words): string
    {
        return implode(' ', array_map(static fn (string $word): string => $sign.$word, $words));
    }

    private function fillForm(): void
    {
        $this->read = [];
        $draft = $this->version(AiProcessVersionStatus::Draft);
        $this->form->fill($this->versions()->settings($this->levelWorkspace(), $draft));
    }

    private function saveForm(): AiProcessVersion
    {
        $draft = $this->versions()->saveDraft($this->user(), $this->levelWorkspace(), $this->form->getState());
        $this->read = [];

        return $draft;
    }

    /**
     * @template T
     *
     * @param  callable(): T  $read
     * @return T
     */
    private function once(string $what, callable $read): mixed
    {
        $key = $this->level.'.'.$what;

        if (! array_key_exists($key, $this->read)) {
            $this->read[$key] = $read();
        }

        return $this->read[$key];
    }

    private function notify(string $message): void
    {
        Notification::make()->success()->title(__('ai.keywords.notifications.'.$message))->send();
    }

    private function versions(): ProcessVersions
    {
        return app(ProcessVersions::class);
    }

    private static function workspace(): Workspace
    {
        return app(WorkspaceContext::class)->current();
    }

    private function user(): User
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
