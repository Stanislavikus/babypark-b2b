<?php

namespace App\Filament\Resources\ProductResource\Support;

use App\Enums\LocalizedProductField;
use App\Livewire\BuyerVoice\BuyerFaqPanel;
use App\Livewire\BuyerVoice\BuyerSummaryPanel;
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
use Illuminate\Support\Collection;

/** Reviews of buyers for one product and for the chosen ones. Both start the same work. */
final class BuyerVoiceActions
{
    public static function one(Product $product): Action
    {
        $work = BuyerVoiceQuestions::query()->where('product_id', $product->getKey())->first();

        return self::launch(
            Action::make('buyer_voice')
                ->label(__($work === null ? 'buyer_voice.actions.find' : 'buyer_voice.actions.again'))
                ->color($work === null ? 'primary' : 'gray')
                ->disabled((bool) $work?->is_waiting),
            static fn (): array => [(int) $product->getKey()],
        )->action(static fn (array $data) => self::start([(int) $product->getKey()], $data));
    }

    /** The panel of one text: what waits for a decision, what is ready and why. */
    public static function panel(Product $product, LocalizedProductField $field): Action
    {
        $isFaq = $field === LocalizedProductField::Faq;

        return Action::make($isFaq ? 'buyer_faq_panel' : 'buyer_summary_panel')
            ->label(__('buyer_voice.texts.'.$field->value))
            // Opened from its row in the card.
            ->extraAttributes(['class' => 'hidden'])
            ->visible(self::isAllowed(...))
            ->slideOver()
            ->modalWidth(Width::TwoExtraLarge)
            ->modalHeading(__('buyer_voice.texts.'.$field->value))
            ->modalDescription($product->name)
            ->modalContent(static fn () => view('filament.products.buyer-voice-panel', ['component' => $isFaq ? BuyerFaqPanel::class : BuyerSummaryPanel::class, 'productId' => (int) $product->getKey()]))
            ->modalSubmitAction(false)
            ->modalCancelActionLabel(__('buyer_voice.panel.close'));
    }

    /** The two texts for buyers in every language of the shop. */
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
                $texts = [];
                foreach (BuyerVoiceTexts::FIELDS as $field) {
                    $texts[$field->value] = $product->fresh()->{$field->translationsColumn()};
                }

                // What the person saw: an analysis may write a text while the window is open.
                return [...$texts, 'before' => json_encode($texts, JSON_THROW_ON_ERROR)];
            })
            ->schema(static fn (): array => [
                Hidden::make('before'),
                Tabs::make('languages')->tabs(array_map(
                    static fn (string $locale): Tab => Tab::make(mb_strtoupper($locale))->schema(array_map(
                        static fn (LocalizedProductField $field): RichEditor => RichEditor::make($field->value.'.'.$locale)
                            ->label(__('buyer_voice.texts.'.$field->value))
                            ->toolbarButtons([['bold', 'italic', 'h3', 'bulletList', 'orderedList', 'link', 'undo', 'redo']]),
                        BuyerVoiceTexts::FIELDS,
                    )),
                    app(ContentLocaleResolver::class)->enabled((string) $product->workspace_id),
                )),
            ])
            ->action(static function (array $data) use ($product): void {
                abort_unless(self::isAllowed(), 403);
                app(BuyerVoiceTexts::class)->edit($product, json_decode((string) $data['before'], true) ?: [], $data, auth()->user());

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
            ->action(static fn (Collection $records, array $data) => self::start($chosen($records), $data));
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
                    Radio::make('what')->hiddenLabel()->required()
                        ->options([
                            'collected' => __('buyer_voice.launch.only_collected', ['count' => $plan->collected]),
                            'all' => __('buyer_voice.launch.all', ['count' => $plan->models]),
                        ])
                        ->descriptions(array_map(
                            static fn (?string $cost): string => match (true) {
                                $cost === null => __('buyer_voice.no_ai_model'),
                                (float) $cost === 0.0 => __('buyer_voice.launch.free'),
                                default => __('buyer_voice.launch.at_most', ['cost' => BuyerVoicePlan::dollars($cost)]),
                            },
                            ['collected' => $plan->costOfCollected, 'all' => $plan->cost],
                        ))
                        // With nothing new the two are the same; with nothing collected only the paid one is left.
                        ->default('collected')
                        ->visible($plan->collected > 0 && $plan->collected < $plan->models),
                ];
            });
    }

    /**
     * @param  list<int>  $productIds
     * @param  array<string, mixed>  $data
     */
    private static function start(array $productIds, array $data): void
    {
        abort_unless(self::isAllowed(), 403);
        $workspace = app(WorkspaceContext::class)->current();
        if (($data['what'] ?? 'all') === 'collected') {
            $productIds = BuyerVoicePlan::of($workspace, $productIds)->collectedProducts;
        }
        $taken = 0;
        // One job takes a limited number of products, so a long list goes in portions.
        foreach (array_chunk($productIds, BuyerVoiceWork::MAX_PRODUCTS) as $portion) {
            $taken += app(BuyerVoiceWork::class)->start($workspace, $portion, auth()->user());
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
