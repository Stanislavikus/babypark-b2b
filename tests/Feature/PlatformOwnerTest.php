<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\User;
use App\Support\Platform\PlatformAdminAuthorization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class PlatformOwnerTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function a_role_does_not_make_a_platform_owner_and_neither_does_mass_assignment(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $admin->update(['is_platform_owner' => true]);

        $this->assertFalse(PlatformAdminAuthorization::canManage($admin->refresh()));
    }

    #[Test]
    public function an_inactive_owner_loses_the_rights(): void
    {
        $owner = User::factory()->create(['is_platform_owner' => true]);
        $this->assertTrue(PlatformAdminAuthorization::canManage($owner));

        $owner->update(['is_active' => false]);
        $this->assertFalse(PlatformAdminAuthorization::canManage($owner));
    }

    #[Test]
    public function the_command_grants_and_revokes_but_keeps_the_last_owner(): void
    {
        $first = User::factory()->create(['is_platform_owner' => true]);
        $second = User::factory()->create();

        $this->artisan('platform:owner', ['email' => $second->email])->assertSuccessful();
        $this->assertTrue($second->refresh()->is_platform_owner);

        $this->artisan('platform:owner', ['email' => $first->email, '--revoke' => true])->assertSuccessful();
        $this->assertFalse($first->refresh()->is_platform_owner);

        $this->artisan('platform:owner', ['email' => $second->email, '--revoke' => true])->assertFailed();
        $this->assertTrue($second->refresh()->is_platform_owner);

        $this->artisan('platform:owner', ['email' => 'nobody@example.test'])->assertFailed();
    }
}
