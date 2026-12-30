<?php

namespace App\Filament\Resources\ProductResource\Support;

use App\Enums\ContentRule;
use App\Filament\Pages\Ai\ManageTexts;
use App\Filament\Resources\ProductResource;
use App\Models\Product;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Ai\AiCost;
use App\Services\Ai\BuyerVoice\BuyerVoicePlan;
use App\Services\Ai\Texts\TextLaunch;
use App\Services\Ai\Texts\TextRules;
use App\Services\Ai\Texts\TextWork;
use App\Services\Localization\ContentLocaleResolver;
use App\Support\Workspace\WorkspaceContext;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Support\Enums\Width;
use Illuminate\Support\Collection;
use Illuminate\Support\HtmlString;

/** Preparing texts for one product and for the chosen ones: the same rules, the same price before the start, the same work. */
final class ProductTextActions
{
    public static function one(Product $product): Action
    {
        $ids = [(int) $product->getKey()];

        return self::common(Action::make('write_texts'))
            ->label(__('ai.texts.actions.write_one'))
            ->fillForm(static fn (): array => self::defaults($ids, $product))
            ->schema(static fn (): array => self::schema($ids, false))
            ->action(static fn (array $data, Action $action) => self::start($ids, $data, $action));
    }

    public static function bulk(): BulkAction
    {
        // Only a bulk action may ask for `$records`: on the card of a product it is an error.
        $ids = static fn (Collection $records): array => array_map(intval(...), $records->modelKeys());

        return self::common(BulkAction::make('write_texts'))
            ->label(__('ai.texts.actions.write_many'))
            ->fillForm(static fn (Collection $records): array => self::defaults($ids($records), null))
            ->schema(static fn (Collection $records): array => self::schema($ids($records), true))
            ->action(static fn (Collection $records, array $data, Action $action) => self::start($ids($records), $data, $action))
            ->deselectRecordsAfterCompletion();
    }

    /**
     * @template T of Action
     *
     * @param  T  $action
     * @return T
     */
    private static function common(Action $action): Action
    {
        return $action
            ->icon('heroicon-o-sparkles')
            ->visible(BuyerVoiceActions::isAllowed(...))
            ->slideOver()
            ->modalWidth(Width::Large)
            ->modalHeading(__('ai.texts.launch.title'))
            ->modalDescription(__('ai.texts.launch.about'))
            ->modalSubmitActionLabel(__('ai.texts.launch.start'));
    }

    /**
     * @param  list<int>  $ids
     * @return array<string, mixed>
     */
    private static function defaults(array $ids, ?Product $product): array
    {
        $rules = app(TextRules::class);
        $settings = $rules->settings(self::workspace());
        $on = $product === null
            ? $settings['rules']
            : array_keys(array_filter($rules->for(self::workspace(), [$product])[$product->id], static fn ($rule): bool => $rule->isOn));

        $data = [
            // Reviews are paid for separately, so a person chooses them.
            'rules' => array_values(array_intersect(ContentRule::textValues(), $on)),
            'languages' => array_values(array_intersect($locales = array_keys(self::languages()), $settings['languages'] ?: $locales)),
            'channel' => null,
            'with_filled' => false,
            // For one product a person sees the rules and chooses them; for many the settings of each one decide.
            'by_rules' => $product === null,
            ...self::reviews($ids, $product === null),
        ];

        return [...$data, 'plan' => self::agreement($ids, $data)];
    }

