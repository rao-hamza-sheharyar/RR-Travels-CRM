<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class OmnichannelActivityService
{
    public function record(array $data): object
    {
        $now = now();
        $provider = (string) ($data['provider'] ?? 'internal');
        $providerSid = (string) ($data['provider_sid'] ?? $data['external_event_id'] ?? Str::uuid()->toString());
        $eventId = (string) ($data['external_event_id'] ?? $providerSid);

        $values = [
            'lead_id' => (int) $data['lead_id'],
            'agent_id' => $data['agent_id'] ?? null,
            'customer_id' => $data['customer_id'] ?? null,
            'booking_id' => $data['booking_id'] ?? null,
            'channel' => (string) $data['channel'],
            'direction' => (string) ($data['direction'] ?? 'outbound'),
            'provider' => $provider,
            'provider_sid' => $providerSid,
            'external_event_id' => $eventId,
            'status' => (string) ($data['status'] ?? 'logged'),
            'subject' => $data['subject'] ?? null,
            'recipient' => $data['recipient'] ?? null,
            'sender' => $data['sender'] ?? null,
            'body_preview' => $this->preview((string) ($data['body'] ?? $data['body_preview'] ?? '')),
            'metadata' => json_encode($data['metadata'] ?? [], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'occurred_at' => $data['occurred_at'] ?? $now,
            'created_at' => $now,
            'updated_at' => $now,
        ];

        $existing = DB::table('lead_communication_activities')
            ->where('provider', $provider)
            ->where('provider_sid', $providerSid)
            ->where('external_event_id', $eventId)
            ->first();

        if ($existing) {
            return $existing;
        }

        $id = DB::table('lead_communication_activities')->insertGetId($values);

        return DB::table('lead_communication_activities')->where('id', $id)->first();
    }

    public function timeline(int $leadId, int $limit = 100)
    {
        return DB::table('lead_communication_activities')
            ->leftJoin('users', 'users.id', '=', 'lead_communication_activities.agent_id')
            ->where('lead_communication_activities.lead_id', $leadId)
            ->orderBy('lead_communication_activities.occurred_at')
            ->orderBy('lead_communication_activities.id')
            ->limit($limit)
            ->get([
                'lead_communication_activities.*',
                'users.name as agent_name',
            ]);
    }

    public function preview(string $body): string
    {
        $body = trim(preg_replace('/\s+/', ' ', $body));

        return Str::limit($body, 240, '');
    }
}
