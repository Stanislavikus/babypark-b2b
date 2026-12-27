<?php

namespace App\Filament\Resources\ProductResource\Support;

use App\Enums\LocalizedProductField;
use App\Models\Product;
use App\Models\User;
use App\Services\Ai\BuyerVoice\BuyerVoiceAnalyst;
use App\Services\Ai\BuyerVoice\BuyerVoiceCollector;
use App\Services\Ai\BuyerVoice\BuyerVoiceReport;
use App\Services\Ai\BuyerVoice\BuyerVoiceTexts;
use App\Services\Ai\BuyerVoice\BuyerVoiceWork;
use App\Services\Localization\ContentLocaleResolver;
use App\Services\Workspace\WorkspaceAuthorization;
use App\Support\Workspace\WorkspaceContext;
use App\Support\Workspace\WorkspacePermissions;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\RichEditor;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Support\Enums\Width;
use Illuminate\Support\Collection;

/** Reviews of buyers for one product and for the chosen ones. Both start the same work. */
final class BuyerVoiceActions
{
    public static function one(Product $product): Action
    {
        $workspace = app(WorkspaceContext::class)->current();
        $report = BuyerVoiceReport::of($workspace, (int) $product->getKey());

        return Action::make('buyer_voice')
            ->label(__($report->work === null ? 'buyer_voice.actions.find' : 'buyer_voice.actions.again'))
            ->icon('heroicon-o-chat-bubble-left-right')
            ->visible(self::isAllowed(...))
            ->color($report->work === null ? 'primary' : 'gray')
            ->disabled($report->isWaiting())
            ->requiresConfirmation()
            ->modalHeading(__('buyer_voice.actions.find'))
            ->modalDescription(fn (): string => self::description(1))
            ->action(static fn () => self::start([(int) $product->getKey()]));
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
        return BulkAction::make('buyer_voice')
            ->label(__('buyer_voice.actions.find'))
            ->icon('heroicon-o-chat-bubble-left-right')
            ->visible(self::isAllowed(...))
            ->requiresConfirmation()
            ->modalHeading(__('buyer_voice.actions.find'))
            ->modalDescription(static fn (Collection $records): string => self::description(min($records->count(), BuyerVoiceWork::MAX_PRODUCTS)))
            ->deselectRecordsAfterCompletion()
            ->action(static fn (Collection $records) => self::start(array_map(intval(...), $records->modelKeys())));
    }

    private static function description(int $products): string
    {
        $analysis = app(BuyerVoiceAnalyst::class)->estimate(app(WorkspaceContext::class)->current());
        if ($analysis === null) {
            return __('buyer_voice.no_ai_model');
        }

        return __('buyer_voice.confirm', [
            'products' => $products,
            'max' => BuyerVoiceWork::MAX_PRODUCTS,
            'cost' => number_format((float) bcadd(BuyerVoiceCollector::estimate($products), bcmul($analysis, (string) $products, 6), 6), 2, '.', ''),
        ]);
    }

    /** @param list<int> $productIds */
    private static function start(array $productIds): void
    {
        abort_unless(self::isAllowed(), 403);
        $taken = app(BuyerVoiceWork::class)->start(app(WorkspaceContext::class)->current(), $productIds, auth()->user());

        Notification::make()->title(__('buyer_voice.started', ['count' => $taken]))->success()->send();
    }

    private static function isAllowed(): bool
    {
        $actor = auth()->user();

        return $actor instanceof User && app(WorkspaceAuthorization::class)
            ->allows($actor, app(WorkspaceContext::class)->current(), WorkspacePermissions::MANAGE_PRODUCTS);
    }
}
