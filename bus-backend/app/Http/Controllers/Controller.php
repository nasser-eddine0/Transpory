<?php

namespace App\Http\Controllers;

use App\Jobs\RetryFirebaseProjection;
use App\Models\FirebaseSyncFailure;
use App\Models\User;
use App\Services\FirebaseService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

abstract class Controller
{
    /**
     * Create a one-time hashed activation/invite token stored in password_reset_tokens.
     *
     * @return array{email: string, token: string, expires_in_hours: int}
     */
    protected function createOneTimeInviteToken(User $user): array
    {
        $plainToken = Str::random(64);
        $email = strtolower($user->email);

        DB::table('password_reset_tokens')->updateOrInsert(
            ['email' => $email],
            [
                'token' => $this->inviteTokenHash($plainToken, $user),
                'created_at' => now(),
            ]
        );

        return [
            'email' => $email,
            'token' => $plainToken,
            'expires_in_hours' => 24,
        ];
    }

    protected function inviteTokenHash(string $plainToken, User $user): string
    {
        return hash('sha256', implode('|', [
            $plainToken,
            strtolower($user->email),
            (string) ($user->school_id ?? 'platform'),
            (string) $user->role,
        ]));
    }
    /**
     * Project a realtime event to Firebase, recording a durable retry job if projection fails.
     */
    protected function projectRealtime(string $event, array $context, callable $callback): void
    {
        try {
            $callback(app(FirebaseService::class));
        } catch (Throwable $exception) {
            Log::warning("Firebase realtime projection failed: {$event}", $context + [
                'error' => $exception->getMessage(),
            ]);

            $failure = FirebaseSyncFailure::create([
                'operation' => $event,
                'context' => $context,
                'school_id' => isset($context['school_id']) ? (int) $context['school_id'] : null,
                'attempts' => 1,
                'status' => 'failed',
                'last_attempt_at' => now(),
                'next_retry_at' => now()->addMinute(),
                'last_error' => $exception->getMessage(),
            ]);

            try {
                RetryFirebaseProjection::dispatch($failure->id);
            } catch (Throwable $dispatchException) {
                Log::warning("Firebase projection retry dispatch failed: {$event}", $context + [
                    'sync_id' => $failure->id,
                    'error' => $dispatchException->getMessage(),
                ]);
            }
        }
    }
}
