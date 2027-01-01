<?php

namespace App\Filament\Pages\Sync\Concerns;

use App\Filament\Pages\Sync\ManageAdobeProductsExportSetup;
use App\Filament\Pages\Sync\ManageAdobeStructure;
use App\Filament\Pages\Sync\ManageSyncFieldMappings;
use App\Models\ConnectorAccount;
use App\Services\Sync\MagentoWorkbenchProductsSyncConfigurationResolver;

trait ResolvesMagentoWorkbenchTabAccess
{
    public bool $canAccessWorkbenchSetup = false;

    public bool $canAccessWorkbenchStructure = false;

    public bool $canAccessWorkbenchAttributes = false;

    public ?string $workbenchAttributesUrl = null;

    protected function resolveMagentoWorkbenchTabAccess(string $accountId): void
    {
        $this->canAccessWorkbenchSetup = ManageAdobeProductsExportSetup::canAccess();
        $this->canAccessWorkbenchStructure = ManageAdobeStructure::canAccess(['account' => $accountId]);

        $account = ConnectorAccount::withoutWorkspaceScope()->find($accountId);
        $resolver = app(MagentoWorkbenchProductsSyncConfigurationResolver::class);

        $this->canAccessWorkbenchAttributes = ManageSyncFieldMappings::canAccess()
            && $account !== null
            && $resolver->canAccessAttributesTab($account);

        if ($this->canAccessWorkbenchAttributes && $account !== null) {
            $configurationId = $resolver->resolveOptionalConfigurationId($account);

            $this->workbenchAttributesUrl = $configurationId === null
                ? null
                : ManageSyncFieldMappings::getUrl([
                    'account' => $accountId,
                    'configuration' => $configurationId,
                ]);
        } else {
            $this->workbenchAttributesUrl = null;
        }
    }
}
