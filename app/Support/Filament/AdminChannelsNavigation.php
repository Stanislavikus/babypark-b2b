<?php

namespace App\Support\Filament;

use App\Filament\Pages\Sync\ManageAdobeProductsChannel;
use App\Filament\Resources\ProductResource;
use App\Models\User;
use App\Services\Sync\SyncDataSetupLandingService;
use App\Support\Workspace\WorkspaceContext;
use Filament\Navigation\NavigationItem;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;

final class AdminChannelsNavigation
{
    /**
     * @return list<NavigationItem>
     */
    public static function items(): array
    {
        if (! self::canResolveNavigation()) {
            return [];
        }

        $user = Auth::user();
        $workspace = app(WorkspaceContext::class)->current();

        if (! $user instanceof User || $workspace === null) {
            return [];
        }

        $group = __('channels.navigation.group');
        $items = [];

        if (ProductResource::getCreateAuthorizationResponse()->allowed()) {
            $items[] = NavigationItem::make(__('channels.navigation.b2b'))
                ->group($group)
                ->icon('heroicon-o-building-storefront')
                ->sort(1)
                ->url(ProductResource::getUrl('b2b'))
                ->isActiveWhen(fn (): bool => request()->routeIs('filament.admin.resources.products.b2b'));
        }

        $landingService = app(SyncDataSetupLandingService::class);

        if (! $landingService->canAccessLanding($user, $workspace)) {
            return $items;
        }

        $magentoTargets = [];
        foreach ($landingService->listLandingTargets($user, $workspace) as $target) {
            if (! $landingService->canAccessChannelTarget($user, $workspace, $target->accountId)) {
                continue;
            }

            $magentoTargets[] = $target;
        }

        $multiMagento = count($magentoTargets) > 1;
        $sort = 10;

        foreach ($magentoTargets as $target) {
            $label = $multiMagento
                ? __('channels.navigation.magento_account', ['account' => $target->accountName])
                : __('channels.navigation.magento');

            $accountId = $target->accountId;

            $items[] = NavigationItem::make($label)
                ->group($group)
                ->icon('heroicon-o-shopping-bag')
                ->sort($sort)
                ->url(ManageAdobeProductsChannel::getUrl(['account' => $accountId]))
                ->isActiveWhen(fn (): bool => self::isMagentoChannelAccountActive($accountId));

            $sort += 10;
        }

        return $items;
    }

    private static function isMagentoChannelAccountActive(string $accountId): bool
    {
        $route = request()->route();

        if ($route === null) {
            return false;
        }

        $routeAccount = $route->parameter('account');

        if (! is_string($routeAccount) || $routeAccount !== $accountId) {
            return false;
        }

        $name = (string) $route->getName();

        return str_contains($name, 'sync-data-setup')
            || str_contains($name, 'sync-mappings');
    }

    private static function canResolveNavigation(): bool
    {
        try {
            return Schema::hasTable('workspaces');
        } catch (\Throwable) {
            return false;
        }
    }
}
