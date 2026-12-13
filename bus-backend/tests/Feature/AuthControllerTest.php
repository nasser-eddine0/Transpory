<?php

namespace Tests\Feature;

use App\Exceptions\FirebaseRequestException;
use App\Models\User;
use App\Models\FirebaseSyncFailure;
use App\Services\FirebaseService;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
