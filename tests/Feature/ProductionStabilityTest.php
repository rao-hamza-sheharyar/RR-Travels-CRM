<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\WhatsappConversation;
use App\Models\WhatsappMessage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class ProductionStabilityTest extends TestCase
{
    use RefreshDatabase;

    public function test_login_route_is_named_for_framework_auth_redirects(): void
    {
        $this->assertNotNull(Route::getRoutes()->getByName('login'));
        $this->assertSame(url('/login'), route('login'));
    }

    public function test_unauthenticated_api_requests_return_json_401(): void
    {
        $this->getJson('/api/whatsapp/status')
            ->assertStatus(401)
            ->assertJsonPath('message', 'Unauthenticated.');
    }

    public function test_whatsapp_polling_endpoints_respond_quickly_for_small_pages(): void
    {
        $admin = User::factory()->create(['role' => 'Admin', 'subscription' => 'active', 'status' => 'Active']);
        $conversation = WhatsappConversation::create([
            'phone' => '+447700900111',
            'customer_name' => 'QA-DEMO-Performance',
            'status' => 'Open',
            'priority' => 'Normal',
            'last_message_at' => now(),
        ]);
        WhatsappMessage::create([
            'conversation_id' => $conversation->id,
            'direction' => 'inbound',
            'message_type' => 'text',
            'body' => 'QA-DEMO polling message',
            'status' => 'received',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        foreach ([
            '/api/whatsapp/status',
            '/api/whatsapp/conversations?paginated=1&mode=live&page=1&per_page=50',
            "/api/whatsapp/conversations/{$conversation->id}/messages?after_id=",
        ] as $uri) {
            $started = microtime(true);
            $this->actingAs($admin)->getJson($uri)->assertOk();
            $this->assertLessThan(1.0, microtime(true) - $started, "{$uri} should respond under one second in test data.");
        }
    }
}
