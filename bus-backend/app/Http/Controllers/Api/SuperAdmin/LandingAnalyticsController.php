<?php

namespace App\Http\Controllers\Api\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Models\DemoRequest;
use App\Services\LandingAnalyticsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class LandingAnalyticsController extends Controller
{
    public function show(Request $request, LandingAnalyticsService $analytics): JsonResponse
    {
        $validated = $request->validate(['range' => ['required', 'in:today,7d,30d']]);
        $now = Carbon::now('UTC');
        $start = match ($validated['range']) {
            'today' => $now->copy()->startOfDay(),
            '7d' => $now->copy()->subDays(6)->startOfDay(),
            '30d' => $now->copy()->subDays(29)->startOfDay(),
        };
        $end = $now;
        $startIso = $start->toIso8601String();
        $endIso = $end->toIso8601String();
        $result = $analytics->get($validated['range'], $startIso, $endIso);
        $demoRequests = DemoRequest::query()->whereBetween('created_at', [$start, $end])->count();
        $cloudflare = $result['data'];
        $total = $cloudflare['totals'][0] ?? null;
        $pageViews = $result['status'] === 'unavailable' ? null : (int) ($total['count'] ?? 0);
        $visits = $result['status'] === 'unavailable' || !isset($total['sum']['visits'])
            ? null
            : (int) $total['sum']['visits'];
        $sampleInterval = isset($total['avg']['sampleInterval']) ? (float) $total['avg']['sampleInterval'] : null;
        $trend = collect($cloudflare['trend'] ?? [])->map(fn (array $row): array => [
            'date' => $row['dimensions']['datetimeHour'] ?? $row['dimensions']['date'] ?? '(not set)',
            'count' => (int) ($row['count'] ?? 0),
        ])->values()->all();
        $paths = $this->groups($cloudflare, 'paths', 'requestPath', 'path');

        return response()->json([
            'range' => ['key' => $validated['range'], 'timezone' => 'UTC', 'from' => $startIso, 'to' => $endIso],
            'metrics' => [
                'pageViews' => $pageViews,
                'visits' => $visits,
                'demoRequests' => $demoRequests,
                'demoRequestsPerPageView' => $pageViews === null || $pageViews === 0 ? null : round(($demoRequests / $pageViews) * 100, 2),
            ],
            'trend' => $trend,
            'paths' => array_slice($paths, 0, 20),
            'countries' => $this->groups($cloudflare, 'countries', 'countryName', 'country'),
            'devices' => $this->groups($cloudflare, 'devices', 'deviceType', 'device'),
            'referrers' => $this->groups($cloudflare, 'referrers', 'refererHost', 'referrer'),
            'languages' => $this->languages($paths),
            'sampleInterval' => $sampleInterval,
            'analyticsStatus' => $result['status'],
            'metricDefinitions' => [
                'pageViews' => 'Cloudflare Web Analytics RUM pageload event count; adaptive dataset, may be sampled.',
                'visits' => 'Page loads initiated from a different website or direct link, per Cloudflare referrer definition; not unique people or sessions.',
                'demoRequestsPerPageView' => 'Demo requests created in this UTC interval divided by RUM page views in the same interval.',
            ],
        ]);
    }

    private function groups(?array $data, string $group, string $dimension, string $key): array
    {
        return collect($data[$group] ?? [])->map(fn (array $row): array => [
            $key => $row['dimensions'][$dimension] ?? '(not set)',
            'count' => (int) ($row['count'] ?? 0),
        ])->values()->all();
    }

    private function languages(array $paths): array
    {
        $counts = ['fr' => 0, 'ar' => 0, 'en' => 0, 'es' => 0, 'other' => 0];
        foreach ($paths as $row) {
            $path = (string) $row['path'];
            preg_match('#^/(fr|ar|en|es)(?:/|$)#', $path, $match);
            $locale = $match[1] ?? 'other';
            $counts[$locale] += $row['count'];
        }

        return collect($counts)->map(fn (int $count, string $language): array => [
            'language' => $language,
            'count' => $count,
        ])->values()->all();
    }
}
