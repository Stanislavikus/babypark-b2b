<?php

namespace App\Support\Fields;

use App\Enums\AttributeScope;
use App\Models\FieldDefinition;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Workspace\WorkspaceAuthorization;
use App\Support\Platform\PlatformAdminAuthorization;
use App\Support\Workspace\WorkspacePermissions;
use Illuminate\Auth\Access\AuthorizationException;

final class FieldDefinitionGovernance
{
    public function __construct(private readonly WorkspaceAuthorization $authorization) {}

    /**
     * Transitional platform-owner gate (User.role). Replace with a dedicated
     * platform-owner identity before the first external customer — not company Admin.
     */
    public static function isPlatformOwner(User $user): bool
    {
        return PlatformAdminAuthorization::canManage($user);
    }

    /**
     * @return list<AttributeScope>
     */
    public function creatableScopes(User $user, Workspace $workspace): array
    {
        $scopes = [];

        if (self::isPlatformOwner($user)) {
            $scopes[] = AttributeScope::PlatformLibrary;
            $scopes[] = AttributeScope::WorkspaceCustom;
        } elseif ($this->authorization->allows($user, $workspace, WorkspacePermissions::MANAGE_PRODUCT_STRUCTURE)) {
            $scopes[] = AttributeScope::WorkspaceCustom;
        }

        return $scopes;
    }

    public function canEdit(User $user, Workspace $workspace, FieldDefinition $definition): bool
    {
        if ($definition->scope === AttributeScope::System) {
            return false;
        }

        if ($definition->scope === AttributeScope::PlatformLibrary) {
            return $definition->workspace_id === null && self::isPlatformOwner($user);
        }

        if ($definition->scope === AttributeScope::WorkspaceCustom) {
            if ($definition->workspace_id === null || (string) $definition->workspace_id !== (string) $workspace->id) {
                return false;
            }

            return self::isPlatformOwner($user)
                || $this->authorization->allows($user, $workspace, WorkspacePermissions::MANAGE_PRODUCT_STRUCTURE);
        }

        return false;
    }

    public function canArchive(User $user, Workspace $workspace, FieldDefinition $definition): bool
    {
        return $this->canEdit($user, $workspace, $definition);
    }

    public function assertCreatableScope(User $user, Workspace $workspace, AttributeScope $scope): void
    {
        if ($scope === AttributeScope::System) {
            throw new AuthorizationException('This action is unauthorized.');
        }

        if (! in_array($scope, $this->creatableScopes($user, $workspace), true)) {
            throw new AuthorizationException('This action is unauthorized.');
        }
    }
}
