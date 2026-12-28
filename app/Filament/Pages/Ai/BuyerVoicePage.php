<?php

namespace App\Filament\Pages\Ai;

use App\Enums\AiProcessVersionStatus;
use App\Enums\BuyerVoiceMode;
use App\Enums\BuyerVoiceStatus;
use App\Models\Product;
use App\Models\Workspace;
use App\Services\Ai\BuyerVoice\BuyerVoiceDecisions;
use App\Services\Ai\BuyerVoice\BuyerVoicePlan;
use App\Services\Ai\BuyerVoice\BuyerVoiceReader;
use App\Services\Ai\BuyerVoice\BuyerVoiceTrial;
use App\Services\Ai\BuyerVoice\ProductQuestions;
use App\Services\Ai\BuyerVoice\ReviewSummary;
use App\Services\Localization\ContentLocaleResolver;
use Filament\Actions\Action;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Support\Enums\Width;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Cache;
use Livewire\Attributes\Url;

/**
 * The common part of the two processes for buyers: the result of the rules on collected data, the trial of the automation and
 * one decision for a whole topic. Nothing here asks a paid service.
 */
abstract class BuyerVoicePage extends ProcessFormPage
{
    protected const PER_PAGE = 25;

    /** Minutes the count of what is left to prepare is kept: it reads the names of many products. */
    private const PLAN_MINUTES = 10;

    #[Url]
    public string $product = '';

    #[Url]
    public string $filter = 'all';

    public int $page = 1;

    /** @return array<string|int, ReviewSummary|ProductQuestions> everything collected, by the settings in force or of the screen */
    abstract protected function results(string $version): array;

    abstract protected function trial(): BuyerVoiceTrial;

    /** @return array{subject: ReviewSummary|ProductQuestions, name: string}|null what a person checks next */
    abstract protected function nextToCheck(): ?array;

    /** @return array<string, list<string>> locked settings by section: always on whatever a shop wants */
    abstract protected function always(): array;

    /** @return array<string, list<string>> settings that are planned, by section */
    abstract protected function soon(): array;

    /** @return array{statement: string, proof: list<string>} */
    abstract protected function toCheck(array $item, string $locale): array;

    public function getSubheading(): string|Htmlable|null
    {
        return __($this->texts().'.subtitle');
    }

    public function getTitle(): string|Htmlable
    {
        return __($this->texts().'.title');
    }

    /** @return array<string, string> */
    public function getBreadcrumbs(): array
    {
        return [ManageAi::getUrl() => __('ai.page.title'), $this->getTitle()];
    }

    protected function extras(string $group): array
    {
        return [
            ...array_map(fn (string $name): Toggle => $this->fixed($name, isOn: true), $this->always()[$group] ?? []),
            ...array_map(fn (string $name): Toggle => $this->fixed($name, isOn: false), $this->soon()[$group] ?? []),
        ];
    }

    public function updatedFilter(): void
    {
        $this->page = 1;
    }

    public function show(string $filter): void
    {
        $this->filter = $filter;
        $this->page = 1;
    }

    /** One decision for every product now and later. The platform goes on counting the topic, so it never gets out of sight. */
    public function hideTopicAction(): Action
    {
        return Action::make('hideTopic')
            ->label(fn (array $arguments): string => __(($this->topics()[$arguments['subject'] ?? '']['is_hidden'] ?? false) ? 'buyer_voice.topics.ask_again' : 'buyer_voice.topics.never'))
            ->color('gray')
            ->size('sm')
            ->requiresConfirmation()
            ->modalHeading(fn (array $arguments): string => $this->topics()[$arguments['subject'] ?? '']['label'] ?? '')
            ->modalDescription(fn (array $arguments): string => __(($this->topics()[$arguments['subject'] ?? '']['is_hidden'] ?? false) ? 'buyer_voice.topics.ask_again_about' : 'buyer_voice.topics.never_about', ['count' => $this->topics()[$arguments['subject'] ?? '']['count'] ?? 0]))
            ->action(function (array $arguments): void {
                $subject = (string) ($arguments['subject'] ?? '');
                abort_unless(array_key_exists($subject, $this->topics()), 404);
                app(BuyerVoiceDecisions::class)->hideTopic(self::workspace(), static::settingsClass()::process(), $subject, ! $this->topics()[$subject]['is_hidden'], $this->user());
                $this->read = [];
                $this->notifyText('decided');
            });
    }

