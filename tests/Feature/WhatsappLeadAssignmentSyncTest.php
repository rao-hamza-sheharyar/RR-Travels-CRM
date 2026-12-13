<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\WhatsappConversation;
use App\Models\WhatsappMessage;
use App\Services\LeadInquiryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class WhatsappLeadAssignmentSyncTest extends TestCase
{
    use RefreshDatabase;

    public function test_business_app_agent_signature_assigns_unassigned_lead(): void
    {
        $sam = $this->agent('Sam');
        [$leadId, $conversation] = $this->leadAndConversation();
        $messageAt = Carbon::parse('2026-07-06 10:00:00');

        WhatsappMessage::create([
            'conversation_id' => $conversation->id,
            'whatsapp_message_id' => 'wamid.app.sam',
            'direction' => 'outbound_app',
            'message_type' => 'text',
            'body' => 'Hi this is Sam from rrtravels.',
            'status' => 'sent',
            'payload' => [],
            'customer_number' => $conversation->phone,
            'whatsapp_timestamp' => $messageAt,
            'sent_at' => $messageAt,
        ]);

        app(LeadInquiryService::class)->markAppReply($conversation->fresh(), 'Hi this is Sam from rrtravels.', $messageAt);

        $lead = DB::table('crm_leads')->where('id', $leadId)->first();
        $this->assertSame($sam->id, (int) $lead->assigned_agent_id);
        $this->assertSame($sam->id, (int) $conversation->fresh()->assigned_to);
        $this->assertSame('waiting_customer', $lead->follow_up_status);
        $this->assertSame('Hi this is Sam from rrtravels.', $lead->latest_message);
    }

    public function test_business_app_signature_does_not_overwrite_existing_assignment(): void
    {
        $sam = $this->agent('Sam');
        $jenny = $this->agent('Jenny');
        [$leadId, $conversation] = $this->leadAndConversation(['assigned_agent_id' => $jenny->id]);
        $conversation->update(['assigned_to' => $jenny->id]);
        $messageAt = Carbon::parse('2026-07-06 10:15:00');

        app(LeadInquiryService::class)->markAppReply($conversation->fresh(), 'Sam here from RR Travels', $messageAt);

        $lead = DB::table('crm_leads')->where('id', $leadId)->first();
        $this->assertSame($jenny->id, (int) $lead->assigned_agent_id);
        $this->assertNotSame($sam->id, (int) $lead->assigned_agent_id);
        $this->assertSame('Sam here from RR Travels', $lead->latest_message);
    }

    public function test_crm_outbound_reply_assigns_unassigned_lead_to_logged_in_agent(): void
    {
        $agent = $this->agent('Peter');
        [$leadId, $conversation] = $this->leadAndConversation();
        $messageAt = Carbon::parse('2026-07-06 11:00:00');
        WhatsappMessage::create([
            'conversation_id' => $conversation->id,
            'direction' => 'outbound_admin',
            'message_type' => 'text',
            'body' => 'This is Peter from RR Travels.',
            'status' => 'sent',
            'payload' => [],
            'created_by' => $agent->id,
            'sent_at' => $messageAt,
        ]);

        app(LeadInquiryService::class)->markConversationHandled($conversation->fresh(), $agent->id, true, 'This is Peter from RR Travels.', $messageAt);

        $lead = DB::table('crm_leads')->where('id', $leadId)->first();
        $this->assertSame($agent->id, (int) $lead->assigned_agent_id);
        $this->assertSame($agent->id, (int) $conversation->fresh()->assigned_to);
        $this->assertSame('waiting_customer', $lead->follow_up_status);
        $this->assertSame('This is Peter from RR Travels.', $lead->latest_message);
    }

    public function test_customer_reply_after_agent_keeps_assignment_and_requires_agent_reply(): void
    {
        $agent = $this->agent('Zoya');
        [$leadId, $conversation] = $this->leadAndConversation(['assigned_agent_id' => $agent->id]);
        $conversation->update(['assigned_to' => $agent->id]);
        $agentAt = Carbon::parse('2026-07-06 09:00:00');
        $customerAt = Carbon::parse('2026-07-06 09:20:00');

        WhatsappMessage::create([
            'conversation_id' => $conversation->id,
            'direction' => 'outbound_admin',
            'message_type' => 'text',
            'body' => 'Please share your dates.',
            'status' => 'sent',
            'payload' => [],
            'created_by' => $agent->id,
            'sent_at' => $agentAt,
        ]);
        app(LeadInquiryService::class)->markConversationHandled($conversation->fresh(), $agent->id, true, 'Please share your dates.', $agentAt);

        app(LeadInquiryService::class)->syncWhatsappInbound($conversation->fresh(), 'I want to travel next week', ['timestamp' => $customerAt->timestamp]);

        $lead = DB::table('crm_leads')->where('id', $leadId)->first();
        $this->assertSame($agent->id, (int) $lead->assigned_agent_id);
        $this->assertSame('agent_reply_pending', $lead->follow_up_status);
        $this->assertSame('I want to travel next week', $lead->latest_message);
    }

    private function agent(string $name): User
    {
        return User::create([
            'name' => $name,
            'email' => strtolower(str_replace(' ', '.', $name)).'@example.test',
            'password' => 'Password@12345',
            'role' => 'Agent',
            'subscription' => 'active',
            'status' => 'Active',
        ]);
    }

    private function leadAndConversation(array $leadOverrides = []): array
    {
        $conversation = WhatsappConversation::create([
            'customer_name' => 'Bob Deen-Kamara',
            'phone' => '+447403159295',
            'status' => 'Open',
            'priority' => 'Normal',
        ]);
        $leadId = DB::table('crm_leads')->insertGetId(array_merge([
            'name' => 'Bob Deen-Kamara',
            'phone' => '+447403159295',
            'normalized_phone' => '447403159295',
            'source' => 'whatsapp',
            'stage' => 'New Lead',
            'inquiry_status' => 'new',
            'latest_message' => 'Hello! I filled in your form.',
            'first_message' => 'Hello! I filled in your form.',
            'first_inquiry_at' => now()->subHour(),
            'last_message_at' => now()->subHour(),
            'whatsapp_conversation_id' => $conversation->id,
            'created_at' => now()->subHour(),
            'updated_at' => now()->subHour(),
        ], $leadOverrides));
        $conversation->update(['lead_id' => $leadId]);

        return [$leadId, $conversation->fresh()];
    }
}
