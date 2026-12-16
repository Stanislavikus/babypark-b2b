<?php

namespace App\Support;

use Filament\View\PanelsRenderHook;

class FilamentTableToolbar
{
    /** Applied to every Filament table root via Table::configureUsing (UX-1 sticky chrome). */
    public const STICKY_CHROME_TABLE_CLASS = 'bp-ta-sticky-chrome-table';

    public static function stylesRenderHook(): \Closure
    {
        return fn (): string => '<style>'
            .file_get_contents(resource_path('css/design-tokens.css'))
            .'</style>'
            .view('filament.partials.table-toolbar-overrides')->render();
    }

    public static function stylesHookName(): string
    {
        return PanelsRenderHook::STYLES_AFTER;
    }
}
