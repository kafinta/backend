<?php

namespace Tests\Feature;

use App\Models\AdminAuditLog;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Seller;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class AdminAccessAndStaffTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
    }

    private function makeUser(string $roleSlug, ?string $email = null): User
    {
        $user = User::create([
            'username' => 'u_' . uniqid(),
            'email' => $email ?? 'u_' . uniqid() . '@example.com',
            'password' => Hash::make('Password1!'),
        ]);
        $user->forceFill(['email_verified_at' => now(), 'is_active' => true])->save();
        $user->roles()->attach(Role::where('slug', $roleSlug)->firstOrFail()->id);
        return $user;
    }

    public function test_staff_invitation_accept_enables_2fa_and_grants_only_assigned_permissions(): void
    {
        Mail::fake();
        $admin = $this->makeUser('admin');
        $sellerUser = $this->makeUser('seller');
        $seller = Seller::create([
            'user_id' => $sellerUser->id,
            'business_name' => 'Studio',
            'business_address' => '1 Road',
            'phone_number' => '+2348012345678',
            'kyc_status' => 'pending',
        ]);

        // Invite staff with only kyc.review
        $inviteRes = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/admin/staff/invitations', [
                'name' => 'Alice Support',
                'email' => 'alice@kafinta.test',
                'permissions' => ['kyc.review'],
            ])
            ->assertStatus(201)
            ->assertJsonStructure(['data' => ['invitation', 'invite_url']]);

        parse_str((string) parse_url($inviteRes->json('data.invite_url'), PHP_URL_QUERY), $query);
        $token = $query['token'] ?? '';
        $this->assertNotEmpty($token);

        // Accept invitation -> creates staff user with mandatory 2FA + recovery codes
        $acceptRes = $this->postJson('/api/auth/invitations/accept', [
            'token' => $token,
            'username' => 'alice_staff',
            'password' => 'StrongPass1!',
            'password_confirmation' => 'StrongPass1!',
        ])
            ->assertStatus(201)
            ->assertJsonPath('data.user.roles.0', 'staff')
            ->assertJsonPath('data.user.two_factor_enabled', true)
            ->assertJsonPath('data.user.permissions.0', 'kyc.review');

        $this->assertCount(8, $acceptRes->json('data.recovery_codes'));

        // Reusing accepted token fails
        $this->postJson('/api/auth/invitations/accept', [
            'token' => $token,
            'password' => 'StrongPass1!',
            'password_confirmation' => 'StrongPass1!',
        ])->assertStatus(422);

        $staff = User::where('email', 'alice@kafinta.test')->firstOrFail();

        // Staff CAN access KYC review (has kyc.review)
        $this->actingAs($staff, 'sanctum')
            ->getJson('/api/admin/kyc/pending')
            ->assertOk();

        // Staff CANNOT access refunds, staff management, or audit logs (403 + audit entry)
        $this->actingAs($staff, 'sanctum')
            ->getJson('/api/admin/refunds/pending')
            ->assertStatus(403);

        $this->actingAs($staff, 'sanctum')
            ->getJson('/api/admin/staff')
            ->assertStatus(403);

        $this->actingAs($staff, 'sanctum')
            ->getJson('/api/admin/audit-logs')
            ->assertStatus(403);

        $this->assertDatabaseHas('admin_audit_logs', [
            'actor_id' => $staff->id,
            'action' => 'authorization.denied',
            'outcome' => 'denied',
        ]);
    }

    public function test_business_admin_cannot_modify_superadmin_or_grant_unheld_permissions(): void
    {
        $superadmin = $this->makeUser('superadmin');
        $admin = $this->makeUser('admin');
        $staff = $this->makeUser('staff');

        // Remove audit.view from admin role for this test
        $auditPerm = Permission::where('slug', 'audit.view')->firstOrFail();
        $adminRole = Role::where('slug', 'admin')->firstOrFail();
        $adminRole->permissions()->detach($auditPerm->id);

        // Business admin cannot grant audit.view since they do not hold it
        $this->actingAs($admin, 'sanctum')
            ->patchJson("/api/admin/staff/{$staff->id}/access", [
                'permissions' => ['audit.view'],
            ])
            ->assertStatus(403);

        // Business admin cannot modify or deactivate superadmin
        $this->actingAs($admin, 'sanctum')
            ->patchJson("/api/admin/staff/{$superadmin->id}/access", [
                'permissions' => [],
            ])
            ->assertStatus(403);

        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/admin/staff/{$superadmin->id}/deactivate")
            ->assertStatus(403);
    }

    public function test_deactivated_staff_cannot_login_or_access_protected_routes_and_2fa_is_mandatory(): void
    {
        Mail::fake();
        $admin = $this->makeUser('admin');
        $staff = $this->makeUser('staff', 'bob@kafinta.test');
        $staff->directPermissions()->sync([
            Permission::where('slug', 'kyc.review')->firstOrFail()->id,
        ]);

        // Privileged login auto-enables 2FA and returns requires_2fa challenge
        $this->postJson('/api/user/login', [
            'email' => 'bob@kafinta.test',
            'password' => 'Password1!',
        ])
            ->assertOk()
            ->assertJsonPath('data.requires_2fa', true)
            ->assertJsonStructure(['data' => ['challenge_token']]);

        $this->assertTrue($staff->fresh()->two_factor_enabled);

        // Privileged user cannot disable 2FA
        $this->actingAs($staff, 'sanctum')
            ->postJson('/api/2fa/disable', ['password' => 'Password1!'])
            ->assertStatus(403);

        // Deactivate staff -> blocks API requests & login
        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/admin/staff/{$staff->id}/deactivate")
            ->assertOk()
            ->assertJsonPath('data.user.is_active', false);

        $this->actingAs($staff->fresh(), 'sanctum')
            ->getJson('/api/admin/kyc/pending')
            ->assertStatus(403);

        $this->postJson('/api/user/login', [
            'email' => 'bob@kafinta.test',
            'password' => 'Password1!',
        ])->assertStatus(403);

        // Reactivate restores access
        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/admin/staff/{$staff->id}/reactivate")
            ->assertOk()
            ->assertJsonPath('data.user.is_active', true);

        $this->actingAs($staff->fresh(), 'sanctum')
            ->getJson('/api/admin/kyc/pending')
            ->assertOk();

        $this->assertTrue(AdminAuditLog::where('action', 'staff.deactivated')->exists());
        $this->assertTrue(AdminAuditLog::where('action', 'staff.reactivated')->exists());
    }

    public function test_admin_bootstrap_command_creates_superadmin_with_2fa(): void
    {
        $this->artisan('admin:bootstrap', [
            '--email' => 'owner@kafinta.test',
            '--username' => 'kafinta_owner',
            '--password' => 'OwnerPass1!',
        ])->assertExitCode(0);

        $owner = User::where('email', 'owner@kafinta.test')->firstOrFail();
        $this->assertTrue($owner->isSuperAdmin());
        $this->assertTrue($owner->isActive());
        $this->assertTrue($owner->two_factor_enabled);
        $this->assertTrue($owner->hasPermission('users.manage'));
        $this->assertTrue($owner->hasPermission('audit.view'));
    }
}
