<?php

namespace Tests\Feature;

use App\Mail\DemoRequestReceived;
use App\Models\DemoRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

class DemoRequestTest extends TestCase
{
    use RefreshDatabase;

    private int $requestIp = 10;

    private const FLEET_SIZES = [
        "1 \u{00E0} 9 v\u{00E9}hicules",
        "10 \u{00E0} 25 v\u{00E9}hicules",
        "26 \u{00E0} 50 v\u{00E9}hicules",
        "Plus de 50 v\u{00E9}hicules",
    ];

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        RateLimiter::clear('demo-global');
        RateLimiter::clear('demo-ip:'.hash('sha256', '127.0.0.1'));
        config(['services.demo_requests.recipient' => 'leads@transpory.online']);
        config(['services.demo_requests.notifications_enabled' => true]);
        config(['mail.default' => 'smtp']);
        Mail::fake();
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'schoolName' => "\u{00C9}cole D\u{00E9}mo",
            'city' => 'Casablanca',
            'email' => 'contact@example.com',
            'fleetSize' => self::FLEET_SIZES[0],
        ], $overrides);
    }

    private function submit(array $payload)
    {
        $this->requestIp++;

        return $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.'.$this->requestIp])
            ->postJson('/api/demo-requests', $payload);
    }

    public function test_public_valid_request_is_persisted_and_notified_to_fixed_mailbox(): void
    {
        $this->submit($this->payload())
            ->assertCreated()
            ->assertExactJson(['message' => 'Demo request received.']);

        $this->assertDatabaseHas('demo_requests', [
            'school_name' => "\u{00C9}cole D\u{00E9}mo",
            'city' => 'Casablanca',
            'email' => 'contact@example.com',
            'fleet_size' => self::FLEET_SIZES[0],
            'status' => 'new',
        ]);
        Mail::assertSent(DemoRequestReceived::class, fn ($mail) => $mail->hasTo('leads@transpory.online')
            && $mail->envelope()->subject === 'New Transpory demo request');
    }

    public function test_every_frontend_fleet_size_value_is_accepted_and_preserved(): void
    {
        $frontend = file_get_contents(base_path('../../Transpory Landing Page/src/components/DemoModal.tsx'));
        $this->assertIsString($frontend);

        foreach (self::FLEET_SIZES as $index => $fleetSize) {
            $this->assertStringContainsString($fleetSize, $frontend);
            $this->submit($this->payload([
                'fleetSize' => $fleetSize,
                'email' => 'contact'.$index.'@example.com',
            ]))->assertCreated();
        }

        $this->assertSame(self::FLEET_SIZES, DemoRequest::query()->orderBy('id')->pluck('fleet_size')->all());
    }

    public function test_missing_fields_invalid_email_unknown_fields_and_wrong_types_are_rejected(): void
    {
        $this->submit([])->assertUnprocessable();
        $this->submit($this->payload(['email' => 'invalid']))->assertUnprocessable();
        $this->submit($this->payload(['extra' => 'value']))->assertUnprocessable();
        foreach (['schoolName', 'city', 'email', 'fleetSize'] as $field) {
            $this->submit($this->payload([$field => ['unexpected']]))->assertUnprocessable();
            $this->submit($this->payload([$field => ['nested' => 'object']]))->assertUnprocessable();
        }
    }

    public function test_oversized_fields_and_control_characters_are_rejected(): void
    {
        $this->submit($this->payload(['schoolName' => str_repeat('a', 161)]))->assertUnprocessable();
        $this->submit($this->payload(['city' => str_repeat('a', 41)]))->assertUnprocessable();
        $this->submit($this->payload(['email' => str_repeat('a', 249).'@x.com']))->assertUnprocessable();
        $this->submit($this->payload(['schoolName' => "School\r\nBcc: victim@example.com"]))->assertUnprocessable();
        $this->submit($this->payload(['email' => "valid@example.com\r\nBcc: victim@example.com"]))->assertUnprocessable();
    }

    public function test_payload_limit_and_json_content_type_are_enforced(): void
    {
        $this->call('POST', '/api/demo-requests', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'CONTENT_LENGTH' => '4097',
        ], str_repeat(' ', 4097))->assertStatus(413);

        $this->call('POST', '/api/demo-requests', [], [], [], ['CONTENT_TYPE' => 'text/plain'], '{}')
            ->assertStatus(415);
    }

    public function test_duplicate_fingerprint_is_blocked_for_ten_minutes(): void
    {
        $this->submit($this->payload())->assertCreated();
        $this->submit($this->payload([
            'schoolName' => "  \u{00C9}COLE   D\u{00C9}MO ",
            'city' => ' casablanca ',
            'email' => 'CONTACT@example.com',
        ]))->assertStatus(429);

        $this->assertDatabaseCount('demo_requests', 1);
    }

    public function test_per_ip_rate_limit_returns_429(): void
    {
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $this->postJson('/api/demo-requests', $this->payload([
                'email' => 'person'.$attempt.'@example.com',
                'city' => 'Rabat',
            ]))->assertCreated();
        }

        $this->postJson('/api/demo-requests', $this->payload([
            'email' => 'person4@example.com',
            'city' => 'Agadir',
        ]))->assertStatus(429);
    }

    public function test_notification_failure_does_not_lose_the_database_lead(): void
    {
        Mail::shouldReceive('to')->once()->with('leads@transpory.online')->andThrow(new \RuntimeException('private mail failure'));

        $this->postJson('/api/demo-requests', $this->payload())->assertCreated();
        $this->assertDatabaseCount('demo_requests', 1);
    }

    public function test_notifications_can_be_disabled_without_blocking_lead_persistence(): void
    {
        config(['services.demo_requests.notifications_enabled' => false]);

        $this->submit($this->payload())->assertCreated();

        $this->assertDatabaseCount('demo_requests', 1);
        Mail::assertNothingSent();
    }

    public function test_log_mailer_is_never_used_for_demo_notifications(): void
    {
        config(['mail.default' => 'log']);

        $this->submit($this->payload())->assertCreated();

        $this->assertDatabaseCount('demo_requests', 1);
        Mail::assertNothingSent();
    }

    public function test_request_cannot_control_mail_routing_or_headers(): void
    {
        $this->postJson('/api/demo-requests', $this->payload([
            'to' => 'attacker@example.com',
            'from' => 'attacker@example.com',
            'replyTo' => 'attacker@example.com',
            'subject' => 'Injected',
            'cc' => ['attacker@example.com'],
            'bcc' => ['attacker@example.com'],
            'headers' => ['X-Test' => 'injected'],
        ]))->assertUnprocessable();

        Mail::assertNothingSent();
    }

    public function test_cors_allows_production_origin_and_rejects_other_origins(): void
    {
        $this->withHeaders([
            'Origin' => 'https://transpory.online',
            'Access-Control-Request-Method' => 'POST',
            'Access-Control-Request-Headers' => 'content-type',
        ])->options('/api/demo-requests')->assertHeader('Access-Control-Allow-Origin', 'https://transpory.online');

        $response = $this->withHeaders([
            'Origin' => 'https://attacker.example',
            'Access-Control-Request-Method' => 'POST',
            'Access-Control-Request-Headers' => 'content-type',
        ])->options('/api/demo-requests');
        $this->assertNotSame('https://attacker.example', $response->headers->get('Access-Control-Allow-Origin'));
    }
}
