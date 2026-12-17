<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreDemoRequest;
use App\Mail\DemoRequestReceived;
use App\Models\DemoRequest as DemoRequestRecord;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

class DemoRequestController extends Controller
{
    public function store(StoreDemoRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $fingerprint = hash('sha256', implode("\n", [
            mb_strtolower(preg_replace('/\s+/u', ' ', trim($validated['schoolName']))),
            mb_strtolower(preg_replace('/\s+/u', ' ', trim($validated['city']))),
            mb_strtolower(trim($validated['email'])),
            $validated['fleetSize'],
        ]));
        $duplicateKey = 'demo-duplicate:'.$fingerprint;

        if (!Cache::add($duplicateKey, true, now()->addMinutes(10))) {
            return response()->json(['message' => 'A request was recently received.'], 429);
        }

        try {
            $demoRequest = DemoRequestRecord::create([
                'school_name' => $validated['schoolName'],
                'city' => $validated['city'],
                'email' => $validated['email'],
                'fleet_size' => $validated['fleetSize'],
            ]);
        } catch (Throwable $exception) {
            Cache::forget($duplicateKey);
            Log::error('Demo request could not be persisted.', [
                'exception' => $exception::class,
            ]);

            return response()->json(['message' => 'The request could not be saved. Please try again.'], 503);
        }
        $recipient = config('services.demo_requests.recipient');
        $notificationsEnabled = config('services.demo_requests.notifications_enabled') === true;
        $mailer = config('mail.default');
        $supportsDirectDelivery = in_array($mailer, ['smtp', 'sendmail', 'ses', 'postmark', 'resend'], true);

        if ($notificationsEnabled && $supportsDirectDelivery && is_string($recipient) && filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
            try {
                Mail::to($recipient)->send(new DemoRequestReceived($demoRequest));
            } catch (Throwable $exception) {
                Log::warning('Demo request notification delivery failed.', [
                    'demo_request_id' => $demoRequest->id,
                    'exception' => $exception::class,
                ]);
            }
        } elseif ($notificationsEnabled) {
            Log::warning('Demo request notification is not configured for direct delivery.', [
                'demo_request_id' => $demoRequest->id,
                'mailer' => is_string($mailer) ? $mailer : 'unknown',
            ]);
        }

        return response()->json(['message' => 'Demo request received.'], 201);
    }
}
