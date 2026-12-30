<?php

namespace App\Filament\Resources\ProductResource\Support;

use App\Enums\BuyerVoiceState;
use App\Enums\BuyerVoiceStep;
use App\Enums\LocalizedProductField;
use App\Models\BuyerVoiceInsight;
use App\Models\BuyerVoiceLookup;
use App\Models\BuyerVoiceQuestions;
use App\Models\Product;
use App\Models\User;
use App\Services\Ai\BuyerVoice\BuyerVoicePlan;
use App\Services\Ai\BuyerVoice\BuyerVoiceTexts;
use App\Services\Ai\BuyerVoice\BuyerVoiceWork;
use App\Services\Ai\BuyerVoice\ReviewSettings;
use App\Services\Localization\ContentLocaleResolver;
use App\Services\Workspace\WorkspaceAuthorization;
use App\Support\Workspace\WorkspaceContext;
use App\Support\Workspace\WorkspacePermissions;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\RichEditor;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\View;
use Filament\Support\Enums\Width;
use Filament\Tables\Filters\SelectFilter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Livewire\Component;

/** Reviews of buyers for one product and for the chosen ones. Both start the same work. */
final class BuyerVoiceActions
{
    /** Other cards named in the window; the rest is a number. */
    private const NAMED = 10;

    public static function one(Product $product): Action
    {
        $work = BuyerVoiceQuestions::query()->where('product_id', $product->getKey())->first();

        return self::launch(
            Action::make('buyer_voice')
                ->label(__($work === null ? 'buyer_voice.actions.find' : 'buyer_voice.actions.again'))
                ->color('gray')
                ->disabled((bool) $work?->is_waiting),
            static fn (): array => [(int) $product->getKey()],
        )->action(static function (array $data, Component $livewire, Action $action) use ($product): void {
            self::start([(int) $product->getKey()], $data, $action);
            $livewire->dispatch('buyer-voice-changed');
        });
    }

    /** The whole summary in the words of a person, in every language of the shop. Questions are changed one by one in their list. */
    public static function texts(Product $product): Action
    {
        return Action::make('buyer_texts')
            ->label(__('buyer_voice.texts.edit'))
            ->icon('heroicon-o-pencil-square')
            ->color('gray')
            ->visible(self::isAllowed(...))
            ->modalHeading(__('buyer_voice.texts.title'))
            ->modalDescription(__('buyer_voice.texts.description'))
            ->modalWidth(Width::FiveExtraLarge)
            ->modalSubmitActionLabel(__('buyer_voice.texts.save'))
            ->fillForm(static function () use ($product): array {
                $field = LocalizedProductField::BuyerSummary;
                $texts = [$field->value => $product->fresh()->{$field->translationsColumn()}];

                // What the person saw: an analysis may write a text while the window is open.
                return [...$texts, 'before' => json_encode($texts, JSON_THROW_ON_ERROR)];
            })
            ->schema(static fn (): array => [
                Hidden::make('before'),
                Tabs::make('languages')->tabs(array_map(
                    static fn (string $locale): Tab => Tab::make(mb_strtoupper($locale))->schema([
                        RichEditor::make(LocalizedProductField::BuyerSummary->value.'.'.$locale)
                            ->hiddenLabel()
                            ->toolbarButtons([['bold', 'italic', 'h3', 'bulletList', 'orderedList', 'link', 'undo', 'redo']]),
                    ]),
                    app(ContentLocaleResolver::class)->enabled((string) $product->workspace_id),
                )),
            ])
            ->action(static function (array $data, Component $livewire) use ($product): void {
                abort_unless(self::isAllowed(), 403);
                $summary = LocalizedProductField::BuyerSummary->value;
                app(BuyerVoiceTexts::class)->edit($product, json_decode((string) $data['before'], true) ?: [], [$summary => $data[$summary] ?? []], auth()->user());
                $livewire->dispatch('buyer-voice-changed');

                Notification::make()->title(__('buyer_voice.texts.saved'))->success()->send();
            });
    }

    public static function bulk(): BulkAction
    {
        $chosen = static fn (Collection $records): array => array_map(intval(...), $records->modelKeys());

        return self::launch(
            BulkAction::make('buyer_voice')->label(__('buyer_voice.launch.title')),
            static fn (BulkAction $action): array => $chosen($action->getSelectedRecords()),
        )
            ->deselectRecordsAfterCompletion()
            ->action(static fn (Collection $records, array $data, BulkAction $action) => self::start($chosen($records), $data, $action));
    }