    public function startAutomationAction(): Action
    {
        return Action::make('startAutomation')
            ->label(__('buyer_voice.trial.start'))
            ->disabled(fn (): bool => ! $this->trial()->canStart())
            ->requiresConfirmation()
            ->modalDescription(__('buyer_voice.trial.start_confirm'))
            ->action(function (): void {
                abort_unless($this->trial()->canStart(), 403);
                $versions = $this->versions();
                if ($versions->find(self::workspace(), AiProcessVersionStatus::Draft) !== null) {
                    // A draft is somebody's unfinished work: it is neither published nor thrown away here.
                    $this->notifyText('draft_first', isGood: false);

                    return;
                }
                $draft = $versions->saveDraft($this->user(), self::workspace(), [...$versions->settings(self::workspace()), 'mode' => BuyerVoiceMode::Auto->value]);
                $versions->activate($this->user(), self::workspace(), $draft->id);
                $this->activated();
                $this->fillFromVersion();
                $this->notifyText('started');
            });
    }

    /** Checks one prepared result and goes on with the next. */
    public function checkNextAction(): Action
    {
        return Action::make('checkNext')
            ->label(fn (): string => __('buyer_voice.trial.check', ['count' => count($this->trial()->unchecked)]))
            ->color('gray')
            ->visible(fn (): bool => $this->trial()->unchecked !== [])
            ->slideOver()
            ->modalWidth(Width::TwoExtraLarge)
            ->modalHeading(fn (): string => $this->nextToCheck()['name'] ?? '')
            ->modalDescription(__('buyer_voice.trial.check_hint'))
            ->modalSubmitActionLabel(__('buyer_voice.trial.check_save'))
            ->schema(function (): array {
                $next = $this->nextToCheck();
                $locale = app(ContentLocaleResolver::class)->primary(self::workspace());

                return $next === null ? [] : array_map(function (array $item) use ($locale): Radio {
                    ['statement' => $statement, 'proof' => $proof] = $this->toCheck($item, $locale);

                    return Radio::make('verdict.'.self::path($item['key']))
                        ->label($statement)
                        ->helperText(implode(' · ', $proof))
                        ->options(array_filter([
                            'ok' => __('buyer_voice.trial.verdict.ok'),
                            'error' => __('buyer_voice.trial.verdict.error'),
                            'safety' => $item['topic'] === null ? __('buyer_voice.trial.verdict.safety') : null,
                        ]))
                        ->validationMessages(['required' => __('buyer_voice.trial.choose')])
                        ->inline()
                        ->required();
                }, array_values(array_filter(
                    [...$next['subject']->having(BuyerVoiceStatus::Shown), ...$next['subject']->having(BuyerVoiceStatus::Asks)],
                    static fn (array $item): bool => array_key_exists($item['key'], BuyerVoiceDecisions::unseen($next['subject'])),
                )));
            })
            ->action(function (array $data): void {
                $next = $this->nextToCheck();
                abort_if($next === null, 404);
                $keys = array_keys(BuyerVoiceDecisions::unseen($next['subject']));
                $verdict = static fn (string $wanted): array => array_values(array_filter($keys, static fn (string $key): bool => ($data['verdict'][self::path($key)] ?? null) === $wanted));
                app(BuyerVoiceDecisions::class)->check($next['subject'], $verdict('error'), $verdict('safety'));
                $this->read = [];
                $this->notifyText('checked');
            });
    }

    protected function activated(): void
    {
        $workspaces = $this->levelWorkspace() === null ? Workspace::query()->get() : [self::workspace()];
        foreach ($workspaces as $workspace) {
            app(BuyerVoiceDecisions::class)->makeStale($workspace);
        }
    }

    protected function input(): array
    {
        $input = parent::input();
        // The automation starts by its button after the trial; the form can only leave it on.
        if (($input['mode'] ?? null) === BuyerVoiceMode::Auto->value && ! $this->mayBeAutomatic()) {
            $input['mode'] = BuyerVoiceMode::Trial->value;
        }

        return $input;
    }

    protected function mayBeAutomatic(): bool
    {
        return $this->levelWorkspace() !== null && ($this->active()['mode'] === BuyerVoiceMode::Auto->value || $this->trial()->canStart());
    }

