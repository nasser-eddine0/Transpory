<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Throwable;

class LandingAnalyticsService
{
    public function __construct(private readonly CloudflareWebAnalyticsClient $client)
    {
    }

    public function get(string $range, string $start, string $end): array
    {
        $context = (string) config('services.cloudflare_analytics.account_id').'|'.(string) config('services.cloudflare_analytics.host');
        $key = 'landing-analytics:v1:'.hash('sha256', $context.'|'.$range.'|'.substr($start, 0, 10));
        $fresh = Cache::get($key);
        if (is_array($fresh)) {
            return ['status' => 'fresh', 'data' => $fresh];
        }

        try {
            $data = $this->client->fetch($start, $end, $range);
            $minutes = max(1, min(10, (int) config('services.cloudflare_analytics.cache_minutes', 10)));
            Cache::put($key, $data, now()->addMinutes($minutes));
            Cache::put($key.':last-good', $data, now()->addDay());

            return ['status' => 'fresh', 'data' => $data];
        } catch (Throwable) {
            $stale = Cache::get($key.':last-good');
            if (is_array($stale)) {
                return ['status' => 'stale', 'data' => $stale];
            }

            return ['status' => 'unavailable', 'data' => null];
        }
    }
}
