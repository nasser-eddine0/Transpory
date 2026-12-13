<?php

namespace Tests\Feature;

use App\Exceptions\FirebaseRequestException;
use App\Models\User;
use App\Models\FirebaseSyncFailure;
use App\Services\FirebaseService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Mockery;
use Tests\TestCase;

class AuthControllerTest extends TestCase
{
    use RefreshDatabase;

    public function test_public_registration_is_disabled(): void
    {
        $response = $this->postJson('/api/register', [
            'name' => 'John Doe',
            'email' => 'john@example.com',
            'password' => 'password',
            'phone' => '1234567890',
            'role' => 'parent',
        ]);

        $response->assertNotFound();
        $this->assertDatabaseMissing('users', ['email' => 'john@example.com']);
    }

    public function test_public_registration_is_not_reenabled_for_existing_email(): void
    {
        User::factory()->create([
            'email' => 'john@example.com',
        ]);

        $response = $this->postJson('/api/register', [
            'name' => 'John Doe',
            'email' => 'john@example.com',
            'password' => 'password',
        ]);

        $response->assertNotFound();
    }

    public function test_user_can_login_with_correct_credentials()
    {
        $user = User::factory()->create([
            'password' => Hash::make('password123'),
            'role' => 'parent',
            'status' => 'active',
        ]);

        $response = $this->postJson('/api/login', [
            'email' => $user->email,
            'password' => 'password123',
            'role' => 'parent',
        ]);

        $response->assertStatus(200)
            ->assertJsonStructure([
                'access_token',
                'token_type',
                'user',
            ]);
    }

    public function test_login_fails_with_incorrect_password()
    {
        $user = User::factory()->create([
            'password' => Hash::make('password123'),
            'status' => 'active',
        ]);

        $response = $this->postJson('/api/login', [
            'email' => $user->email,
            'password' => 'wrongpassword',
        ]);

        $response->assertStatus(401)
            ->assertJson(['message' => 'Incorrect email or password.']);
    }

    public function test_login_fails_with_mismatched_role()
    {
        $user = User::factory()->create([
            'password' => Hash::make('password123'),
            'role' => 'driver',
            'status' => 'active',
        ]);

        $response = $this->postJson('/api/login', [
            'email' => $user->email,
            'password' => 'password123',
            'role' => 'parent',
        ]);

        $response->assertStatus(403)
            ->assertJson(['message' => 'This account does not match the selected role.']);
    }

    public function test_login_fails_for_inactive_account()
    {
        $user = User::factory()->create([
            'password' => Hash::make('password123'),
            'role' => 'parent',
            'status' => 'inactive',
        ]);

        $response = $this->postJson('/api/login', [
            'email' => $user->email,
            'password' => 'password123',
            'role' => 'parent',
        ]);

        $response->assertStatus(403)
            ->assertJson(['message' => 'This account is disabled.']);
    }

    public function test_user_can_get_their_profile()
    {
        $user = User::factory()->create([
            'role' => 'parent',
            'status' => 'active',
        ]);

        $response = $this->actingAs($user)->getJson('/api/me');

        $response->assertStatus(200)
            ->assertJsonPath('user.email', $user->email);
    }

    public function test_user_can_logout()
    {
        $user = User::factory()->create();
        $token = $user->createToken('auth_token')->plainTextToken;

        $response = $this->withHeaders([
            'Authorization' => 'Bearer ' . $token,
        ])->postJson('/api/logout');

        $response->assertStatus(200)
            ->assertJson(['message' => 'Logged out.']);

        $this->assertDatabaseMissing('personal_access_tokens', [
            'tokenable_id' => $user->id,
        ]);
    }