    /**
     * @param  list<int>  $ids
     * @return array<Component>
     */
    private static function schema(array $ids, bool $many): array
    {
        $channels = app(TextRules::class)->channelsWithOwnTexts(self::workspace());
        $listed = array_values(array_filter(ContentRule::cases(), static fn (ContentRule $rule): bool => $rule->isLaunched()));

        // The window shows the prices of now, so they are what the person agrees to.
        $agree = static function (Get $get, Set $set) use ($ids, $many): void {
            foreach (self::reviews($ids, $many && $get('by_rules')) as $name => $value) {
                $set($name, $value);
            }
            $set('plan', self::agreement($ids, self::chosen($get, $many)));
        };

        return [
            CheckboxList::make('rules')
                ->label(__('ai.texts.launch.rules'))
                ->options(self::rules($listed))
                ->descriptions(self::hints($listed))
                ->disableOptionWhen(static fn (string $value): bool => ! ContentRule::from($value)->isReady())
                ->required()
                ->live()
                ->afterStateUpdated($agree),
            CheckboxList::make('languages')
                ->label(__('ai.texts.launch.languages'))
                ->options(self::languages())
                ->columns(2)
                ->required()
                ->live()
                ->afterStateUpdated($agree),
            Select::make('channel')
                ->label(__('ai.texts.launch.channel'))
                ->options($channels)
                ->placeholder(__('ai.texts.launch.all_channels'))
                ->helperText($channels === [] ? new HtmlString(e(__('ai.texts.launch.no_channels')).' '.self::settingsLink()) : __('ai.texts.launch.channel_hint'))
                ->disabled($channels === [])
                ->live()
                ->afterStateUpdated($agree),
            Toggle::make('by_rules')
                ->label(__('ai.texts.launch.by_rules'))
                ->helperText(new HtmlString(e(__('ai.texts.launch.by_rules_hint')).' '.self::settingsLink()))
                ->visible($many)
                ->live()
                ->afterStateUpdated($agree),
            Toggle::make('with_filled')
                ->label(__('ai.texts.launch.with_filled'))
                ->helperText(__('ai.texts.launch.with_filled_hint'))
                ->live()
                ->afterStateUpdated($agree),
            Hidden::make('plan'),
            Placeholder::make('plan_shown')
                ->label(__('ai.texts.launch.plan'))
                ->content(static fn (Get $get): HtmlString => self::plan($ids, TextLaunch::from(self::chosen($get, $many)), (string) $get('plan')))
                ->visible(static fn (Get $get): bool => array_intersect((array) $get('rules'), ContentRule::textValues()) !== []),
            Section::make(ContentRule::BuyerVoice->label())
                ->description(BuyerVoiceActions::about(...))
                ->visible(static fn (Get $get): bool => in_array(ContentRule::BuyerVoice->value, (array) $get('rules'), true))
                ->schema(static fn (Get $get): array => BuyerVoiceActions::choice(self::forBuyers($ids, $many && $get('by_rules')))),
        ];
    }

    /**
     * Names of the rules; the ones still being made look and behave as not available.
     *
     * @param  list<ContentRule>  $rules
     * @return array<string, string|HtmlString>
     */
    public static function rules(array $rules): array
    {
        return collect($rules)->mapWithKeys(static fn (ContentRule $rule): array => [$rule->value => $rule->isReady() ? $rule->label() : new HtmlString(
            '<span class="text-gray-400 dark:text-gray-500">'.e($rule->label()).'</span> '
            .'<span class="ms-1 rounded bg-gray-100 px-1.5 py-0.5 text-xs text-gray-500 dark:bg-gray-800 dark:text-gray-400">'.e(__('ai.texts.soon')).'</span>',
        )])->all();
    }

    /**
     * @param  list<ContentRule>  $rules
     * @return array<string, string>
     */
    public static function hints(array $rules): array
    {
        return collect($rules)->mapWithKeys(static fn (ContentRule $rule): array => [$rule->value => $rule->hint()])->all();
    }

    /** @return array<string, string> languages of the shop */
    public static function languages(): array
    {
        $locales = app(ContentLocaleResolver::class)->enabled(self::workspace());

        return array_combine($locales, array_map(static fn (string $locale): string => __('ai.language.'.$locale), $locales));
    }

    /** @param list<int> $ids */
    private static function plan(array $ids, TextLaunch $launch, string $agreement): HtmlString
    {
        $lines = [];
        if (count($ids) > TextWork::MAX_PRODUCTS) {
            $lines[] = __('ai.texts.plan.too_many', ['max' => TextWork::MAX_PRODUCTS]);
        }
        if (array_intersect($launch->rules, ContentRule::textValues()) !== []) {
            $plan = app(TextWork::class)->plan(self::workspace(), $ids, $launch);
            $lines = [...$lines, ...match (true) {
                $plan->failure !== null => [$plan->failure->message()],
                $plan->withTexts === 0 => [__('ai.texts.plan.nothing')],
                default => array_filter([
                    __('ai.texts.plan.texts', ['texts' => $plan->texts, 'products' => $plan->withTexts, 'all' => $plan->products]),
                    $plan->onlyTitle > 0 ? __('ai.texts.plan.only_title', ['count' => $plan->onlyTitle]) : null,
                    $plan->withTexts < $plan->products ? __('ai.texts.plan.complete', ['count' => $plan->products - $plan->withTexts]) : null,
                    __('ai.texts.plan.cost', ['cost' => AiCost::shown($plan->costUsd)]),
                    $plan->isWithin($agreement) ? null : __('ai.texts.plan.changed'),
                ]),
            }];
        }

        return new HtmlString('<div class="space-y-1 text-sm">'.implode('', array_map(static fn (string $line): string => '<p>'.e($line).'</p>', $lines)).'</div>');
    }

