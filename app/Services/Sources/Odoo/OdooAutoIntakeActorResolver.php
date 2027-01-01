<?php

namespace App\Services\Sources\Odoo;

use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceUser;
use App\Support\Connectors\ConnectorAuthorization;

final class OdooAutoIntakeActorResolver
{
    public function __construct(
        private readonly ConnectorAuthorization $connectorAuthorization,
    ) {}

    public function resolveCanManageActor(Workspace $workspace): ?User
    {
        $memberships = WorkspaceUser::query()
            ->where('workspace_id', $workspace->id)
            ->where('is_active', true)
            ->orderBy('id')
            ->with('user')
            ->get();

        foreach ($memberships as $membership) {
            $user = $membership->user;

            if ($user === null || ! $user->is_active) {
                continue;
            }

            if ($this->connectorAuthorization->canManage($user, $workspace)) {
                return $user;
            }
        }

        return null;
    }
}
