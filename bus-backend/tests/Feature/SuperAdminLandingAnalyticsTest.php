<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\DemoRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SuperAdminLandingAnalyticsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'cache.default' => 'array',
            'services.cloudflare_analytics.account_id' => 'test-account-id',
            'services.cloudflare_analytics.api_token' => 'test-secret-token',
            'services.cloudflare_analytics.host' => 'transpory.online',
        ]);
        Cache::flush();
    }

    private function superAdmin(): User
    {
        return User::factory()->create(['role' => 'super_admin', 'status' => 'active']);
    }

    private function cloudflareResponse(array $overrides = []): array
    {
        $account = array_replace_recursive([
            'totals' => [['count' => 100, 'sum' => ['visits' => 60], 'avg' => ['sampleInterval' => 1]]],
            'trend' => [['count' => 40, 'dimensions' => ['datetimeHour' => '2026-12-19T10:00:00Z']]],
            'paths' => [
                ['count' => 50, 'dimensions' => ['requestPath' => '/fr/']],
                ['count' => 50, 'dimensions' => ['requestPath' => '/ar/']],
            ],
            'countries' => [['count' => 100, 'dimensions' => ['countryName' => 'MA']]],
            'devices' => [['count' => 100, 'dimensions' => ['deviceType' => 'desktop']]],
            'referrers' => [['count' => 60, 'dimensions' => ['refererHost' => 'google.com']]],
        ], $overrides);

        return [
            'data' => ['viewer' => ['accounts' => [$account]]],
            'errors' => null,
        ];
    }

    public function test_landing_endpoints_require_authenticated_active_super_admin(): void
    {
        $this->getJson('/api/super-admin/demo-requests')->assertUnauthorized();
        $this->getJson('/api/super-admin/landing/analytics?range=7d')->assertUnauthorized();

        foreach (['admin', 'parent', 'driver'] as $role) {
            $user = User::factory()->create(['role' => $role, 'status' => 'active']);
            $this->actingAs($user, 'sanctum')->getJson('/api/super-admin/demo-requests')->assertForbidden();
            $this->actingAs($user, 'sanctum')->getJson('/api/super-admin/landing/analytics?range=7d')->assertForbidden();
        }

        $inactive = User::factory()->create(['role' => 'super_admin', 'status' => 'disabled']);
        $this->actingAs($inactive, 'sanctum')->getJson('/api/super-admin/demo-requests')->assertForbidden();
        $this->actingAs($inactive, 'sanctum')->getJson('/api/super-admin/landing/analytics?range=7d')->assertForbidden();

        $lead = DemoRequest::create(['school_name' => 'Private', 'city' => 'Rabat', 'email' => 'private@example.test', 'fleet_size' => '1 à 9 véhicules']);
        foreach (['admin', 'parent', 'driver'] as $role) {
            $user = User::factory()->create(['role' => $role, 'status' => 'active']);
            $this->actingAs($user, 'sanctum')->getJson('/api/super-admin/demo-requests/'.$lead->id)->assertForbidden();
            $this->actingAs($user, 'sanctum')->patchJson('/api/super-admin/demo-requests/'.$lead->id.'/status', ['status' => 'won'])->assertForbidden();
        }
    }

    public function test_super_admin_can_paginate_search_and_filter_leads_newest_first(): void
    {
        $older = DemoRequest::create(['school_name' => 'Atlas School', 'city' => 'Rabat', 'email' => 'atlas@example.test', 'fleet_size' => '1 à 9 véhicules']);
        $older->forceFill(['created_at' => now()->subDay()])->save();
        $newer = DemoRequest::create(['school_name' => 'Ocean Academy', 'city' => 'Casablanca', 'email' => 'ocean@example.test', 'fleet_size' => '10 à 25 véhicules', 'status' => 'qualified']);
        $newer->forceFill(['created_at' => now()])->save();

        $this->actingAs($this->superAdmin(), 'sanctum')
            ->getJson('/api/super-admin/demo-requests?search=Ocean&status=qualified&city=Casablanca&per_page=1')
            ->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $newer->id);

        $this->getJson('/api/super-admin/demo-requests?per_page=1')
            ->assertOk()->assertJsonPath('data.0.id', $newer->id)->assertJsonPath('last_page', 2);
        $this->getJson('/api/super-admin/demo-requests?date_from='.now()->toDateString().'&date_to='.now()->toDateString())
            ->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $newer->id);
        $this->getJson('/api/super-admin/demo-requests?search=%25%25')
            ->assertUnprocessable()->assertJsonValidationErrors('search');
        $this->getJson('/api/super-admin/demo-requests?per_page=51')
            ->assertUnprocessable()->assertJsonValidationErrors('per_page');
    }

    public function test_lead_details_and_status_updates_are_audited_without_email_in_log_text(): void
    {
        $lead = DemoRequest::create(['school_name' => 'Atlas School', 'city' => 'Rabat', 'email' => 'private.lead@example.test', 'fleet_size' => '1 à 9 véhicules']);
        $this->actingAs($this->superAdmin(), 'sanctum');
        $this->getJson('/api/super-admin/demo-requests/'.$lead->id)
            ->assertOk()->assertJsonPath('data.email', 'private.lead@example.test');

        $this->patchJson('/api/super-admin/demo-requests/'.$lead->id.'/status', ['status' => 'contacted'])
            ->assertOk()->assertJsonPath('data.status', 'contacted');
        $this->patchJson('/api/super-admin/demo-requests/'.$lead->id.'/status', ['status' => 'arbitrary'])
            ->assertUnprocessable()->assertJsonValidationErrors('status');

        $audit = AuditLog::where('action', 'demo_request_status_updated')->firstOrFail();
        $this->assertSame(['status' => 'new'], $audit->old_values);
        $this->assertSame(['status' => 'contacted'], $audit->new_values);
        $this->assertStringNotContainsString('private.lead@example.test', $audit->description);
        $this->assertDatabaseHas('demo_requests', ['id' => $lead->id, 'status' => 'contacted']);
    }

    public function test_existing_public_demo_post_contract_still_persists_lead(): void
    {
        $this->postJson('/api/demo-requests', [
            'schoolName' => 'Public Intake School', 'city' => 'Rabat', 'email' => 'public@example.test', 'fleetSize' => '1 à 9 véhicules',
        ])->assertCreated()->assertExactJson(['message' => 'Demo request received.']);
        $this->assertDatabaseHas('demo_requests', ['school_name' => 'Public Intake School', 'email' => 'public@example.test']);
    }

    public function test_cloudflare_analytics_returns_real_aggregates_and_documented_conversion(): void
    {
        Http::fake(['https://api.cloudflare.com/client/v4/graphql' => Http::response($this->cloudflareResponse())]);
        DemoRequest::create(['school_name' => 'Atlas School', 'city' => 'Rabat', 'email' => 'lead@example.test', 'fleet_size' => '1 à 9 véhicules']);

        $response = $this->actingAs($this->superAdmin(), 'sanctum')
            ->getJson('/api/super-admin/landing/analytics?range=7d')
            ->assertOk()
            ->assertJsonPath('metrics.pageViews', 100)
            ->assertJsonPath('metrics.visits', 60)
            ->assertJsonPath('metrics.demoRequests', 1)
            ->assertJsonPath('metrics.demoRequestsPerPageView', 1)
            ->assertJsonPath('analyticsStatus', 'fresh')
            ->assertJsonPath('languages.0.language', 'fr');

        $this->assertStringNotContainsString('test-secret-token', $response->getContent());
        Http::assertSent(fn ($request) => $request->hasHeader('Authorization', 'Bearer test-secret-token')
            && str_contains($request['query'], 'rumPageloadEventsAdaptiveGroups')
            && $request['variables']['accountTag'] === 'test-account-id');
    }

    public function test_analytics_ranges_are_allowlisted_and_http_response_is_cached_by_range(): void
    {
        Http::fake(['https://api.cloudflare.com/client/v4/graphql' => Http::response($this->cloudflareResponse())]);
        $this->actingAs($this->superAdmin(), 'sanctum');
        $this->getJson('/api/super-admin/landing/analytics?range=365d')->assertUnprocessable();
        $this->getJson('/api/super-admin/landing/analytics?range=7d')->assertOk();
        $this->getJson('/api/super-admin/landing/analytics?range=7d')->assertOk();
        $this->getJson('/api/super-admin/landing/analytics?range=30d')->assertOk();
        Http::assertSentCount(2);
    }

    public function test_cloudflare_http_graphql_and_missing_configuration_fail_without_fake_zeroes(): void
    {
        Http::fake(['https://api.cloudflare.com/client/v4/graphql' => Http::response(['errors' => [['message' => 'private provider error']]], 200)]);
        $response = $this->actingAs($this->superAdmin(), 'sanctum')
            ->getJson('/api/super-admin/landing/analytics?range=today')
            ->assertOk()->assertJsonPath('analyticsStatus', 'unavailable')
            ->assertJsonPath('metrics.pageViews', null)->assertJsonPath('metrics.demoRequestsPerPageView', null);
        $this->assertStringNotContainsString('private provider error', $response->getContent());

        config(['services.cloudflare_analytics.api_token' => null]);
        Cache::flush();
        $this->getJson('/api/super-admin/landing/analytics?range=30d')->assertOk()->assertJsonPath('analyticsStatus', 'unavailable');
    }

    public function test_zero_page_views_have_no_conversion_divide_by_zero(): void
    {
        $empty = $this->cloudflareResponse(['totals' => [['count' => 0, 'sum' => ['visits' => 0], 'avg' => ['sampleInterval' => 1]]]]);
        Http::fake(['https://api.cloudflare.com/client/v4/graphql' => Http::response($empty)]);
        $this->actingAs($this->superAdmin(), 'sanctum')
            ->getJson('/api/super-admin/landing/analytics?range=today')
            ->assertOk()->assertJsonPath('metrics.pageViews', 0)
            ->assertJsonPath('metrics.demoRequestsPerPageView', null);
    }

    public function test_cloudflare_rate_limit_is_explicitly_unavailable(): void
    {
        Http::fake(['https://api.cloudflare.com/client/v4/graphql' => Http::response(['errors' => [['message' => 'rate limited']]], 429)]);
        $this->actingAs($this->superAdmin(), 'sanctum')
            ->getJson('/api/super-admin/landing/analytics?range=30d')
            ->assertOk()->assertJsonPath('analyticsStatus', 'unavailable')
            ->assertJsonPath('metrics.pageViews', null);
    }

    public function test_last_good_analytics_are_marked_stale_after_upstream_failure(): void
    {
        Http::fakeSequence()->push($this->cloudflareResponse())->push(['message' => 'unavailable'], 503);
        $this->actingAs($this->superAdmin(), 'sanctum')->getJson('/api/super-admin/landing/analytics?range=7d')->assertOk()->assertJsonPath('analyticsStatus', 'fresh');
        $this->travel(11)->minutes();
        $this->getJson('/api/super-admin/landing/analytics?range=7d')->assertOk()->assertJsonPath('analyticsStatus', 'stale')->assertJsonPath('metrics.pageViews', 100);
    }
}
