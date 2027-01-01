<?php

namespace App\Support\Platform;

use App\Models\User;

/**
 * Platform owner access. It is separate from workspace roles: an administrator of a company is not an owner of the
 * platform. Granted only with `php artisan platform:owner`.
 */
final class PlatformAdminAuthorization
{
    public static function canManage(User $user): bool
    {
        return $user->is_active && $user->is_platform_owner;
    }
}
