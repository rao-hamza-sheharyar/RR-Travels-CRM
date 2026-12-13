<?php

namespace Tests\Feature;

use App\Jobs\ProcessTelnyxWebhook;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class TelnyxOmnichannelTest extends TestCase
{
    use RefreshDatabase;

    public function test_valid_signed_messaging_webhook_is_stored_once_and_queued(): void
    {
        Queue::fake();
        [$publicKey, $secretKey] = $this->signingKeys();
        config()->set('telnyx.public_key', base64_encode($publicKey));

        $body = json_encode([
            'data' => [
                'record_type' => 'event',
                'event_type' => 'message.received',
                'id' => 'evt-telnyx-001',
                'occurred_at' => now()->toIso8601String(),
                'payload' => [
                    'id' => 'msg-telnyx-001',
                    'direction' => 'inbound',
                    'type' => 'SMS',
                    'from' => ['phone_number' => '+447700900111'],
                    'to' => [['phone_number' => '+442046206160']],
                    'text' => 'Test inbound SMS',
                ],
            ],
        ], JSON_UNESCAPED_SLASHES);
        $timestamp = (string) now()->timestamp;
        $signature = base64_encode(sodium_crypto_sign_detached($timestamp.'|'.$body, $secretKey));

        $response = $this->call('POST', '/webhooks/telnyx/messaging', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_TELNYX_SIGNATURE_ED25519' => $signature,
            'HTTP_TELNYX_TIMESTAMP' => $timestamp,
        ], $body);

        $response->assertStatus(202)->assertJson([
            'received' => true,
            'duplicate' => false,
            'event_id' => 'evt-telnyx-001',
        ]);
        $this->assertDatabaseHas('telnyx_webhook_events', [
            'event_id' => 'evt-telnyx-001',
            'event_type' => 'message.received',
            'channel' => 'messaging',
            'provider_id' => 'msg-telnyx-001',
        ]);
        Queue::assertPushed(ProcessTelnyxWebhook::class, 1);

        Queue::fake();
        $duplicate = $this->call('POST', '/webhooks/telnyx/messaging', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_TELNYX_SIGNATURE_ED25519' => $signature,
            'HTTP_TELNYX_TIMESTAMP' => $timestamp,
        ], $body);

        $duplicate->assertStatus(202)->assertJson(['duplicate' => true]);
        $this->assertSame(1, DB::table('telnyx_webhook_events')->where('event_id', 'evt-telnyx-001')->count());
        Queue::assertNothingPushed();
    }

    public function test_invalid_telnyx_signature_is_rejected(): void
    {
        [$publicKey] = $this->signingKeys();
        config()->set('telnyx.public_key', base64_encode($publicKey));
        $body = json_encode(['data' => ['id' => 'evt-invalid', 'event_type' => 'message.received', 'payload' => []]]);

        $response = $this->call('POST', '/webhooks/telnyx/messaging', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_TELNYX_SIGNATURE_ED25519' => base64_encode(str_repeat('x', SODIUM_CRYPTO_SIGN_BYTES)),
            'HTTP_TELNYX_TIMESTAMP' => (string) now()->timestamp,
        ], $body);

        $response->assertStatus(403);
        $this->assertDatabaseMissing('telnyx_webhook_events', ['event_id' => 'evt-invalid']);
    }

    public function test_whatsapp_and_telnyx_status_routes_report_telnyx_cutover(): void
    {
        $admin = User::factory()->create([
            'role' => 'Admin',
            'subscription' => 'active',
            'status' => 'Active',
        ]);
        config()->set('telnyx.enabled', true);
        config()->set('telnyx.api_key', 'test-api-key');
        config()->set('telnyx.phone_number', '+442046206160');
        config()->set('telnyx.whatsapp_enabled', true);

        $this->actingAs($admin)
            ->getJson('/api/telnyx/status')
            ->assertOk()
            ->assertJsonPath('provider', 'telnyx')
            ->assertJsonPath('legacy_twilio_runtime_enabled', false)
            ->assertJsonPath('legacy_360dialog_runtime_enabled', false);

        $this->actingAs($admin)
            ->getJson('/api/whatsapp/status')
            ->assertOk()
            ->assertJsonPath('provider', 'telnyx')
            ->assertJsonPath('phone_number', '+442046206160');
    }

    private function signingKeys(): array
    {
        $pair = sodium_crypto_sign_keypair();

        return [
            sodium_crypto_sign_publickey($pair),
            sodium_crypto_sign_secretkey($pair),
        ];
    }
}
