<?php

namespace App\Services\RemoteCatalog\Import;

use App\Models\User;
use App\Models\Workspace;
use App\Services\Sync\EntityTrust\AdobeProductEntityTrustAuthorizationService;
use App\Services\Workspace\WorkspaceAuthorization;
use App\Support\Workspace\WorkspacePermissions;
use Illuminate\Auth\Access\AuthorizationException;

final class RemoteCatalogImportAuthorization
{
    public function __construct(
        private readonly WorkspaceAuthorization $workspaceAuthorization,
        private readonly AdobeProductEntityTrustAuthorizationService $entityTrustAuthorization,
    ) {}

    public function canImport(User $actor, Workspace $workspace): bool
    {
        return $this->workspaceAuthorization->allows($actor, $workspace, WorkspacePermissions::MANAGE_PRODUCTS)
            && $this->entityTrustAuthorization->canReviewOrConfirm($actor, $workspace);
    }

    public function assertCanImport(User $actor, Workspace $workspace): void
    {
        if (! $this->workspaceAuthorization->allows($actor, $workspace, WorkspacePermissions::MANAGE_PRODUCTS)) {
            throw new AuthorizationException('This action is unauthorized.');
        }

        $this->entityTrustAuthorization->assertReviewOrConfirm($actor, $workspace);
    }
}