    protected function component(string $key): Field
    {
        return match ($key) {
            'mode' => Radio::make($key)
                ->options(array_combine(array_column(BuyerVoiceMode::cases(), 'value'), array_map(static fn (BuyerVoiceMode $mode): string => __('buyer_voice.mode.'.$mode->value), BuyerVoiceMode::cases())))
                ->descriptions(array_combine(array_column(BuyerVoiceMode::cases(), 'value'), array_map(static fn (BuyerVoiceMode $mode): string => __('buyer_voice.mode.'.$mode->value.'_hint'), BuyerVoiceMode::cases())))
                ->disableOptionWhen(fn (string $value): bool => $value === BuyerVoiceMode::Auto->value && ! $this->mayBeAutomatic())
                ->required(),
            'skip_words', 'ask_words' => TagsInput::make($key)->placeholder(__('ai.keywords.add_word'))->nestedRecursiveRules(['string', 'max:80'])->rules(['max:500']),
            default => Toggle::make($key),
        };
    }

    protected function display(string $key, mixed $value): string
    {
        return $key === 'mode' ? __('buyer_voice.mode.'.$value) : parent::display($key, $value);
    }

    /** @return array<int, string> names of products with something collected, for the choice on the right */
    protected function products(): array
    {
        return $this->once('products', function (): array {
            $ids = array_slice($this->productIds(), 0, 200);

            return Product::query()->whereKey($ids)->orderBy('name')->pluck('name', 'id')->all();
        });
    }

    /** @return list<int> */
    abstract protected function productIds(): array;

    protected function productKey(): ?int
    {
        $products = $this->products();

        return array_key_exists((int) $this->product, $products) ? (int) $this->product : array_key_first($products);
    }

    /**
     * Topics that only a person may allow, and those already refused.
     *
     * @return array<string, array{label: string, count: int, is_hidden: bool}> by subject of the decision
     */
    protected function topics(): array
    {
        return $this->once('topics', function (): array {
            $topics = [];
            foreach (app(BuyerVoiceReader::class)->decisions(self::workspace())->where('process', static::settingsClass()::process())->where('model_key', '') as $decision) {
                $topics[$decision->subject] = ['label' => BuyerVoiceDecisions::topicLabel($decision->subject), 'count' => 0, 'is_hidden' => true];
            }
            foreach ($this->results('active') as $result) {
                foreach (array_unique(array_filter(array_column([...$result->having(BuyerVoiceStatus::Asks), ...$result->having(BuyerVoiceStatus::Hidden)], 'topic'))) as $subject) {
                    $topics[$subject] ??= ['label' => BuyerVoiceDecisions::topicLabel($subject), 'count' => 0, 'is_hidden' => false];
                    $topics[$subject]['count']++;
                }
            }
            uasort($topics, static fn (array $a, array $b): int => $b['count'] <=> $a['count']);

            return $topics;
        });
    }

    /** @return array{left: int, models: int, collected: int, new: int, cost: string|null} what it would take to prepare the rest */
    protected function plan(): array
    {
        return $this->once('plan', fn (): array => Cache::remember('buyer-voice-plan:'.self::workspace()->id, now()->addMinutes(self::PLAN_MINUTES), static function (): array {
            $plan = BuyerVoicePlan::of(self::workspace());

            return [
                'left' => $plan->products - count($plan->collectedProducts),
                'models' => $plan->models,
                'collected' => $plan->collected,
                'new' => $plan->models - $plan->collected,
                'cost' => $plan->cost === null ? null : BuyerVoicePlan::dollars($plan->cost),
            ];
        }));
    }

    protected function notifyText(string $message, bool $isGood = true): void
    {
        $notification = Notification::make()->title(__('buyer_voice.trial.notifications.'.$message));
        ($isGood ? $notification->success() : $notification->warning())->send();
    }

    /** A key may hold signs that mean something in a path of a form. */
    private static function path(string $key): string
    {
        return 'k'.substr(hash('sha256', $key), 0, 16);
    }

    private function fixed(string $name, bool $isOn): Toggle
    {
        return Toggle::make(($isOn ? 'always.' : 'soon.').$name)
            ->label(__($this->texts().'.fields.'.$name))
            ->helperText(__($this->texts().'.hints.'.$name))
            ->formatStateUsing(static fn (): bool => $isOn)
            ->disabled()
            ->dehydrated(false)
            ->hint(__($isOn ? 'buyer_voice.always' : 'buyer_voice.soon'))
            ->hintIcon($isOn ? 'heroicon-m-lock-closed' : 'heroicon-m-clock');
    }
}
