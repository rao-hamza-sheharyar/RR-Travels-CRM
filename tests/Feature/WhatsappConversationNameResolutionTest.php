<?php

namespace Tests\Feature;

use App\Models\WhatsappConversation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class WhatsappConversationNameResolutionTest extends TestCase
{
    use RefreshDatabase;

    public function test_webhook_profile_name_replaces_generic_conversation_name(): void
    {
        config(['services.whatsapp.app_secret' => '']);

        WhatsappConversation::create([
            'customer_name' => 'WhatsApp Customer',
            'phone' => '+923001234567',
            'status' => 'Open',
            'priority' => 'Normal',
        ]);

        $this->postJson('/webhooks/whatsapp', $this->messagePayload(
            messageId: 'wamid.name.generic.1',
            customerNumber: '923001234567',
            profileName: 'Muhammad Bilal',
            body: 'A.O.A'
        ))->assertOk();

        $this->assertDatabaseHas('whatsapp_conversations', [
            'phone' => '+923001234567',
            'customer_name' => 'Muhammad Bilal',
        ]);
    }

    public function test_manual_crm_customer_name_is_not_overwritten_by_weaker_webhook_name(): void
    {
        config(['services.whatsapp.app_secret' => '']);

        $customerId = DB::table('crm_customers')->insertGetId([
            'name' => 'Rao Rashid Hameed',
            'phone' => '+923009998887',
            'email' => null,
            'city' => null,
            'passport_no' => null,
            'customer_type' => 'Individual',
            'last_trip' => null,
            'lifetime_value' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        WhatsappConversation::create([
            'customer_id' => $customerId,
            'customer_name' => 'Rao Rashid Hameed',
            'phone' => '+923009998887',
            'status' => 'Open',
            'priority' => 'Normal',
        ]);

        $this->postJson('/webhooks/whatsapp', $this->messagePayload(
            messageId: 'wamid.name.manual.1',
            customerNumber: '923009998887',
            profileName: 'Rao',
            body: 'Need ticket to Casablanca'
        ))->assertOk();

        $this->assertDatabaseHas('whatsapp_conversations', [
            'phone' => '+923009998887',
            'customer_id' => $customerId,
            'customer_name' => 'Rao Rashid Hameed',
        ]);
    }

    private function messagePayload(string $messageId, string $customerNumber, string $profileName, string $body): array
    {
        return [
            'object' => 'whatsapp_business_account',
            'entry' => [[
                'changes' => [[
                    'field' => 'messages',
                    'value' => [
                        'metadata' => [
                            'display_phone_number' => '+44 20 7078 8885',
                            'phone_number_id' => '148561325006303',
                        ],
                        'contacts' => [[
                            'wa_id' => $customerNumber,
                            'profile' => ['name' => $profileName],
                        ]],
                        'messages' => [[
                            'id' => $messageId,
                            'from' => $customerNumber,
                            'timestamp' => '1780000000',
                            'type' => 'text',
                            'text' => ['body' => $body],
                        ]],
                    ],
                ]],
            ]],
        ];
    }
}
