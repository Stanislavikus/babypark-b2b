<?php

namespace App\Filament\Pages\Sync\Concerns;

use App\Filament\Pages\Sync\ManageAdobeProductsExportSetup;
use App\Filament\Pages\Sync\ManageAdobeStructure;

trait ResolvesMagentoWorkbenchTabAccess
{
    protected function resolveMagentoWorkbenchTabAccess(string $accountId): void
    {
        $this->canAccessWorkbenchSetup = ManageAdobeProductsExportSetup::canAccess();
        $this->canAccessWorkbenchStructure = ManageAdobeStructure::canAccess(['account' => $accountId]);
    }
}
