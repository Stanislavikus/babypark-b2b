<?php

namespace App\Filament\Pages;

use App\Support\Filament\AdminChannelsNavigation;
use Filament\Facades\Filament;
use Filament\Pages\Page;

/**
 * Mount-time registrar for dynamic «Канали» navigation items (no merchant route).
 */
class AdminChannelsNavigationRegistrar extends Page
{
    protected static bool $isDiscovered = false;

    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $slug = null;

    protected string $view = 'filament.pages.admin-channels-navigation-registrar';

    public static function registerNavigationItems(): void
    {
        Filament::getCurrentPanel()?->navigationItems(AdminChannelsNavigation::items());
    }

    public static function canAccess(array $parameters = []): bool
    {
        return false;
    }
}