    /** The third step on its own: ready texts of many products go into their cards. Nothing is paid and nothing leaves the platform. */
    public static function accept(): BulkAction
    {
        return BulkAction::make('buyer_voice_accept')
            ->label(__('buyer_voice.accept_many.title'))
            ->icon('heroicon-o-check')
            ->visible(self::isAllowed(...))
            ->modalHeading(__('buyer_voice.accept_many.title'))
            ->modalDescription(__('buyer_voice.accept_many.about'))
            ->modalWidth(Width::Large)
            ->modalSubmitActionLabel(__('buyer_voice.accept_many.submit'))
            ->schema(static function (BulkAction $action): array {
                $chosen = array_map(intval(...), $action->getSelectedRecords()->modelKeys());
                $cards = self::cards($chosen);
                $others = array_values(array_diff(array_keys($cards), $chosen));

                return [
                    // What the person has seen: other cards are not changed without another look.
                    Hidden::make('agreed')->default(self::mark($cards)),
                    View::make('filament.products.buyer-voice-accept')->viewData([
                        'cards' => count($cards),
                        'chosen' => count($chosen),
                        'others' => Product::query()->whereKey($others)->orderBy('name')->limit(self::NAMED)->pluck('name', 'id')->all(),
                        'count' => count($others),
                    ]),
                ];
            })
            ->deselectRecordsAfterCompletion()
            ->action(static function (Collection $records, array $data, BulkAction $action): void {
                abort_unless(self::isAllowed(), 403);
                $cards = self::cards(array_map(intval(...), $records->modelKeys()));
                if (self::mark($cards) !== ($data['agreed'] ?? null)) {
                    Notification::make()->title(__('buyer_voice.accept_many.changed'))->warning()->send();
                    $action->halt();
                }
                $changed = app(BuyerVoiceTexts::class)->acceptMany(app(WorkspaceContext::class)->current(), $cards, auth()->user());

                Notification::make()->title(__('buyer_voice.accept_many.done', ['count' => $changed]))->success()->send();
            });
    }

    /**
     * @param  list<int>  $productIds
     * @return array<int, list<LocalizedProductField>>
     */
    private static function cards(array $productIds): array
    {
        return app(BuyerVoiceTexts::class)->preview(app(WorkspaceContext::class)->current(), $productIds, auth()->user());
    }

    /** @param array<int, list<LocalizedProductField>> $cards */
    private static function mark(array $cards): string
    {
        ksort($cards);

        return json_encode($cards, JSON_THROW_ON_ERROR);
    }

    /** How far the products of the list have come. */
    public static function filter(): SelectFilter
    {
        return SelectFilter::make('buyer_voice')
            ->label(__('buyer_voice.filter.label'))
            ->options(array_map(__(...), [
                'none' => 'buyer_voice.filter.none',
                'waiting' => 'buyer_voice.filter.waiting',
                'collected' => 'buyer_voice.filter.collected',
                'analysed' => 'buyer_voice.filter.analysed',
                'nothing' => 'buyer_voice.filter.nothing',
            ]))
            ->query(static function (Builder $query, array $data): Builder {
                $workspace = app(WorkspaceContext::class)->id();
                $work = BuyerVoiceQuestions::withoutWorkspaceScope()->select('product_id')->where('workspace_id', $workspace);
                $found = BuyerVoiceLookup::withoutWorkspaceScope()->select('model_key')->where('workspace_id', $workspace)->where('state', BuyerVoiceState::Done);
                $analysed = BuyerVoiceInsight::withoutWorkspaceScope()->select('model_key')->where('workspace_id', $workspace)->whereNotNull('themes');
                $finished = (clone $work)->where('is_waiting', false);

                return match ($data['value'] ?? null) {
                    // What was refused, for example by a limit, still has to be collected.
                    'none' => $query->whereNotIn('products.id', $work->where(static fn (Builder $query) => $query->where('is_waiting', true)
                        ->orWhereIn('model_key', $found)
                        ->orWhere(static fn (Builder $query) => $query->whereNotNull('model_key')->whereNull('failure')))),
                    'waiting' => $query->whereIn('products.id', $work->where('is_waiting', true)),
                    'collected' => $query->whereIn('products.id', $finished->whereIn('model_key', $found)->whereNotIn('model_key', $analysed)),
                    'analysed' => $query->whereIn('products.id', $finished->whereIn('model_key', $analysed)),
                    'nothing' => $query->whereIn('products.id', $finished->whereNull('failure')->whereNotNull('model_key')->whereNotIn('model_key', $found)),
                    default => $query,
                };
            });
    }

