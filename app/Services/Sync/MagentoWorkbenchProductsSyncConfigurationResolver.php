<?php

namespace App\Services\Sync;

use App\Enums\SyncDataDomain;
use App\Models\ConnectorAccount;
use App\Models\SyncConfiguration;

final class MagentoWorkbenchProductsSyncConfigurationResolver
{
    public function resolveOptionalConfigurationId(ConnectorAccount $account): ?string
    {
        $configurationIds = SyncConfiguration::withoutWorkspaceScope()
            ->where('workspace_id', $account->workspace_id)
            ->where('connector_account_id', $account->id)
            ->where('data_domain', SyncDataDomain::Products)
            ->orderBy('id')
            ->pluck('id');

        if ($configurationIds->count() !== 1) {
            return null;
        }

        return (string) $configurationIds->first();
    }

    public function canAccessAttributesTab(ConnectorAccount $account): bool
    {
        return $this->resolveOptionalConfigurationId($account) !== null;
    }
}
