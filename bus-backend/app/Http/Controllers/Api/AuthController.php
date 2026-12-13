<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\TotpService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class AuthController extends Controller
{
    public function activateAccount(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'string', 'email'],
            'token' => ['required', 'string', 'min:32'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ]);

        $email = strtolower(trim($validated['email']));
        $activated = DB::transaction(function () use ($email, $validated): bool {
            $record = DB::table('password_reset_tokens')
                ->where('email', $email)
                ->lockForUpdate()
                ->first();

            if (! $record || ! $record->created_at || Carbon::parse($record->created_at)->addHours(24)->isPast()) {
                return false;
            }

            $user = User::withoutGlobalScope('school')
                ->with('school')
                ->where('email', $email)
                ->first();

            if (! $user || $user->trashed() || ! in_array($user->status, ['active', 'invited'], true)) {
                return false;
            }

            if ($user->school_id !== null && ! $user->school?->is_active) {
                return false;
            }

            if (! hash_equals((string) $record->token, $this->inviteTokenHash($validated['token'], $user))) {
                return false;
            }

            $user->update([
                'password' => $validated['password'],
                'status' => 'active',
                'email_verified_at' => $user->email_verified_at ?? now(),
            ]);

            $user->tokens()->delete();

            DB::table('password_reset_tokens')->where('email', $email)->delete();

            return true;
        });

        if (! $activated) {
            return response()->json([
                'message' => 'This activation link is invalid or has expired.',
            ], 422);
        }

        return response()->json([
            'message' => 'Account activated successfully. You can now sign in.',
        ]);
    }

    public function login(Request $request, AuditLogger $auditLogger): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
            'role' => ['nullable', Rule::in(['parent', 'driver', 'admin', 'super_admin'])],
        ]);

        $user = User::where('email', strtolower($validated['email']))->first();

        if (!$user || !Hash::check($validated['password'], $user->password)) {
            return response()->json([
                'message' => 'Incorrect email or password.',
            ], 401);
        }

        if (($validated['role'] ?? null) && $user->role !== $validated['role']) {
            return response()->json([
                'message' => 'This account does not match the selected role.',
            ], 403);
        }

        if ($user->status !== 'active') {
            return response()->json([
                'message' => 'This account is disabled.',
            ], 403);
        }

        if ($user->two_factor_enabled && $user->two_factor_secret) {
            $challengeToken = Str::random(64);
            Cache::put(
                '2fa_challenge:'.hash('sha256', $challengeToken),
                ['user_id' => $user->id],
                now()->addMinutes(5)
            );

            return response()->json([
                'requires_2fa' => true,
                'challenge_token' => $challengeToken,
                'message' => 'Two-factor authentication code required.',
            ]);
        }

        return $this->issueLoginResponse($user, $auditLogger);
    }

    public function verifyTwoFactor(Request $request, TotpService $totp, AuditLogger $auditLogger): JsonResponse
    {
        $validated = $request->validate([
            'challenge_token' => ['required', 'string', 'min:32'],
            'code' => ['required', 'digits:6'],
        ]);

        $cacheKey = '2fa_challenge:'.hash('sha256', $validated['challenge_token']);
        $challenge = Cache::get($cacheKey);

        if (! is_array($challenge) || empty($challenge['user_id'])) {
            return response()->json(['message' => 'Two-factor challenge is invalid or expired.'], 422);
        }

        $user = User::query()->find((int) $challenge['user_id']);
        if (! $user || $user->status !== 'active' || ! $user->two_factor_enabled || ! $user->two_factor_secret) {
            Cache::forget($cacheKey);
            return response()->json(['message' => 'Two-factor verification failed.'], 403);
        }

        if (! $totp->verifyCode((string) $user->two_factor_secret, $validated['code'])) {
            return response()->json(['message' => 'Invalid two-factor authentication code.'], 422);
        }

        Cache::forget($cacheKey);

        return $this->issueLoginResponse($user, $auditLogger);
    }

    private function issueLoginResponse(User $user, AuditLogger $auditLogger): JsonResponse
    {
        $user->tokens()->delete();
        $token = $user->createToken('auth_token')->plainTextToken;

        $auditLogger->log([
            'action' => 'user_logged_in',
            'description' => "User '{$user->email}' logged in",
            'user_id' => $user->id,
            'school_id' => $user->school_id,
            'new_values' => [
                'role' => $user->role,
                'email' => $user->email,
            ],
        ]);

        return response()->json([
            'access_token' => $token,
            'token_type' => 'Bearer',
            'user' => $this->serializeUser($user),
        ]);
    }

    public function me(Request $request): JsonResponse
    {
        return response()->json([
            'user' => $this->serializeUser($request->user()),
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()?->currentAccessToken()?->delete();

        return response()->json([
            'message' => 'Logged out.',
        ]);
    }

    public function firebaseToken(Request $request): JsonResponse
    {
        $user = $request->user();
        
        if (!$user) {
            return response()->json([
                'message' => 'Unauthenticated.',
            ], 401);
        }

        if ($user->status !== 'active' || $user->trashed()) {
            return response()->json([
                'message' => 'This account is disabled.',
            ], 403);
        }

        try {
            $firebaseToken = app(\App\Services\FirebaseService::class)->createCustomTokenForUser($user->id);

            return response()->json([
                'firebaseToken' => $firebaseToken,
            ]);
        } catch (\App\Exceptions\FirebaseRequestException $e) {
            $payload = [
                'message' => 'Failed to generate Firebase token.',
            ];

            if (app()->hasDebugModeEnabled()) {
                $payload['error'] = $e->getMessage();
            }

            return response()->json($payload, 500);
        }
    }

    private function serializeUser(User $user): array
    {
        $user->loadMissing(['drivenBus', 'children']);

        return [
            'id' => (string) $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'phone' => $user->phone,
            'role' => $user->role,
            'status' => $user->status,
            'cin' => $user->cin,
            'schoolId' => $user->school_id ? (string) $user->school_id : null,
            'busId' => $user->drivenBus?->id ? (string) $user->drivenBus->id : null,
            'studentId' => $user->children->count() === 1 ? (string) $user->children->first()->id : null,
        ];
    }
}
