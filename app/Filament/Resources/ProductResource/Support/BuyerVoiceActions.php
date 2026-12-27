<?php

namespace App\Filament\Resources\ProductResource\Support;

use App\Models\Product;
use App\Models\User;
use App\Services\Ai\BuyerVoice\BuyerVoiceAnalyst;
use App\Services\Ai\BuyerVoice\BuyerVoiceCollector;
use App\Services\Ai\BuyerVoice\BuyerVoiceReport;
use App\Services\Ai\BuyerVoice\BuyerVoiceWork;
use App\Services\Workspace\WorkspaceAuthorization;
use App\Support\Workspace\WorkspaceContext;
use App\Support\Workspace\WorkspacePermissions;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Notifications\Notification;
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
        $taken = app(BuyerVoiceWork::class)->start(app(WorkspaceContext::class)->current(), $productIds);

        Notification::make()->title(__('buyer_voice.started', ['count' => $taken]))->success()->send();
    }

    private static function isAllowed(): bool
    {
        $actor = auth()->user();

        return $actor instanceof User && app(WorkspaceAuthorization::class)
            ->allows($actor, app(WorkspaceContext::class)->current(), WorkspacePermissions::MANAGE_PRODUCTS);
    }
}