    public function test_firebase_token_failure_does_not_expose_internal_error_when_debug_is_disabled(): void
    {
        config(['app.debug' => false]);

        $user = User::factory()->create([
            'role' => 'parent',
            'status' => 'active',
        ]);

        $firebase = Mockery::mock(FirebaseService::class);
        $firebase->shouldReceive('createCustomTokenForUser')
            ->once()
            ->with($user->id)
            ->andThrow(new FirebaseRequestException('Credential file C:\\secret\\firebase.json missing.'));
        $this->app->instance(FirebaseService::class, $firebase);

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/firebase-token')
            ->assertStatus(500)
            ->assertJson([
                'message' => 'Failed to generate Firebase token.',
            ])
            ->assertJsonMissing([
                'error' => 'Credential file C:\\secret\\firebase.json missing.',
            ]);
    }

    public function test_disabled_user_cannot_request_a_firebase_token(): void
    {
        $user = User::factory()->create([
            'role' => 'parent',
            'status' => 'disabled',
        ]);

        $firebase = Mockery::mock(FirebaseService::class);
        $firebase->shouldNotReceive('createCustomTokenForUser');
        $this->app->instance(FirebaseService::class, $firebase);

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/firebase-token')
            ->assertForbidden()
            ->assertJson(['message' => 'This account is disabled.']);
    }

    public function test_firebase_token_request_does_not_reactivate_a_disabled_projection(): void
    {
        $user = User::factory()->create([
            'role' => 'parent',
            'status' => 'active',
        ]);

        $sync = FirebaseSyncFailure::create([
            'operation' => 'membership_sync',
            'context' => ['user_id' => $user->id, 'school_id' => $user->school_id],
            'user_id' => $user->id,
            'school_id' => $user->school_id,
            'desired_active' => false,
            'desired_role' => $user->role,
            'desired_state' => ['active' => false],
            'status' => 'synced',
            'membership_key' => $user->school_id.':'.$user->id,
            'completed_at' => now(),
        ]);

        $firebase = Mockery::mock(FirebaseService::class);
        $firebase->shouldReceive('createCustomTokenForUser')->once()->with($user->id)->andReturn('synthetic-token');
        $this->app->instance(FirebaseService::class, $firebase);

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/firebase-token')
            ->assertOk()
            ->assertJson(['firebaseToken' => 'synthetic-token']);

        $this->assertDatabaseHas('firebase_sync_failures', [
            'id' => $sync->id,
            'desired_active' => 0,
            'status' => 'synced',
        ]);
        $this->assertDatabaseCount('firebase_sync_failures', 1);
    }

    public function test_school_admin_can_generate_one_time_invite_link_and_user_can_activate_account(): void
    {
        $school = \App\Models\School::create([
            'name' => 'Invite School',
            'subdomain' => 'invite-school',
            'max_buses' => 10,
            'is_active' => true,
            'subscription_status' => 'active',
        ]);

        $admin = User::factory()->create([
            'school_id' => $school->id,
            'role' => 'admin',
            'status' => 'active',
        ]);

        $parent = User::factory()->create([
            'school_id' => $school->id,
            'role' => 'parent',
            'status' => 'invited',
            'email' => 'invited-parent@example.com',
            'password' => 'initial-random-secret',
        ]);

        $inviteResponse = $this->actingAs($admin, 'sanctum')
            ->postJson("/api/admin/users/{$parent->id}/invite-link")
            ->assertOk()
            ->assertJsonStructure(['email', 'token', 'expires_in_hours']);

        $token = $inviteResponse->json('token');

        // Pending users cannot authenticate before redeeming the invitation.
        $this->postJson('/api/login', [
            'email' => 'invited-parent@example.com',
            'password' => 'initial-random-secret',
            'role' => 'parent',
        ])->assertForbidden();

        $this->actingAs($parent, 'sanctum')->getJson('/api/me')->assertForbidden();
        $this->actingAs($parent, 'sanctum')->getJson('/api/firebase-token')->assertForbidden();
        $this->actingAs($parent, 'sanctum')->getJson('/api/parent/dashboard')->assertForbidden();

        // Token is stored hashed, not plaintext
        $this->assertDatabaseHas('password_reset_tokens', [
            'email' => 'invited-parent@example.com',
            'token' => hash('sha256', implode('|', [$token, 'invited-parent@example.com', (string) $school->id, 'parent'])),
        ]);

        // User activates account with new password
        $this->postJson('/api/activate-account', [
            'email' => 'invited-parent@example.com',
            'token' => $token,
            'password' => 'new-secure-password',
            'password_confirmation' => 'new-secure-password',
        ])->assertOk();

        $this->assertDatabaseHas('users', [
            'email' => 'invited-parent@example.com',
            'status' => 'active',
        ]);

        // One-time token is deleted after use and cannot be reused
        $this->postJson('/api/activate-account', [
            'email' => 'invited-parent@example.com',
            'token' => $token,
            'password' => 'another-password',
            'password_confirmation' => 'another-password',
        ])->assertUnprocessable();

        // User can sign in with the new password
        $this->postJson('/api/login', [
            'email' => 'invited-parent@example.com',
            'password' => 'new-secure-password',
            'role' => 'parent',
        ])->assertOk()->assertJsonStructure(['access_token']);
    }

