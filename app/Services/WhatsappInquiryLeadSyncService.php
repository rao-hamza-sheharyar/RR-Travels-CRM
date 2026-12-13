<?php

namespace App\Services;

use App\Models\WhatsappConversation;
use App\Models\WhatsappMessage;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class WhatsappInquiryLeadSyncService
{
    public function __construct(
        private LeadInquiryService $leadInquiries,
        private WhatsappMessageTextResolver $messageTextResolver,
        private WhatsappCustomerMatcher $matcher,
    ) {}

    public function syncConversation(WhatsappConversation|int $conversation, bool $dryRun = false): array
    {
        $conversation = $conversation instanceof WhatsappConversation
            ? $conversation->fresh()
            : WhatsappConversation::query()->find($conversation);

        if (! $conversation) {
            return ['error' => 'conversation_not_found'];
        }

        $firstInbound = $this->inboundMessages($conversation->id, 'asc')->first();
        $latestInbound = $this->inboundMessages($conversation->id, 'desc')->first();

        if (! $latestInbound) {
            return ['conversation_id' => $conversation->id, 'skipped' => 'no_inbound_message'];
        }

        $existingLead = $this->findLead($conversation);
        $targetAgentId = $this->targetAgentId($conversation, $existingLead);

        if ($dryRun) {
            return [
                'conversation_id' => $conversation->id,
                'lead_id' => $existingLead?->id,
                'would_create' => ! $existingLead,
                'would_sync_assignment' => $this->assignmentNeedsSync($existingLead, $conversation, $targetAgentId),
                'would_assign_to' => $targetAgentId,
                'left_unassigned' => ! $existingLead && ! $targetAgentId,
            ];
        }

        $preview = $this->messagePreview($latestInbound);
        $messageAt = $this->messageAt($latestInbound) ?: now();
        $created = false;

        if ($existingLead) {
            $leadId = (int) $existingLead->id;
            $updates = [
                'whatsapp_conversation_id' => $conversation->id,
                'latest_message' => $preview,
                'last_message_at' => $messageAt,
                'updated_at' => now(),
            ];
            $digits = $this->digits((string) $conversation->phone);
            if ($digits !== '' && blank($existingLead->normalized_phone ?? null)) {
                $updates['normalized_phone'] = $digits;
            }
            if (blank($existingLead->phone ?? null)) {
                $updates['phone'] = $conversation->phone;
            }
            if (blank($existingLead->customer_id ?? null) && $conversation->customer_id) {
                $updates['customer_id'] = $conversation->customer_id;
            }
            if ($firstInbound && blank($existingLead->first_message ?? null)) {
                $updates['first_message'] = $this->messagePreview($firstInbound);
            }
            if ($firstInbound && blank($existingLead->first_inquiry_at ?? null)) {
                $updates['first_inquiry_at'] = $this->messageAt($firstInbound)?->toDateTimeString();
            }
            $updates['last_customer_message_at'] = $messageAt;
            if ($this->isActiveInquiry((string) ($existingLead->inquiry_status ?? 'new')) && ($existingLead->assigned_agent_id ?? null)) {
                $updates['follow_up_status'] = 'agent_reply_pending';
                $updates['follow_up_due_at'] = $messageAt->copy()->addDay();
            }

            DB::table('crm_leads')->where('id', $leadId)->update($updates);
        } else {
            $leadId = $this->leadInquiries->syncWhatsappInbound($conversation, $preview, [
                ...(is_array($latestInbound->payload) ? $latestInbound->payload : []),
                '_inquiry_timestamp' => $latestInbound->whatsapp_timestamp ?? $latestInbound->created_at,
            ]);
            $created = true;
        }

        WhatsappConversation::query()->where('id', $conversation->id)->update(['lead_id' => $leadId, 'updated_at' => now()]);
        $this->clearDuplicateConversationLeadLinks($conversation->id, $leadId);

        $assignmentSynced = false;
        $leadAfterSync = DB::table('crm_leads')->where('id', $leadId)->first();
        $conversationAfterSync = WhatsappConversation::query()->find($conversation->id);
        $targetAgentId = $this->targetAgentId($conversationAfterSync ?: $conversation, $leadAfterSync ?: $existingLead);
        if ($this->assignmentNeedsSync($leadAfterSync, $conversationAfterSync ?: $conversation, $targetAgentId)) {
            $this->leadInquiries->assignLead($leadId, $targetAgentId);
            $assignmentSynced = true;
            $signature = $this->latestAgentSignature($conversation->id);
            if ($signature && (int) ($signature['agent_id'] ?? 0) === (int) $targetAgentId) {
                Log::info('WhatsApp conversation assigned from agent signature.', [
                    'conversation_id' => $conversation->id,
                    'lead_id' => $leadId,
                    'agent_id' => $targetAgentId,
                    'agent_name' => $signature['agent_name'] ?? null,
                    'message_id' => $signature['message_id'] ?? null,
                    'reason' => $signature['reason'] ?? null,
                ]);
            }
        }

        return [
            'conversation_id' => $conversation->id,
            'lead_id' => $leadId,
            'created' => $created,
            'assignment_synced' => $assignmentSynced,
            'left_unassigned' => $created && ! $targetAgentId,
        ];
    }

    public function audit(?Carbon $fromDate = null, ?int $conversationId = null): array
    {
        $conversationIds = $this->inboundConversationIds($fromDate, $conversationId);
        $missing = [];
        $assignmentDiffs = 0;

        foreach ($conversationIds as $id) {
            $conversation = WhatsappConversation::query()->find($id);
            if (! $conversation) {
                continue;
            }

            $lead = $this->findLead($conversation);
            if (! $lead) {
                $missing[] = ['id' => $conversation->id, 'phone' => $conversation->phone];
                continue;
            }

            if ($conversation->assigned_to && (int) ($lead->assigned_agent_id ?? 0) !== (int) $conversation->assigned_to) {
                $assignmentDiffs++;
            }
        }

        $whatsappLeadQuery = DB::table('crm_leads')->whereIn('source', ['whatsapp', 'whatsapp_campaign_response']);

        return [
            'inbound_whatsapp_conversations' => $conversationIds->count(),
            'whatsapp_leads' => (clone $whatsappLeadQuery)->count(),
            'inbound_conversations_without_lead' => count($missing),
            'leads_without_conversation_link' => (clone $whatsappLeadQuery)->whereNull('whatsapp_conversation_id')->count(),
            'assignment_mismatches' => $assignmentDiffs,
            'unassigned_fresh_whatsapp_leads' => (clone $whatsappLeadQuery)->whereNull('assigned_agent_id')->count(),
            'sample_missing' => array_slice($missing, 0, 10),
        ];
    }

    public function inboundConversationIds(?Carbon $fromDate = null, ?int $conversationId = null)
    {
        $query = DB::table('whatsapp_messages')
            ->where('direction', 'inbound')
            ->whereNotNull('conversation_id');

        if ($fromDate) {
            $query->whereRaw('COALESCE(whatsapp_timestamp, created_at) >= ?', [$fromDate->toDateTimeString()]);
        }

        if ($conversationId) {
            $query->where('conversation_id', $conversationId);
        }

        return $query->distinct()->orderBy('conversation_id')->pluck('conversation_id');
    }

    public function latestAgentMention(int $conversationId): ?int
    {
        $match = $this->latestAgentSignature($conversationId);

        return $match ? (int) $match['agent_id'] : null;
    }

    public function latestAgentSignature(int $conversationId): ?array
    {
        $users = $this->activeAgentUsers();

        if ($users->isEmpty()) {
            return null;
        }

        $messages = DB::table('whatsapp_messages')
            ->where('conversation_id', $conversationId)
            ->whereIn('direction', ['outbound_admin', 'outbound_app'])
            ->orderByRaw('COALESCE(sent_at, whatsapp_timestamp, created_at) DESC')
            ->orderByDesc('id')
            ->limit(100)
            ->get();

        foreach ($messages as $message) {
            if ($message->direction === 'outbound_admin' && $message->created_by) {
                $createdBy = $users->firstWhere('id', (int) $message->created_by);
                if ($createdBy) {
                    return [
                        'agent_id' => (int) $createdBy->id,
                        'agent_name' => (string) $createdBy->name,
                        'message_id' => (int) $message->id,
                        'direction' => (string) $message->direction,
                        'body' => (string) ($message->body ?? ''),
                        'reason' => 'crm_sender',
                    ];
                }
            }

            if ($message->direction === 'outbound_app') {
                $agent = $this->detectAgentInText((string) ($message->body ?? ''), $users);
                if ($agent) {
                    return [
                        'agent_id' => (int) $agent->id,
                        'agent_name' => (string) $agent->name,
                        'message_id' => (int) $message->id,
                        'direction' => (string) $message->direction,
                        'body' => (string) ($message->body ?? ''),
                        'reason' => 'business_app_signature',
                    ];
                }
            }
        }

        return null;
    }

    public function assignmentPreview(WhatsappConversation|int $conversation): array
    {
        $conversation = $conversation instanceof WhatsappConversation
            ? $conversation->fresh()
            : WhatsappConversation::query()->find($conversation);

        if (! $conversation) {
            return ['error' => 'conversation_not_found'];
        }

        $lead = $this->findLead($conversation);
        $signature = $this->latestAgentSignature($conversation->id);
        $targetAgentId = $this->targetAgentId($conversation, $lead);
        $currentAssigned = (int) ($conversation->assigned_to ?? 0) ?: null;
        $leadAssigned = (int) ($lead->assigned_agent_id ?? 0) ?: null;
        $needsAction = $targetAgentId && (! $currentAssigned || ! $leadAssigned) && $this->assignmentNeedsSync($lead, $conversation, $targetAgentId);

        return [
            'conversation_id' => (int) $conversation->id,
            'phone' => (string) $conversation->phone,
            'current_assigned_agent_id' => $currentAssigned,
            'lead_id' => $lead?->id ? (int) $lead->id : null,
            'lead_assigned_agent_id' => $leadAssigned,
            'detected_agent_id' => $signature['agent_id'] ?? null,
            'detected_agent_name' => $signature['agent_name'] ?? null,
            'matched_message_id' => $signature['message_id'] ?? null,
            'matched_message_body' => $signature['body'] ?? null,
            'reason' => $signature['reason'] ?? null,
            'action_needed' => (bool) $needsAction,
        ];
    }
    private function isActiveInquiry(string $status): bool
    {
        return in_array($status, ['new', 'assigned', 'contacted', 'quoted', 'follow_up', 'pending'], true);
    }

    private function inboundMessages(int $conversationId, string $direction = 'asc')
    {
        return WhatsappMessage::query()
            ->where('conversation_id', $conversationId)
            ->where('direction', 'inbound')
            ->orderByRaw('COALESCE(whatsapp_timestamp, created_at) '.($direction === 'desc' ? 'DESC' : 'ASC'))
            ->orderBy('id', $direction === 'desc' ? 'desc' : 'asc');
    }

    private function findLead(WhatsappConversation $conversation): ?object
    {
        $digits = $this->digits((string) $conversation->phone);
        $currentLead = null;

        if ($conversation->lead_id) {
            $currentLead = DB::table('crm_leads')->where('id', $conversation->lead_id)->first();
        }

        $linkedLead = DB::table('crm_leads')->where('whatsapp_conversation_id', $conversation->id)->latest('id')->first();
        $currentLead ??= $linkedLead;

        if ($digits === '') {
            return $currentLead;
        }

        $preferred = $this->findPreferredLeadByPhone($digits);
        if ($preferred && (! $currentLead || in_array($preferred->source, ['meta_ads', 'google_sheet', 'meta_lead_form'], true))) {
            return $preferred;
        }

        return $currentLead ?: $preferred;
    }

    private function findPreferredLeadByPhone(string $digits): ?object
    {
        $suffix = substr($digits, -8);

        return DB::table('crm_leads')
            ->where(function ($query) use ($digits, $suffix): void {
                $query->where('normalized_phone', $digits)
                    ->orWhereRaw($this->phoneDigitsSql('phone').' = ?', [$digits]);

                if ($suffix !== '') {
                    $query->orWhere('normalized_phone', 'like', '%'.$suffix)
                        ->orWhere('phone', 'like', '%'.$suffix);
                }
            })
            ->orderByRaw("CASE WHEN source IN ('meta_ads','google_sheet','meta_lead_form') THEN 0 WHEN source IN ('whatsapp','whatsapp_campaign_response') THEN 1 ELSE 2 END")
            ->orderByDesc('first_inquiry_at')
            ->orderByDesc('id')
            ->first();
    }

    private function phoneDigitsSql(string $column): string
    {
        return "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE({$column}, 'p:', ''), 'P:', ''), '+', ''), ' ', ''), '-', ''), '(', ''), ')', ''), '.', '')";
    }
    private function targetAgentId(WhatsappConversation $conversation, ?object $lead): ?int
    {
        $existingLeadAssignment = (int) ($lead->assigned_agent_id ?? 0) ?: null;
        if ($existingLeadAssignment) {
            return $existingLeadAssignment;
        }

        $conversationAssignment = (int) ($conversation->assigned_to ?? 0) ?: null;
        if ($conversationAssignment && $this->isAssignableAgent($conversationAssignment)) {
            return $conversationAssignment;
        }

        return $this->latestAgentMention($conversation->id);
    }

    private function assignmentNeedsSync(?object $lead, WhatsappConversation $conversation, ?int $targetAgentId): bool
    {
        if (! $targetAgentId) {
            return false;
        }

        $leadAssignment = (int) ($lead->assigned_agent_id ?? 0) ?: null;
        $conversationAssignment = (int) ($conversation->assigned_to ?? 0) ?: null;

        if ($leadAssignment && $leadAssignment !== $targetAgentId) {
            return false;
        }

        return $leadAssignment !== $targetAgentId || $conversationAssignment !== $targetAgentId;
    }

    private function isAssignableAgent(int $userId): bool
    {
        return DB::table('users')
            ->where('id', $userId)
            ->where('role', 'Agent')
            ->where(function ($query): void {
                $query->whereNull('status')->orWhere('status', 'Active');
            })
            ->exists();
    }

    private function activeAgentUsers()
    {
        return DB::table('users')
            ->where('role', 'Agent')
            ->where(function ($query): void {
                $query->whereNull('status')->orWhere('status', 'Active');
            })
            ->get(['id', 'name']);
    }

    private function detectAgentInText(string $text, $users): ?object
    {
        $text = trim($text);

        if ($text === '') {
            return null;
        }

        foreach ($users as $user) {
            $name = trim((string) $user->name);
            if ($name === '') {
                continue;
            }

            $parts = preg_split('/\s+/', $name) ?: [];
            $candidates = array_values(array_unique(array_filter([$name, $parts[0] ?? null])));

            foreach ($candidates as $candidate) {
                if (preg_match('/(?<![a-z0-9])'.preg_quote(strtolower($candidate), '/').'(?![a-z0-9])/i', $text)) {
                    return $user;
                }
            }
        }

        return null;
    }
    private function clearDuplicateConversationLeadLinks(int $conversationId, int $canonicalLeadId): void
    {
        DB::table('crm_leads')
            ->where('whatsapp_conversation_id', $conversationId)
            ->where('id', '!=', $canonicalLeadId)
            ->update([
                'whatsapp_conversation_id' => null,
                'updated_at' => now(),
            ]);
    }

    private function messagePreview(WhatsappMessage $message): string
    {
        $preview = trim($this->messageTextResolver->forModel($message));

        return $preview !== '' ? $preview : '[Unsupported WhatsApp message]';
    }

    private function messageAt(WhatsappMessage $message): ?Carbon
    {
        return $message->whatsapp_timestamp ?: $message->sent_at ?: $message->created_at;
    }

    private function digits(string $phone): string
    {
        $normalized = $this->matcher->normalize($phone);

        return preg_replace('/\D+/', '', $normalized) ?: '';
    }
}
