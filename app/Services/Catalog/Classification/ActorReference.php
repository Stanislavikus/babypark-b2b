<?php

namespace App\Services\Catalog\Classification;

use App\Models\User;
use Ramsey\Uuid\Uuid;

/** A person as other systems see them: always the same, says neither the name nor the address nor the role. */
final class ActorReference
{
    public static function of(string $workspaceId, ?User $user): ?string
    {
        return $user === null ? null : Uuid::uuid5($workspaceId, 'user:'.$user->getKey())->toString();
    }
}
