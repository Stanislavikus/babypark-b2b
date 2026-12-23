<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;

/** The only way to change platform owners: no screen of a workspace may grant this access. */
class SetPlatformOwner extends Command
{
    protected $signature = 'platform:owner {email : E-mail of an active staff user} {--revoke : Take the access away}';

    protected $description = 'Give a staff user the platform owner access or take it away';

    public function handle(): int
    {
        $user = User::query()->where('email', $this->argument('email'))->whereNull('customer_id')->first();

        if ($user === null || ! $user->is_active) {
            $this->error('No active staff user with this e-mail.');

            return self::FAILURE;
        }

        $grant = ! $this->option('revoke');
        $anotherOwnerExists = User::query()
            ->where('is_platform_owner', true)
            ->where('is_active', true)
            ->whereKeyNot($user->getKey())
            ->exists();

        if (! $grant && ! $anotherOwnerExists) {
            $this->error('The last platform owner cannot be removed.');

            return self::FAILURE;
        }

        $user->forceFill(['is_platform_owner' => $grant])->save();
        $this->info($grant ? 'Granted.' : 'Revoked.');

        return self::SUCCESS;
    }
}