    /**
     * @param  list<int>  $ids
     * @param  array<string, mixed>  $data
     */
    private static function start(array $ids, array $data, Action $action): void
    {
        $user = auth()->user();
        abort_unless($user instanceof User && BuyerVoiceActions::isAllowed(), 403);
        $launch = TextLaunch::from([...$data, 'by_rules' => $data['by_rules'] ?? false]);
        $work = app(TextWork::class);

        $plan = array_intersect($launch->rules, ContentRule::textValues()) === [] ? null : $work->plan(self::workspace(), $ids, $launch);
        if ($plan !== null && ! $plan->isWithin((string) ($data['plan'] ?? ''))) {
            Notification::make()->warning()->title(__('ai.texts.plan.changed'))->send();
            $action->halt();
        }
        if ($launch->has(ContentRule::BuyerVoice)) {
            BuyerVoiceActions::start(self::forBuyers($ids, $launch->byRules), $data, $action);
        }
        if ($plan === null) {
            return;
        }
        $run = $work->start(self::workspace(), $user, $ids, $launch, (string) ($data['plan'] ?? ''));
        if ($run === null) {
            Notification::make()->warning()->title($plan->failure?->message() ?? __($plan->withTexts === 0 ? 'ai.texts.plan.nothing' : 'ai.texts.plan.changed'))->send();

            return;
        }
        Notification::make()->success()->title(__('ai.texts.started', ['count' => $run->products]))
            ->body(__('ai.texts.started_hint'))
            ->actions([Action::make('review')->label(__('ai.texts.actions.review'))->url(ProductResource::getUrl('texts'))])
            ->send();
    }

    /** @return array<string, mixed> what is chosen in the window now */
    private static function chosen(Get $get, bool $many): array
    {
        return [
            'rules' => $get('rules'), 'languages' => $get('languages'), 'channel' => $get('channel'),
            'with_filled' => $get('with_filled'), 'by_rules' => $many && $get('by_rules'),
        ];
    }

    /**
     * The texts and the highest cost the window shows, so they are what the person agrees to.
     *
     * @param  list<int>  $ids
     * @param  array<string, mixed>  $data
     */
    private static function agreement(array $ids, array $data): string
    {
        return app(TextWork::class)->plan(self::workspace(), $ids, TextLaunch::from($data))->agreement();
    }

    /**
     * @param  list<int>  $ids
     * @return array{agreed: string, what: string}
     */
    private static function reviews(array $ids, bool $byRules): array
    {
        return BuyerVoiceActions::answers(BuyerVoicePlan::of(self::workspace(), self::forBuyers($ids, $byRules)));
    }

    /**
     * Products whose rules want at least one of the texts made from reviews.
     *
     * @param  list<int>  $ids
     * @return list<int>
     */
    private static function forBuyers(array $ids, bool $byRules): array
    {
        if (! $byRules) {
            return $ids;
        }
        $rules = app(TextRules::class)->for(self::workspace(), Product::query()->whereKey($ids)->get(['id', 'brand_id', 'category_id']));

        return array_values(array_filter($ids, static fn (int $id): bool => ($rules[$id][ContentRule::BuyerSummary->value]->isOn ?? false) || ($rules[$id][ContentRule::Faq->value]->isOn ?? false)));
    }

    private static function settingsLink(): string
    {
        return ManageTexts::canAccess()
            ? '<a class="text-primary-600 underline dark:text-primary-400" href="'.e(ManageTexts::getUrl()).'">'.e(__('ai.texts.actions.settings')).'</a>'
            : '';
    }

    private static function workspace(): Workspace
    {
        return app(WorkspaceContext::class)->current();
    }
}