    /**
     * The window before the start: what is new, what is paid for already and the most it may cost.
     *
     * @template T of Action
     *
     * @param  T  $action
     * @param  Closure(BulkAction): list<int>  $products
     * @return T
     */
    private static function launch(Action $action, Closure $products): Action
    {
        $plan = static fn (Action $action): BuyerVoicePlan => BuyerVoicePlan::of(app(WorkspaceContext::class)->current(), $products($action));

        return $action
            ->icon('heroicon-o-chat-bubble-left-right')
            ->visible(self::isAllowed(...))
            ->modalWidth(Width::Large)
            ->modalHeading(__('buyer_voice.launch.title'))
            ->modalDescription(static fn (): string => ReviewSettings::inForce(app(WorkspaceContext::class)->current())->outside ? __('buyer_voice.launch.about') : __('buyer_voice.obstacle.outside_off'))
            ->modalSubmitActionLabel(__('buyer_voice.launch.start'))
            ->schema(static function (Action $action) use ($plan): array {
                $plan = $plan($action);

                return [
                    View::make('filament.products.buyer-voice-plan')->viewData(['plan' => $plan]),
                    // The prices this person has seen: a start that would cost more is asked again.
                    Hidden::make('agreed')->default(json_encode([
                        'signature' => $plan->signature,
                        'costs' => array_map($plan->costOf(...), [BuyerVoiceStep::Collect->value => BuyerVoiceStep::Collect, BuyerVoiceStep::Analyse->value => BuyerVoiceStep::Analyse, BuyerVoiceStep::All->value => BuyerVoiceStep::All]),
                    ], JSON_THROW_ON_ERROR)),
                    Radio::make('what')->hiddenLabel()->required()
                        ->options(array_filter([
                            'collect' => __('buyer_voice.launch.only_collect', ['count' => $plan->models - $plan->collected]),
                            'collected' => $plan->collected === 0 ? null : __('buyer_voice.launch.only_collected', ['count' => $plan->collected]),
                            'all' => __('buyer_voice.launch.all', ['count' => $plan->models]),
                        ]))
                        ->descriptions(array_map(
                            static fn (?string $cost): string => match (true) {
                                $cost === null => __('buyer_voice.no_ai_model'),
                                (float) $cost === 0.0 => __('buyer_voice.launch.free'),
                                default => __('buyer_voice.launch.at_most', ['cost' => BuyerVoicePlan::dollars($cost)]),
                            },
                            ['collect' => $plan->costOfCollecting, 'collected' => $plan->costOfCollected, 'all' => $plan->cost],
                        ))
                        // For one product a person wants its texts, for a list the cheapest step goes first.
                        ->default(match (true) {
                            $plan->collected > 0 => 'collected',
                            $plan->products === 1 => 'all',
                            default => 'collect',
                        })
                        // With nothing new only the analysis is left.
                        ->visible($plan->collected < $plan->models),
                ];
            });
    }

    /**
     * @param  list<int>  $productIds
     * @param  array<string, mixed>  $data
     */
    private static function start(array $productIds, array $data, Action $action): void
    {
        abort_unless(self::isAllowed(), 403);
        $workspace = app(WorkspaceContext::class)->current();
        $plan = BuyerVoicePlan::of($workspace, $productIds);
        $step = BuyerVoiceStep::tryFrom((string) ($data['what'] ?? '')) ?? BuyerVoiceStep::All;
        $agreed = json_decode((string) ($data['agreed'] ?? ''), true);
        $cost = $plan->costOf($step);
        if (($agreed['signature'] ?? null) !== $plan->signature || bccomp($cost ?? '0', (string) ($agreed['costs'][$step->value] ?? '0'), 6) > 0) {
            Notification::make()->title(__('buyer_voice.launch.changed'))->warning()->send();
            $action->halt();
        }
        if ($plan->models > 0 && $plan->collected === $plan->models && $step === BuyerVoiceStep::All) {
            // Nothing is left to search for.
            $step = BuyerVoiceStep::Analyse;
        }
        if ($step === BuyerVoiceStep::Analyse) {
            $productIds = $plan->collectedProducts;
        }
        if ($cost !== null && bccomp($cost, '0', 6) === 0 && $step !== BuyerVoiceStep::All) {
            $step = BuyerVoiceStep::Free;
        }
        $taken = 0;
        // One job takes a limited number of products, so a long list goes in portions.
        foreach (array_chunk($productIds, BuyerVoiceWork::MAX_PRODUCTS) as $portion) {
            $taken += app(BuyerVoiceWork::class)->start($workspace, $portion, auth()->user(), step: $step);
        }

        Notification::make()->title(__('buyer_voice.started', ['count' => $taken]))->success()->send();
    }

    private static function isAllowed(): bool
    {
        $actor = auth()->user();

        return $actor instanceof User && app(WorkspaceAuthorization::class)
            ->allows($actor, app(WorkspaceContext::class)->current(), WorkspacePermissions::MANAGE_PRODUCTS);
    }
}
