<?php

namespace Tests\Feature;

use App\Models\School;
use App\Models\User;
use App\Services\FirebaseService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AdminAccountCreationTest extends TestCase
{
    use RefreshDatabase;

    public function test_school_admin_creates_active_school_users_with_admin_selected_password(): void
    {
        $school = School::create([
            'name' => 'Credential Workflow School',
            'subdomain' => 'credential-workflow-school',
            'max_buses' => 5,
            'is_active' => true,
            'subscription_status' => 'active',
        ]);

        $admin = User::create([
            'school_id' => $school->id,
            'name' => 'School Admin',
            'email' => 'credential-admin@example.com',
            'password' => 'password123',
            'role' => 'admin',
            'status' => 'active',
        ]);

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/admin/users', [
                'role' => 'parent',
                'name' => 'Parent User',
                'email' => 'parent-user@example.com',
                'password' => 'ParentPass123!',
                'status' => 'active',
            ])
            ->assertCreated()
            ->assertJsonPath('user.status', 'active');

        $this->assertDatabaseHas('users', [
            'email' => 'parent-user@example.com',
            'role' => 'parent',
            'status' => 'active',
        ]);

        $this->postJson('/api/login', [
            'email' => 'parent-user@example.com',
            'password' => 'ParentPass123!',
            'role' => 'parent',
        ])->assertOk()->assertJsonStructure(['access_token']);
    }

    public function test_school_admin_cannot_create_admin_accounts(): void
    {
        $school = School::create([
            'name' => 'Tenant School',
            'subdomain' => 'tenant-school',
            'max_buses' => 5,
            'is_active' => true,
            'subscription_status' => 'active',
        ]);

        $admin = User::create([
            'school_id' => $school->id,
            'name' => 'Tenant Admin',
            'email' => 'tenant-admin@example.com',
            'password' => 'password123',
            'role' => 'admin',
            'status' => 'active',
        ]);

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/admin/users', [
                'role' => 'admin',
                'name' => 'Blocked Admin',
                'email' => 'blocked-admin@example.com',
                'password' => 'password123',
                'status' => 'active',
            ])
            ->assertUnprocessable();

        $this->assertDatabaseMissing('users', [
            'email' => 'blocked-admin@example.com',
        ]);
    }

    public function test_school_admin_cannot_modify_disable_or_delete_admin_accounts(): void
    {
        $school = School::create([
            'name' => 'Tenant School',
            'subdomain' => 'tenant-school-mod',
            'max_buses' => 5,
            'is_active' => true,
            'subscription_status' => 'active',
        ]);

        $admin = User::create([
            'school_id' => $school->id,
            'name' => 'Tenant Admin',
            'email' => 'tenant-admin-mod@example.com',
            'password' => 'password123',
            'role' => 'admin',
            'status' => 'active',
        ]);

        $secondAdmin = User::create([
            'school_id' => $school->id,
            'name' => 'Second Admin',
            'email' => 'second-admin@example.com',
            'password' => 'password123',
            'role' => 'admin',
            'status' => 'active',
        ]);

        // Attempt to update admin via school admin user endpoint
        $this->actingAs($admin, 'sanctum')
            ->putJson("/api/admin/users/{$secondAdmin->id}", [
                'name' => 'Hacked Admin',
                'email' => 'hacked@example.com',
                'status' => 'disabled',
            ])
            ->assertForbidden();

        // Attempt to disable admin
        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/admin/users/{$secondAdmin->id}/disable")
            ->assertForbidden();

        // Attempt to delete admin
        $this->actingAs($admin, 'sanctum')
            ->deleteJson("/api/admin/users/{$secondAdmin->id}")
            ->assertForbidden();

        // Attempt to bulk delete admin
        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/admin/users/bulk-delete', [
                'userIds' => [$secondAdmin->id],
            ])
            ->assertForbidden();

        // Verify account remained untouched
        $this->assertSame('active', $secondAdmin->fresh()->status);
        $this->assertNull($secondAdmin->fresh()->deleted_at);
    }

    public function test_super_admin_can_create_admin_account_for_school(): void
    {
        $school = School::create([
            'name' => 'Client School',
            'subdomain' => 'client-school',
            'max_buses' => 5,
            'is_active' => true,
            'subscription_status' => 'active',
        ]);

        $superAdmin = User::create([
            'name' => 'Super Admin',
            'email' => 'super-admin@example.com',
            'password' => 'password123',
            'role' => 'super_admin',
            'status' => 'active',
        ]);

        $this->actingAs($superAdmin, 'sanctum')
            ->postJson("/api/super-admin/schools/{$school->id}/admins", [
                'school_id' => $school->id,
                'name' => 'Client Admin',
                'email' => 'client-admin@example.com',
                'password' => 'password123',
                'phone' => '+212600000000',
            ])
            ->assertCreated()
            ->assertJsonPath('admin.role', 'admin')
            ->assertJsonPath('admin.school_id', (string) $school->id);

        $this->assertDatabaseHas('users', [
            'school_id' => $school->id,
            'email' => 'client-admin@example.com',
            'role' => 'admin',
            'status' => 'invited',
        ]);

        $this->postJson('/api/login', [
            'email' => 'client-admin@example.com',
            'password' => 'password123',
            'role' => 'admin',
        ])->assertUnauthorized();
    }

    public function test_super_admin_can_list_and_update_all_admin_accounts(): void
    {
        $schoolOne = School::create([
            'name' => 'Alpha School',
            'subdomain' => 'alpha-school',
            'max_buses' => 3,
            'is_active' => true,
            'subscription_status' => 'active',
        ]);

        $schoolTwo = School::create([
            'name' => 'Beta School',
            'subdomain' => 'beta-school',
            'max_buses' => 4,
            'is_active' => true,
            'subscription_status' => 'active',
        ]);

        $superAdmin = User::create([
            'name' => 'Super Admin',
            'email' => 'super-admin@example.com',
            'password' => 'password123',
            'role' => 'super_admin',
            'status' => 'active',
        ]);

        $adminOne = User::create([
            'school_id' => $schoolOne->id,
            'name' => 'Alpha Admin',
            'email' => 'alpha-admin@example.com',
            'password' => 'password123',
            'role' => 'admin',
            'status' => 'active',
            'phone' => '+212600000001',
        ]);

        $this->mock(FirebaseService::class, function ($mock) use ($schoolOne, $adminOne) {
            $mock->shouldReceive('deactivateUserMembership')
                ->once()
                ->with($schoolOne->id, $adminOne->id, 'admin');
        });

        $adminTwo = User::create([
            'school_id' => $schoolTwo->id,
            'name' => 'Beta Admin',
            'email' => 'beta-admin@example.com',
            'password' => 'password123',
            'role' => 'admin',
            'status' => 'active',
            'phone' => '+212600000002',
        ]);

        $this->actingAs($superAdmin, 'sanctum')
            ->getJson('/api/super-admin/admins')
            ->assertOk()
            ->assertJsonCount(2, 'admins')
            ->assertJsonPath('admins.0.email', 'alpha-admin@example.com')
            ->assertJsonPath('admins.1.email', 'beta-admin@example.com');

        $this->actingAs($superAdmin, 'sanctum')
            ->putJson("/api/super-admin/admins/{$adminOne->id}", [
                'name' => 'Alpha Admin Updated',
                'email' => 'alpha-admin-updated@example.com',
                'phone' => '+212600000111',
                'password' => 'newPassword123',
                'role' => 'admin',
                'status' => 'disabled',
            ])
            ->assertOk()
            ->assertJsonPath('admin.name', 'Alpha Admin Updated')
            ->assertJsonPath('admin.email', 'alpha-admin-updated@example.com')
            ->assertJsonPath('admin.status', 'disabled');

        $this->assertDatabaseHas('users', [
            'id' => $adminOne->id,
            'name' => 'Alpha Admin Updated',
            'email' => 'alpha-admin-updated@example.com',
            'status' => 'disabled',
        ]);

        $this->assertTrue(

            password_verify('newPassword123', User::find($adminOne->id)->password)
        );
    }

    public function test_super_admin_can_generate_one_time_invite_link_for_school_admin(): void
    {
        $school = School::create([
            'name' => 'Invite Admin School',
            'subdomain' => 'invite-admin-school',
            'max_buses' => 5,
            'is_active' => true,
            'subscription_status' => 'active',
        ]);

        $superAdmin = User::create([
            'name' => 'Super Admin',
            'email' => 'super-invite@example.com',
            'password' => 'password123',
            'role' => 'super_admin',
            'status' => 'active',
        ]);

        $schoolAdmin = User::create([
            'school_id' => $school->id,
            'name' => 'New School Admin',
            'email' => 'new-school-admin@example.com',
            'password' => 'temp-random-password',
            'role' => 'admin',
            'status' => 'invited',
        ]);

        $response = $this->actingAs($superAdmin, 'sanctum')
            ->postJson("/api/super-admin/admins/{$schoolAdmin->id}/invite-link")
            ->assertOk()
            ->assertJsonStructure(['email', 'token', 'expires_in_hours']);

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'school_admin_invite_generated',
            'school_id' => $school->id,
        ]);

        $this->postJson('/api/activate-account', [
            'email' => 'new-school-admin@example.com',
            'token' => $response->json('token'),
            'password' => 'AdminChosenPass123!',
            'password_confirmation' => 'AdminChosenPass123!',
        ])->assertOk();

        $this->postJson('/api/login', [
            'email' => 'new-school-admin@example.com',
            'password' => 'AdminChosenPass123!',
            'role' => 'admin',
        ])->assertOk()->assertJsonStructure(['access_token']);
    }

    public function test_invited_school_admin_cannot_use_protected_access_before_activation(): void
    {
        $school = School::create([
            'name' => 'Pending Admin School',
            'subdomain' => 'pending-admin-school',
            'max_buses' => 5,
            'is_active' => true,
            'subscription_status' => 'active',
        ]);

        $admin = User::create([
            'school_id' => $school->id,
            'name' => 'Pending Admin',
            'email' => 'pending-admin@example.com',
            'password' => 'random-unusable-password',
            'role' => 'admin',
            'status' => 'invited',
        ]);

        $this->postJson('/api/login', [
            'email' => $admin->email,
            'password' => 'random-unusable-password',
            'role' => 'admin',
        ])->assertForbidden();

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/me')
            ->assertForbidden()
            ->assertJson(['message' => 'This account is disabled.']);

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/firebase-token')
            ->assertForbidden();
    }

    public function test_school_admin_can_still_send_optional_activation_link_to_active_school_user(): void
    {
        $school = School::create([
            'name' => 'Optional Link School',
            'subdomain' => 'optional-link-school',
            'max_buses' => 5,
            'is_active' => true,
            'subscription_status' => 'active',
        ]);

        $admin = User::create([
            'school_id' => $school->id,
            'name' => 'School Admin',
            'email' => 'optional-link-admin@example.com',
            'password' => 'password123',
            'role' => 'admin',
            'status' => 'active',
        ]);
        $parent = User::create([
            'school_id' => $school->id,
            'name' => 'Existing Parent',
            'email' => 'existing-parent@example.com',
            'password' => 'old-password',
            'role' => 'parent',
            'status' => 'active',
        ]);

        $token = $this->actingAs($admin, 'sanctum')
            ->postJson("/api/admin/users/{$parent->id}/invite-link")
            ->assertOk()
            ->json('token');

        $this->postJson('/api/activate-account', [
            'email' => $parent->email,
            'token' => $token,
            'password' => 'replacement-password',
            'password_confirmation' => 'replacement-password',
        ])->assertOk();

        $this->postJson('/api/login', [
            'email' => $parent->email,
            'password' => 'replacement-password',
            'role' => 'parent',
        ])->assertOk()->assertJsonStructure(['access_token']);
    }

    public function test_school_admin_activation_rejects_wrong_binding_expiry_revocation_and_replay(): void
    {
        $school = School::create([
            'name' => 'Activation Boundary School',
            'subdomain' => 'activation-boundary-school',
            'max_buses' => 5,
            'is_active' => true,
            'subscription_status' => 'active',
        ]);
        $otherSchool = School::create([
            'name' => 'Other Activation School',
            'subdomain' => 'other-activation-school',
            'max_buses' => 5,
            'is_active' => true,
            'subscription_status' => 'active',
        ]);
        $superAdmin = User::create([
            'name' => 'Super Admin',
            'email' => 'activation-boundary-super@example.com',
            'password' => 'password123',
            'role' => 'super_admin',
            'status' => 'active',
        ]);
        $invited = User::create([
            'school_id' => $school->id,
            'name' => 'Invited Admin',
            'email' => 'invited-boundary@example.com',
            'password' => 'random-secret',
            'role' => 'admin',
            'status' => 'invited',
        ]);
        $otherInvited = User::create([
            'school_id' => $otherSchool->id,
            'name' => 'Other Invited Admin',
            'email' => 'other-invited-boundary@example.com',
            'password' => 'random-secret',
            'role' => 'admin',
            'status' => 'invited',
        ]);

        $token = $this->actingAs($superAdmin, 'sanctum')
            ->postJson("/api/super-admin/admins/{$invited->id}/invite-link")
            ->assertOk()
            ->json('token');

        // The token cannot be transferred to another email or tenant.
        $this->postJson('/api/activate-account', [
            'email' => $otherInvited->email,
            'token' => $token,
            'password' => 'BoundaryPass123!',
            'password_confirmation' => 'BoundaryPass123!',
        ])->assertUnprocessable();

        $this->postJson('/api/activate-account', [
            'email' => $invited->email,
            'token' => $token,
            'password' => 'BoundaryPass123!',
            'password_confirmation' => 'BoundaryPass123!',
        ])->assertOk();

        // One-time redemption cannot be replayed to reset credentials again.
        $this->postJson('/api/activate-account', [
            'email' => $invited->email,
            'token' => $token,
            'password' => 'BoundaryPass456!',
            'password_confirmation' => 'BoundaryPass456!',
        ])->assertUnprocessable();

        $expired = User::create([
            'school_id' => $school->id,
            'name' => 'Expired Admin',
            'email' => 'expired-boundary@example.com',
            'password' => 'random-secret',
            'role' => 'admin',
            'status' => 'invited',
        ]);
        $expiredToken = $this->actingAs($superAdmin, 'sanctum')
            ->postJson("/api/super-admin/admins/{$expired->id}/invite-link")
            ->json('token');
        DB::table('password_reset_tokens')->where('email', $expired->email)->update([
            'created_at' => Carbon::now()->subHours(25),
        ]);
        $this->postJson('/api/activate-account', [
            'email' => $expired->email,
            'token' => $expiredToken,
            'password' => 'BoundaryPass123!',
            'password_confirmation' => 'BoundaryPass123!',
        ])->assertUnprocessable();

        $revoked = User::create([
            'school_id' => $school->id,
            'name' => 'Revoked Admin',
            'email' => 'revoked-boundary@example.com',
            'password' => 'random-secret',
            'role' => 'admin',
            'status' => 'invited',
        ]);
        $revokedToken = $this->actingAs($superAdmin, 'sanctum')
            ->postJson("/api/super-admin/admins/{$revoked->id}/invite-link")
            ->json('token');
        $this->actingAs($superAdmin, 'sanctum')
            ->deleteJson("/api/super-admin/admins/{$revoked->id}/invite-link")
            ->assertOk();
        $this->postJson('/api/activate-account', [
            'email' => $revoked->email,
            'token' => $revokedToken,
            'password' => 'BoundaryPass123!',
            'password_confirmation' => 'BoundaryPass123!',
        ])->assertUnprocessable();
    }
}