    public function test_school_admin_cannot_generate_invite_link_for_admin_or_other_school(): void
    {
        $schoolA = \App\Models\School::create([
            'name' => 'School A',
            'subdomain' => 'invite-a',
            'max_buses' => 10,
            'is_active' => true,
            'subscription_status' => 'active',
        ]);
        $schoolB = \App\Models\School::create([
            'name' => 'School B',
            'subdomain' => 'invite-b',
            'max_buses' => 10,
            'is_active' => true,
            'subscription_status' => 'active',
        ]);

        $adminA = User::factory()->create(['school_id' => $schoolA->id, 'role' => 'admin', 'status' => 'active']);
        $otherAdmin = User::factory()->create(['school_id' => $schoolA->id, 'role' => 'admin', 'status' => 'active']);
        $parentB = User::factory()->create(['school_id' => $schoolB->id, 'role' => 'parent', 'status' => 'active']);

        $this->actingAs($adminA, 'sanctum')
            ->postJson("/api/admin/users/{$otherAdmin->id}/invite-link")
            ->assertForbidden();

        $this->actingAs($adminA, 'sanctum')
            ->postJson("/api/admin/users/{$parentB->id}/invite-link")
            ->assertNotFound();
    }

    public function test_invitation_rejects_wrong_email_and_expired_token(): void
    {
        $school = \App\Models\School::create([
            'name' => 'Invite Edge School',
            'subdomain' => 'invite-edge-school',
            'max_buses' => 10,
            'is_active' => true,
            'subscription_status' => 'active',
        ]);
        $admin = User::factory()->create(['school_id' => $school->id, 'role' => 'admin', 'status' => 'active']);
        $parent = User::factory()->create([
            'school_id' => $school->id,
            'role' => 'parent',
            'status' => 'invited',
            'email' => 'edge-parent@example.com',
        ]);

        $token = $this->actingAs($admin, 'sanctum')
            ->postJson("/api/admin/users/{$parent->id}/invite-link")
            ->assertOk()
            ->json('token');

        $this->postJson('/api/activate-account', [
            'email' => 'different@example.com',
            'token' => $token,
            'password' => 'new-secure-password',
            'password_confirmation' => 'new-secure-password',
        ])->assertUnprocessable();

        DB::table('password_reset_tokens')
            ->where('email', $parent->email)
            ->update(['created_at' => Carbon::now()->subHours(25)]);

        $this->postJson('/api/activate-account', [
            'email' => $parent->email,
            'token' => $token,
            'password' => 'new-secure-password',
            'password_confirmation' => 'new-secure-password',
        ])->assertUnprocessable();

        $this->postJson('/api/login', [
            'email' => $parent->email,
            'password' => 'new-secure-password',
            'role' => 'parent',
        ])->assertUnauthorized();
    }

