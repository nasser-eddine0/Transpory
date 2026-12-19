<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use RuntimeException;

class CloudflareWebAnalyticsClient
{
    public function fetch(string $start, string $end, string $range): array
    {
        $accountId = config('services.cloudflare_analytics.account_id');
        $token = config('services.cloudflare_analytics.api_token');
        $host = config('services.cloudflare_analytics.host');

        if (!is_string($accountId) || $accountId === '' || !is_string($token) || $token === '' || !is_string($host) || $host === '') {
            throw new RuntimeException('Cloudflare analytics is not configured.');
        }

        $query = <<<'GRAPHQL'
query LandingAnalytics($accountTag: String!, $start: Time!, $end: Time!, $host: String!) {
  viewer {
    accounts(filter: { accountTag: $accountTag }) {
      totals: rumPageloadEventsAdaptiveGroups(
        limit: 1
        filter: { datetime_geq: $start, datetime_lt: $end, requestHost: $host, bot: 0 }
      ) { count sum { visits } avg { sampleInterval } }
      trend: rumPageloadEventsAdaptiveGroups(
        limit: __TREND_LIMIT__
        orderBy: [__TREND_ORDER__]
        filter: { datetime_geq: $start, datetime_lt: $end, requestHost: $host, bot: 0 }
      ) { count dimensions { __TREND_DIMENSION__ } }
      paths: rumPageloadEventsAdaptiveGroups(
        limit: 1000
        orderBy: [count_DESC]
        filter: { datetime_geq: $start, datetime_lt: $end, requestHost: $host, bot: 0 }
      ) { count dimensions { requestPath } }
      countries: rumPageloadEventsAdaptiveGroups(
        limit: 15
        orderBy: [count_DESC]
        filter: { datetime_geq: $start, datetime_lt: $end, requestHost: $host, bot: 0 }
      ) { count dimensions { countryName } }
      devices: rumPageloadEventsAdaptiveGroups(
        limit: 10
        orderBy: [count_DESC]
        filter: { datetime_geq: $start, datetime_lt: $end, requestHost: $host, bot: 0 }
      ) { count dimensions { deviceType } }
      referrers: rumPageloadEventsAdaptiveGroups(
        limit: 15
        orderBy: [count_DESC]
        filter: { datetime_geq: $start, datetime_lt: $end, requestHost: $host, bot: 0 }
      ) { count dimensions { refererHost } }
    }
  }
}
GRAPHQL;

        $trendDimension = $range === 'today' ? 'datetimeHour' : 'date';
        $query = str_replace(
            ['__TREND_LIMIT__', '__TREND_ORDER__', '__TREND_DIMENSION__'],
            [$range === 'today' ? '100' : '31', $trendDimension.'_ASC', $trendDimension],
            $query,
        );

        $response = Http::withToken($token)
            ->acceptJson()
            ->timeout(5)
            ->connectTimeout(2)
            ->post('https://api.cloudflare.com/client/v4/graphql', [
                'query' => $query,
                'variables' => [
                    'accountTag' => $accountId,
                    'start' => $start,
                    'end' => $end,
                    'host' => $host,
                ],
            ]);

        if (!$response->successful()) {
            throw new RuntimeException('Cloudflare analytics returned HTTP '.$response->status().'.');
        }

        $body = $response->json();
        if (!is_array($body) || !empty($body['errors'])) {
            throw new RuntimeException('Cloudflare analytics returned a GraphQL error.');
        }

        $account = data_get($body, 'data.viewer.accounts.0');
        if (!is_array($account) || !isset($account['totals']) || !is_array($account['totals'])) {
            throw new RuntimeException('Cloudflare analytics response did not include expected aggregates.');
        }

        return $account;
    }
}
