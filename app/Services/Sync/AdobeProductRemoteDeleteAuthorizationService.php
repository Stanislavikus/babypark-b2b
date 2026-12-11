<?php

namespace App\Services\Sync;

use App\Models\User;
use App\Models\Workspace;
use App\Services\Workspace\WorkspaceAuthorization;
use App\Support\Workspace\WorkspacePermissions;

final class AdobeProductRemoteDeleteAuthorizationService
{
    public function __construct(
        private readonly WorkspaceAuthorization $workspaceAuthorization,
        private readonly AdobeProductsExportLiveAuthorizationService $liveAuthorization,
    ) {}

    public function canExecute(User $actor, Workspace $workspace, string $connectorAccountId): bool
    {
        // Merchant staff users have no customer_id and are the only users that can be workspace
        // members (see WorkspaceMembership::belongs). Customer-linked B2B buyer users must never
        // run remote Magento delete/disable.
        if ($actor->customer_id !== null) {
            return false;
        }

        if (! $this->workspaceAuthorization->allows($actor, $workspace, WorkspacePermissions::MANAGE_WORKSPACE_ACCESS)) {
            return false;
        }

        return $this->liveAuthorization->isEligibleLiveTarget($actor, $workspace, $connectorAccountId);
    }
}
