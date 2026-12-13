<?php

namespace App\Services;

use App\Models\WhatsappConversation;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class LeadInquiryService
{
    public function __construct(private WhatsappCustomerMatcher $matcher, private LeadSourceDateResolver $sourceDates) {}

    public function syncWhatsappInbound(WhatsappConversation $conversation, string $message, array $payload = []): int
    {
        $phone = $this->normalizedPhone($conversation->phone);
        $lead = $conversation->lead_id ? DB::table('crm_leads')->find($conversation->lead_id) : null;
        $lead ??= $this->findDuplicate($phone, null);
        $now = now();
        $messageAt = $this->whatsappMessageAt($payload) ?? $now;
        $source = $this->isCampaignResponse($payload) ? 'whatsapp_campaign_response' : 'whatsapp';
        $interest = $this->detectInterest($message);
        $customerId = $conversation->customer_id ?: $this->customerId($phone, null);

        $values = [
            'name' => $conversation->customer_name ?: $conversation->phone,
            'phone' => $conversation->phone,
            'normalized_phone' => $phone ?: null,
            'customer_id' => $customerId,
            'whatsapp_conversation_id' => $conversation->id,
            'source' => $source,
            'latest_message' => $message,
            'last_message_at' => $messageAt,
            'interest' => $interest,
            'updated_at' => $now,
        ];
        $this->addIfColumn($values, 'source_badges', $this->sourceBadgesJson($lead, $source));
        $this->addIfColumn($values, 'last_customer_message_at', $messageAt);

        if ($lead) {
            if (($lead->source ?? null) && ! in_array((string) $lead->source, ['whatsapp', 'whatsapp_campaign_response'], true)) {
                unset($values['source']);
            }
            $values['first_message'] = $lead->first_message ?: $message;
            $values['first_inquiry_at'] = $lead->first_inquiry_at ?: $messageAt;
            if ($this->isActiveStatus((string) ($lead->inquiry_status ?? 'new')) && $lead->assigned_agent_id) {
                $this->addIfColumn($values, 'follow_up_status', 'agent_reply_pending');
                $this->addIfColumn($values, 'follow_up_due_at', $messageAt->copy()->addDay());
            }
            DB::table('crm_leads')->where('id', $lead->id)->update($values);
            $leadId = (int) $lead->id;
        } else {
            $leadId = DB::table('crm_leads')->insertGetId($values + [
                'email' => null,
                'destination' => $interest ?: '',
                'stage' => 'New Lead',
                'owner' => null,
                'value' => 0,
                'notes' => 'Created automatically from WhatsApp inquiry.',
                'inquiry_status' => 'new',
                'first_message' => $message,
                'first_inquiry_at' => $messageAt,
                'created_at' => $messageAt,
            ]);
        }

        $conversation->update(['lead_id' => $leadId, 'customer_id' => $customerId]);
        if ($conversation->assigned_to) {
            $freshLead = DB::table('crm_leads')->where('id', $leadId)->first();
            if ($freshLead && ! $freshLead->assigned_agent_id) {
                $this->assignLead($leadId, (int) $conversation->assigned_to);
            }
        }
        $this->refreshLeadFollowUp($leadId);

        return $leadId;
    }

    public function markConversationHandled(WhatsappConversation $conversation, ?int $userId, bool $replied = false, ?string $message = null, ?Carbon $messageAt = null): void
    {
        if (! $conversation->lead_id || ! $userId) return;

        $lead = DB::table('crm_leads')->find($conversation->lead_id);
        if (! $lead) return;

        $messageAt ??= now();
        if ($replied && ! $lead->assigned_agent_id) {
            $this->assignLead((int) $lead->id, $userId, $userId);
            $lead = DB::table('crm_leads')->find($conversation->lead_id);
            if (! $lead) return;
        }

        $updates = ['handled_by' => $userId, 'last_handled_at' => $messageAt, 'updated_at' => now()];
        if ($replied && ! in_array($lead->inquiry_status, ['converted', 'lost', 'draft'], true)) {
            $updates['inquiry_status'] = 'contacted';
            $updates['first_response_at'] = $lead->first_response_at ?: $messageAt;
            $this->addIfColumn($updates, 'last_agent_message_at', $messageAt);
            $this->addIfColumn($updates, 'follow_up_status', 'waiting_customer');
            if (filled($message)) {
                $updates['latest_message'] = (string) $message;
                $updates['last_message_at'] = $messageAt;
            }
        }
        DB::table('crm_leads')->where('id', $lead->id)->update($updates);
        if ($replied) $this->refreshLeadFollowUp((int) $lead->id);
    }

    public function assignConversation(WhatsappConversation $conversation, ?int $agentId, ?int $assignedBy = null, ?Carbon $dueAt = null): void
    {
        if (! $conversation->lead_id) return;
        $this->assignLead((int) $conversation->lead_id, $agentId, $assignedBy, $dueAt);
    }

    // JOHN_UNASSIGNED_ATOMIC_ASSIGN_V1
    public function assignUnassignedLeadToJohn(
        int $leadId,
        int $johnId,
        int $assignedBy
    ): bool {
        $lead = DB::table('crm_leads')
            ->where('id', $leadId)
            ->whereNull('assigned_agent_id')
            ->lockForUpdate()
            ->first();

        if (! $lead) {
            return false;
        }

        // Preserve linked WhatsApp ownership.
        $linked = DB::table('whatsapp_conversations')
            ->where(function ($query) use ($lead, $leadId): void {
                $query->where('lead_id', $leadId);

                if ($lead->whatsapp_conversation_id) {
                    $query->orWhere(
                        'id',
                        $lead->whatsapp_conversation_id
                    );
                }
            })
            ->lockForUpdate()
            ->get(['id', 'assigned_to']);

        if ($linked->contains(
            fn ($row) => $row->assigned_to !== null
                && (int) $row->assigned_to !== $johnId
        )) {
            return false;
        }

        // Protect phone-matched conversations as well.
        $phone = $this->normalizedPhone(
            (string) ($lead->phone ?? '')
        );

        if ($phone !== '') {
            $ids = $this
                ->matchingUnlinkedWhatsappConversations($phone)
                ->pluck('id');

            if ($ids->isNotEmpty()) {
                $unlinked = DB::table('whatsapp_conversations')
                    ->whereIn('id', $ids)
                    ->lockForUpdate()
                    ->get(['id', 'lead_id', 'assigned_to']);

                if ($unlinked->contains(
                    fn ($row) => $row->lead_id === null
                        && $row->assigned_to !== null
                        && (int) $row->assigned_to !== $johnId
                )) {
                    return false;
                }
            }
        }

        // Atomic claim: other assigned inquiries cannot be stolen.
        $claimed = DB::table('crm_leads')
            ->where('id', $leadId)
            ->whereNull('assigned_agent_id')
            ->update([
                'assigned_agent_id' => $johnId,
            ]);

        if ($claimed !== 1) {
            return false;
        }

        // Existing CRM service retains normal status,
        // follow-up and WhatsApp assignment behavior.
        $this->assignLead($leadId, $johnId, $assignedBy);

        return true;
    }

    public function assignLead(int $leadId, ?int $agentId, ?int $assignedBy = null, ?Carbon $dueAt = null): void
    {
        $lead = DB::table('crm_leads')->where('id', $leadId)->first();
        if (! $lead) return;

        $agentName = $agentId ? DB::table('users')->where('id', $agentId)->value('name') : null;
        $status = (string) ($lead->inquiry_status ?? 'new');
        $updates = [
            'assigned_agent_id' => $agentId,
            'owner' => $agentName,
            'updated_at' => now(),
        ];

        if ($agentId && in_array($status, ['new', 'pending', ''], true)) {
            $updates['inquiry_status'] = 'assigned';
        } elseif (! $agentId && ! in_array($status, ['converted', 'lost', 'draft'], true)) {
            $updates['inquiry_status'] = 'new';
        }

        $this->addIfColumn($updates, 'assigned_at', $agentId ? now() : null);
        $this->addIfColumn($updates, 'assigned_by', $agentId ? $assignedBy : null);
        $this->addIfColumn($updates, 'follow_up_status', $agentId ? 'pending' : null);
        $this->addIfColumn($updates, 'follow_up_due_at', $agentId ? ($dueAt ?: now()->addDay()) : null);
        $this->addIfColumn($updates, 'follow_up_count', 0);

        DB::table('crm_leads')->where('id', $leadId)->update($updates);
        DB::table('whatsapp_conversations')
            ->where(function ($query) use ($lead, $leadId): void {
                $query->where('lead_id', $leadId);
                if ($lead->whatsapp_conversation_id) {
                    $query->orWhere('id', $lead->whatsapp_conversation_id);
                }
            })
            ->update([
                'assigned_to' => $agentId,
                'updated_at' => now(),
            ]);
        $phone = $this->normalizedPhone((string) ($lead->phone ?? ''));
        if ($phone !== '') {
            $matchedConversationIds = $this->matchingUnlinkedWhatsappConversations($phone)->pluck('id');
            if ($matchedConversationIds->isNotEmpty()) {
                DB::table('whatsapp_conversations')
                    ->whereIn('id', $matchedConversationIds)
                    ->update([
                        'lead_id' => $leadId,
                        'assigned_to' => $agentId,
                        'updated_at' => now(),
                    ]);

                if (! $lead->whatsapp_conversation_id) {
                    DB::table('crm_leads')->where('id', $leadId)->update([
                        'whatsapp_conversation_id' => $matchedConversationIds->first(),
                        'updated_at' => now(),
                    ]);
                }
            }
        }
        $this->refreshLeadFollowUp($leadId);
    }

    public function markAppReply(WhatsappConversation $conversation, ?string $message = null, ?Carbon $messageAt = null): void
    {
        if (! $conversation->lead_id) return;
        $lead = DB::table('crm_leads')->where('id', $conversation->lead_id)->first();
        if (! $lead || ! $this->isActiveStatus((string) ($lead->inquiry_status ?? 'new'))) return;

        if (! filled($message) || ! $messageAt) {
            $latestAppMessage = DB::table('whatsapp_messages')
                ->where('conversation_id', $conversation->id)
                ->where('direction', 'outbound_app')
                ->latest('id')
                ->first();
            $message = filled($message) ? $message : (string) ($latestAppMessage->body ?? '');
            $messageAt ??= $this->date($latestAppMessage->whatsapp_timestamp ?? null)
                ?: $this->date($latestAppMessage->sent_at ?? null)
                ?: $this->date($latestAppMessage->created_at ?? null);
        }

        $messageAt ??= now();
        $detectedAgentId = ! $lead->assigned_agent_id && filled($message)
            ? $this->detectAgentIdFromSignature((string) $message)
            : null;

        if ($detectedAgentId) {
            $this->assignLead((int) $lead->id, $detectedAgentId, $detectedAgentId);
            $lead = DB::table('crm_leads')->where('id', $lead->id)->first();
            if (! $lead) return;
        }

        $updates = ['last_handled_at' => $messageAt, 'updated_at' => now()];
        if ($lead->assigned_agent_id) $updates['handled_by'] = $lead->assigned_agent_id;
        if (! $lead->first_response_at) $updates['first_response_at'] = $messageAt;
        $updates['inquiry_status'] = 'contacted';
        $this->addIfColumn($updates, 'last_agent_message_at', $messageAt);
        $this->addIfColumn($updates, 'follow_up_status', 'waiting_customer');
        if (filled($message)) {
            $updates['latest_message'] = (string) $message;
            $updates['last_message_at'] = $messageAt;
        }

        DB::table('crm_leads')->where('id', $lead->id)->update($updates);
        $this->refreshLeadFollowUp((int) $lead->id);
    }

    public function addNote(int $leadId, int $userId, string $note, string $noteType = 'follow_up', bool $completesFollowUp = true): void
    {
        if (Schema::hasTable('lead_notes')) {
            DB::table('lead_notes')->insert([
                'lead_id' => $leadId,
                'user_id' => $userId,
                'note' => $note,
                'note_type' => $noteType,
                'metadata' => json_encode(['source' => 'inquiries']),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $lead = DB::table('crm_leads')->where('id', $leadId)->first(['notes']);
        $existingNotes = trim((string) ($lead->notes ?? ''));
        $nextNote = now()->format('Y-m-d H:i').' - '.$note;
        $updates = [
            'notes' => trim($existingNotes."\n".$nextNote),
            'handled_by' => $userId,
            'last_handled_at' => now(),
            'updated_at' => now(),
        ];
        $this->addIfColumn($updates, 'last_note_at', now());
        if ($completesFollowUp) {
            $this->addIfColumn($updates, 'follow_up_status', 'waiting_customer');
        }

        DB::table('crm_leads')->where('id', $leadId)->update($updates);
        if ($completesFollowUp) $this->refreshLeadFollowUp($leadId);
    }

    public function closeLead(int $leadId, int $userId, string $closeStatus, string $reason): void
    {
        $updates = [
            'inquiry_status' => $closeStatus === 'draft' ? 'draft' : ($closeStatus === 'converted' ? 'converted' : 'lost'),
            'handled_by' => $userId,
            'last_handled_at' => now(),
            'updated_at' => now(),
        ];
        $this->addIfColumn($updates, 'closed_at', now());
        $this->addIfColumn($updates, 'closed_by', $userId);
        $this->addIfColumn($updates, 'close_status', $closeStatus);
        $this->addIfColumn($updates, 'close_reason', $reason);
        $this->addIfColumn($updates, 'follow_up_status', 'closed');

        DB::table('crm_leads')->where('id', $leadId)->update($updates);
        $this->addNote($leadId, $userId, 'Closed as '.$closeStatus.': '.$reason, 'close', false);
    }

    public function import(array $row, string $source): array
    {
        $phone = $this->normalizedPhone((string) ($row['phone'] ?? $row['mobile'] ?? ''));
        $email = strtolower(trim((string) ($row['email'] ?? '')));
        $externalId = (string) ($row['sheet_row_id'] ?? $row['lead_id'] ?? $row['id'] ?? '');
        if ($source === 'meta_ads' && $externalId !== '') {
            $ids = [$externalId];
            if (preg_match('/^(meta_ads:[^:]+:)(?:l:)?([0-9]+)$/i', $externalId, $parts)) {
                $ids[] = $parts[1].$parts[2];
                $ids[] = $parts[1].'l:'.$parts[2];
            }
            $lead = DB::table('crm_leads')
                ->whereIn('source_record_id', array_unique($ids))
                ->first();
            if ($lead) {
                return ['id' => (int) $lead->id, 'created' => false];
            }
        } else {
            $lead = $externalId !== ''
                ? DB::table('crm_leads')->where('source', $source)->where('source_record_id', $externalId)->first()
                : null;
            $lead ??= ! empty($row['preserve_existing_contact_match'])
                ? null
                : $this->findDuplicate($phone, $email);
        }
        $sourceDate = $this->sourceDates->fromRow($row);
        $createdAt = $this->sourceDates->isAllowedLeadDate($sourceDate) ? $sourceDate : now()->subDays(8)->startOfDay();
        $importedAt = now();
        $sourcePayload = is_array($row['source_payload'] ?? null) ? $row['source_payload'] : $row;
        $message = (string) ($row['message'] ?? $row['notes'] ?? '');
        $interest = (string) ($row['interest'] ?? $row['country'] ?? $row['package'] ?? $this->detectInterest($message) ?? '');
        $status = (string) ($row['inquiry_status'] ?? '');
        $stage = (string) ($row['stage'] ?? '');
        $values = [
            'name' => (string) ($row['name'] ?? $row['full_name'] ?? ($lead->name ?? $phone ?: $email ?: 'Imported inquiry')),
            'phone' => (string) ($row['phone'] ?? $row['mobile'] ?? ($lead->phone ?? '')),
            'normalized_phone' => $phone ?: null,
            'email' => $email ?: null,
            'source' => $source,
            'source_record_id' => $externalId ?: null,
            'interest' => $interest ?: null,
            'destination' => $interest ?: ($lead->destination ?? ''),
            'latest_message' => $message ?: ($lead->latest_message ?? null),
            'first_message' => $lead->first_message ?? ($message ?: null),
            'last_message_at' => $createdAt,
            'customer_id' => $lead->customer_id ?? $this->customerId($phone, $email),
            'updated_at' => $importedAt,
        ];
        $this->addIfColumn($values, 'lead_received_at', $createdAt);
        if ($stage !== '') {
            $values['stage'] = $stage;
        }
        if ($status !== '') {
            $values['inquiry_status'] = $status;
        }
        if (filled($row['notes'] ?? null)) {
            $values['notes'] = (string) $row['notes'];
        }
        if (! $lead || ! $lead->first_inquiry_at) {
            $values['first_inquiry_at'] = $createdAt;
        }
        $this->addIfColumn($values, 'source_badges', $this->sourceBadgesJson($lead, $source));
        $this->addIfColumn($values, 'imported_at', $importedAt);
        $this->addIfColumn($values, 'source_payload', json_encode($sourcePayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        if ($lead) {
            unset($values['created_at']);
            if (($lead->source ?? null) && (string) $lead->source !== $source) {
                unset($values['source'], $values['source_record_id']);
            }
            DB::table('crm_leads')->where('id', $lead->id)->update($values);
            return ['id' => (int) $lead->id, 'created' => false];
        }

        $id = DB::table('crm_leads')->insertGetId($values + [
            'stage' => 'New Lead', 'owner' => null, 'value' => 0, 'notes' => $message,
            'inquiry_status' => 'new', 'created_at' => $createdAt,
        ]);
        return ['id' => $id, 'created' => true];
    }

    public function markConvertedFromBooking(array|object $booking): void
    {
        $leadId = (int) data_get($booking, 'lead_id', 0);
        if (! $leadId) return;
        DB::table('crm_leads')->where('id', $leadId)->update([
            'booking_id' => data_get($booking, 'id'), 'inquiry_status' => 'converted',
            'stage' => 'Completed', 'follow_up_status' => 'converted', 'updated_at' => now(),
        ]);
    }

    public function refreshFollowUps(?int $leadId = null): int
    {
        $query = DB::table('crm_leads')->whereNotNull('assigned_agent_id');
        if ($leadId) $query->where('id', $leadId);

        $updated = 0;
        $query->orderBy('id')->eachById(function ($lead) use (&$updated): void {
            if ($this->refreshLeadFollowUp((int) $lead->id)) {
                $updated++;
            }
        });

        return $updated;
    }

    public function refreshLeadFollowUp(int $leadId): bool
    {
        $lead = DB::table('crm_leads')->where('id', $leadId)->first();
        if (! $lead || ! $lead->assigned_agent_id) return false;

        $booking = DB::table('bookings')->where('lead_id', $leadId)->latest('id')->first();
        $activity = $this->whatsappFollowUpActivity($lead);
        $lastAgentAt = $activity['last_agent_at'];
        $lastCustomerAt = $activity['last_customer_at'];
        $followUpCount = $activity['agent_count'];

        $status = $this->followUpStatusFor($lead, $booking, $lastAgentAt, $lastCustomerAt);
        $updates = [
            'follow_up_status' => $status,
            'updated_at' => now(),
        ];
        $this->addIfColumn($updates, 'last_agent_message_at', $lastAgentAt);
        $this->addIfColumn($updates, 'last_customer_message_at', $lastCustomerAt);
        $this->addIfColumn($updates, 'follow_up_count', $followUpCount);
        if ($booking && ! $lead->booking_id) {
            $updates['booking_id'] = $booking->id;
        }
        if ($booking && $lead->inquiry_status !== 'converted') {
            $updates['inquiry_status'] = 'converted';
        }

        DB::table('crm_leads')->where('id', $leadId)->update($updates);

        return true;
    }

    private function whatsappFollowUpActivity(object $lead): array
    {
        $conversationIds = collect([$lead->whatsapp_conversation_id ?? null])
            ->merge(DB::table('whatsapp_conversations')->where('lead_id', $lead->id)->pluck('id'))
            ->filter()->unique()->values();

        if ($conversationIds->isEmpty()) {
            return ['last_agent_at' => null, 'last_customer_at' => $this->date($lead->last_customer_message_at ?? null), 'agent_count' => 0];
        }

        $timeExpression = 'COALESCE(whatsapp_timestamp, sent_at, created_at)';
        $agent = DB::table('whatsapp_messages')
            ->whereIn('conversation_id', $conversationIds)
            ->whereIn('direction', ['outbound_admin', 'outbound_app', 'outbound'])
            ->selectRaw("MAX({$timeExpression}) as last_at, COUNT(*) as message_count")
            ->first();
        $customer = DB::table('whatsapp_messages')
            ->whereIn('conversation_id', $conversationIds)
            ->where('direction', 'inbound')
            ->selectRaw("MAX({$timeExpression}) as last_at")
            ->first();

        return [
            'last_agent_at' => $this->date($agent->last_at ?? null),
            'last_customer_at' => $this->date($customer->last_at ?? null) ?: $this->date($lead->last_customer_message_at ?? null),
            'agent_count' => (int) ($agent->message_count ?? 0),
        ];
    }

    private function followUpStatusFor(object $lead, ?object $booking, ?Carbon $lastAgentAt, ?Carbon $lastCustomerAt): string
    {
        if (($lead->closed_at || in_array((string) ($lead->inquiry_status ?? ''), ['lost', 'draft'], true)) && (string) ($lead->close_status ?? '') !== 'converted') {
            return 'closed';
        }

        if ($booking || $lead->booking_id || (string) ($lead->inquiry_status ?? '') === 'converted') {
            return 'converted';
        }

        $actionDue = $this->date($lead->follow_up_due_at ?? null);
        $customerAfterAgent = $lastCustomerAt && (! $lastAgentAt || $lastCustomerAt->gt($lastAgentAt));
        if ($actionDue && $actionDue->lt(now()) && (! $lastAgentAt || $customerAfterAgent)) {
            return 'overdue';
        }

        if (! $lastAgentAt) {
            return 'pending';
        }

        if ($customerAfterAgent) {
            return 'agent_reply_pending';
        }

        return 'waiting_customer';
    }

    private function sourceBadgesJson(?object $lead, string $source): string
    {
        $sources = [];
        if ($lead && filled($lead->source ?? null)) {
            $sources[] = (string) $lead->source;
        }
        if ($lead && filled($lead->source_badges ?? null)) {
            $decoded = json_decode((string) $lead->source_badges, true);
            if (is_array($decoded)) {
                $sources = array_merge($sources, array_values(array_filter(array_map('strval', $decoded))));
            }
        }
        $sources[] = $source;

        return json_encode(array_values(array_unique(array_filter($sources))), JSON_UNESCAPED_SLASHES);
    }
    private function findDuplicate(string $phone, ?string $email): ?object
    {
        if ($phone === '' && ! $email) return null;

        return DB::table('crm_leads')
            ->when(Schema::hasColumn('crm_leads', 'merged_into_lead_id'), fn ($query) => $query->whereNull('merged_into_lead_id'))
            ->where(fn ($query) => $query->whereNull('inquiry_status')->orWhereNotIn('inquiry_status', ['duplicate', 'deleted', 'archived']))
            ->where(function ($query) use ($phone, $email): void {
                if ($phone !== '') {
                    $query->where('normalized_phone', $phone)
                        ->orWhereRaw("REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(LOWER(phone), 'p:', ''), '+', ''), ' ', ''), '-', ''), '(', ''), ')', '') like ?", ['%'.$phone]);
                }
                if ($email) $query->orWhereRaw('LOWER(email) = ?', [$email]);
            })->latest('id')->first();
    }

    private function customerId(string $phone, ?string $email): ?int
    {
        if ($phone === '' && ! $email) return null;

        $query = DB::table('crm_customers');
        if ($phone !== '') $query->whereRaw("REPLACE(REPLACE(REPLACE(REPLACE(phone, '+', ''), ' ', ''), '-', ''), '(', '') like ?", ['%'.$phone]);
        if ($email) $query->when($phone !== '', fn ($q) => $q->orWhereRaw('LOWER(email) = ?', [$email]), fn ($q) => $q->whereRaw('LOWER(email) = ?', [$email]));
        return $query->value('id');
    }

    private function detectAgentIdFromSignature(string $message): ?int
    {
        $normalizedMessage = $this->normalizeSignatureText($message);
        if ($normalizedMessage === '') return null;

        $query = DB::table('users')
            ->whereIn('role', ['Agent', 'Admin', 'Super Admin']);

        if (Schema::hasColumn('users', 'status')) {
            $query->where(function ($status): void {
                $status->whereNull('status')
                    ->orWhereRaw('LOWER(status) in (?, ?, ?)', ['active', 'enabled', '']);
            });
        }
        if (Schema::hasColumn('users', 'is_active')) {
            $query->where(function ($active): void {
                $active->whereNull('is_active')->orWhere('is_active', true);
            });
        }

        $users = $query->get(['id', 'name']);
        $candidates = [];

        foreach ($users as $user) {
            $names = array_filter(array_unique([
                $this->normalizeSignatureText((string) $user->name),
                $this->normalizeSignatureText(strtok((string) $user->name, ' ') ?: ''),
            ]));

            foreach ($names as $name) {
                if (strlen($name) >= 3) {
                    $candidates[] = ['id' => (int) $user->id, 'name' => $name];
                }
            }
        }

        usort($candidates, fn (array $a, array $b): int => strlen($b['name']) <=> strlen($a['name']));

        foreach ($candidates as $candidate) {
            $pattern = '/(?<![a-z0-9])'.preg_quote($candidate['name'], '/').'(?![a-z0-9])/i';
            if (preg_match($pattern, $normalizedMessage)) {
                return $candidate['id'];
            }
        }

        return null;
    }

    private function normalizeSignatureText(string $value): string
    {
        $value = strtolower($value);
        $value = preg_replace('/[^a-z0-9]+/', ' ', $value) ?: '';

        return trim(preg_replace('/\s+/', ' ', $value) ?: '');
    }

    private function detectInterest(string $message): ?string
    {
        $known = ['Pakistan','Saudi Arabia','Jeddah','Makkah','Dubai','UAE','Turkey','Istanbul','Morocco','Casablanca','Ghana','Gambia','Nigeria','London','Umrah','Hajj','Visa','Flight','Hotel'];
        foreach ($known as $value) if (stripos($message, $value) !== false) return $value;
        return null;
    }

    private function isCampaignResponse(array $payload): bool
    {
        return isset($payload['referral']) || isset($payload['context']['referred_product']) || isset($payload['button']) || isset($payload['interactive']);
    }

    private function date(mixed $value): ?Carbon
    {
        if (! $value) return null;
        if (is_numeric($value)) return Carbon::createFromTimestamp((int) $value);
        try { return Carbon::parse($value); } catch (\Throwable) { return null; }
    }

    private function whatsappMessageAt(array $payload): ?Carbon
    {
        return $this->date(
            $payload['_inquiry_timestamp']
                ?? $payload['timestamp']
                ?? $payload['message_timestamp']
                ?? data_get($payload, 'key.timestamp')
        );
    }

    private function normalizedPhone(?string $phone): string
    {
        return preg_replace('/\D+/', '', $this->matcher->normalize((string) $phone)) ?: '';
    }

    private function matchingUnlinkedWhatsappConversations(string $normalizedPhone)
    {
        return DB::table('whatsapp_conversations')
            ->whereNull('lead_id')
            ->whereRaw("REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(phone, '+', ''), ' ', ''), '-', ''), '(', ''), ')', ''), '.', '') = ?", [$normalizedPhone])
            ->get(['id']);
    }

    private function addIfColumn(array &$updates, string $column, mixed $value): void
    {
        if (Schema::hasColumn('crm_leads', $column)) {
            $updates[$column] = $value;
        }
    }

    private function isActiveStatus(string $status): bool
    {
        return in_array($status, ['new', 'assigned', 'contacted', 'quoted', 'follow_up', 'pending'], true);
    }
}