    public function test_school_admin_can_revoke_only_same_school_invitation(): void
    {
        $schoolA = \App\Models\School::create([
            'name' => 'Revoke A', 'subdomain' => 'revoke-a', 'max_buses' => 5,
            'is_active' => true, 'subscription_status' => 'active',
        ]);
        $schoolB = \App\Models\School::create([
            'name' => 'Revoke B', 'subdomain' => 'revoke-b', 'max_buses' => 5,
            'is_active' => true, 'subscription_status' => 'active',
        ]);
        $adminA = User::factory()->create(['school_id' => $schoolA->id, 'role' => 'admin', 'status' => 'active']);
        $parentA = User::factory()->create(['school_id' => $schoolA->id, 'role' => 'parent', 'status' => 'invited']);
        $parentB = User::factory()->create(['school_id' => $schoolB->id, 'role' => 'parent', 'status' => 'active']);

        $this->actingAs($adminA, 'sanctum')
            ->postJson("/api/admin/users/{$parentA->id}/invite-link")
            ->assertOk();
        $this->actingAs($adminA, 'sanctum')
            ->postJson("/api/admin/users/{$parentB->id}/invite-link")
            ->assertNotFound();
        $this->actingAs($adminA, 'sanctum')
            ->deleteJson("/api/admin/users/{$parentB->id}/invite-link")
            ->assertNotFound();
        $this->actingAs($adminA, 'sanctum')
            ->deleteJson("/api/admin/users/{$parentA->id}/invite-link")
            ->assertOk();
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $parentA->email]);
        $this->postJson('/api/login', [
            'email' => $parentA->email,
            'password' => 'password',
            'role' => 'parent',
        ])->assertForbidden();
    }

    public function test_api_responses_include_security_headers(): void
    {
        $response = $this->postJson('/api/login', [
            'email' => 'missing@example.com',
            'password' => 'wrongpass',
        ]);

        $response->assertHeader('X-Frame-Options', 'DENY')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
    }

    public function test_super_admin_can_enable_and_authenticate_with_totp_2fa(): void
    {
        $superAdmin = User::factory()->create([
            'school_id' => null,
            'role' => 'super_admin',
            'status' => 'active',
            'email' => 'super-2fa@example.com',
            'password' => 'SecretPass123!',
        ]);

        $setup = $this->actingAs($superAdmin, 'sanctum')
            ->postJson('/api/super-admin/account/2fa/setup')
            ->assertOk()
            ->assertJsonStructure(['secret', 'otpauth_uri']);

        $secret = $setup->json('secret');
        $totp = app(\App\Services\TotpService::class);
        $validCode = $totp->codeForSlice($secret, (int) floor(time() / 30));

        $this->actingAs($superAdmin, 'sanctum')
            ->postJson('/api/super-admin/account/2fa/confirm', ['code' => $validCode])
            ->assertOk()
            ->assertJsonPath('two_factor_enabled', true);

        // Secret must never be exposed in /me or /super-admin/account
        $me = $this->actingAs($superAdmin, 'sanctum')->getJson('/api/me')->assertOk();
        $this->assertArrayNotHasKey('two_factor_secret', $me->json('user'));

        // Login now returns a 2FA challenge instead of an access token
        $login = $this->postJson('/api/login', [
            'email' => 'super-2fa@example.com',
            'password' => 'SecretPass123!',
            'role' => 'super_admin',
        ])->assertOk()->assertJsonPath('requires_2fa', true);

        $challengeToken = $login->json('challenge_token');
        $this->assertArrayNotHasKey('access_token', $login->json());

        // Wrong code is rejected
        $this->postJson('/api/login/verify-2fa', [
            'challenge_token' => $challengeToken,
            'code' => '000000',
        ])->assertUnprocessable();

        // Valid code issues Sanctum token
        $this->postJson('/api/login/verify-2fa', [
            'challenge_token' => $challengeToken,
            'code' => $validCode,
        ])->assertOk()->assertJsonStructure(['access_token', 'user']);
    }
}
