<?php

namespace App\Services;

use App\Models\WhatsappConversation;
use App\Models\WhatsappMessage;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

class TelnyxWebhookProcessor
{
    public function __construct(
        private OmnichannelActivityService $activities,
        private WhatsappConversationResolver $conversationResolver,
    ) {}

    public function process(int $eventRowId): void
    {
        $event = DB::table('telnyx_webhook_events')->where('id', $eventRowId)->first();
        if (! $event || $event->processed_at) {
            return;
        }

        try {
            $envelope = json_decode((string) $event->payload, true, 512, JSON_THROW_ON_ERROR);
            $data = (array) ($envelope['data'] ?? []);
            $payload = (array) ($data['payload'] ?? []);
            $result = $event->channel === 'voice'
                ? $this->processVoice($event, $data, $payload)
                : $this->processMessage($event, $data, $payload);

            DB::table('telnyx_webhook_events')->where('id', $eventRowId)->update([
                'lead_id' => $result['lead_id'] ?? null,
                'activity_id' => $result['activity_id'] ?? null,
                'provider_id' => $result['provider_id'] ?? $event->provider_id,
                'direction' => $result['direction'] ?? $event->direction,
                'status' => $result['status'] ?? 'processed',
                'processing_error' => null,
                'processed_at' => now(),
                'updated_at' => now(),
            ]);
        } catch (Throwable $exception) {
            DB::table('telnyx_webhook_events')->where('id', $eventRowId)->update([
                'status' => 'failed',
                'processing_error' => mb_substr($exception->getMessage(), 0, 5000),
                'processed_at' => now(),
                'updated_at' => now(),
            ]);
            throw $exception;
        }
    }

    private function processMessage(object $event, array $data, array $payload): array
    {
        $eventType = (string) ($data['event_type'] ?? $event->event_type);
        $messageId = (string) ($payload['id'] ?? $event->provider_id ?? $data['id'] ?? '');
        $messageType = strtoupper((string) ($payload['type'] ?? 'SMS'));
        $channel = str_contains($messageType, 'WHATSAPP') ? 'whatsapp' : 'sms';
        $direction = $this->messageDirection($payload, $eventType);
        $from = $this->phoneFrom($payload['from'] ?? null);
        $to = $this->phoneTo($payload['to'] ?? null);
        $counterparty = $direction === 'inbound' ? $from : $to;
        $lead = $this->leadByPhone($counterparty);
        $status = $this->messageStatus($payload, $eventType);
        $body = $this->messageBody($payload);
        $occurredAt = $this->occurredAt($data['occurred_at'] ?? null);

        $activity = $this->upsertActivity(
            $lead,
            $messageId,
            (string) ($data['id'] ?? $event->event_id),
            $channel,
            $direction,
            $status,
            $from,
            $to,
            $body,
            ['telnyx_event' => $data],
            $occurredAt,
        );

        if ($channel === 'whatsapp' && $messageId !== '' && $counterparty !== '') {
            $this->upsertWhatsappMessage(
                $lead,
                $messageId,
                $direction,
                $status,
                $counterparty,
                $body,
                $messageType,
                $data,
                $occurredAt,
            );
        }

        return [
            'lead_id' => $lead?->id,
            'activity_id' => $activity?->id,
            'provider_id' => $messageId,
            'direction' => $direction,
            'status' => $status,
        ];
    }

    private function processVoice(object $event, array $data, array $payload): array
    {
        $eventType = (string) ($data['event_type'] ?? $event->event_type);
        $callId = (string) ($payload['call_control_id'] ?? $payload['call_session_id'] ?? $payload['call_leg_id'] ?? $event->provider_id ?? '');
        $direction = $this->voiceDirection((string) ($payload['direction'] ?? ''));
        $from = $this->phoneFrom($payload['from'] ?? null);
        $to = $this->phoneTo($payload['to'] ?? null);
        $counterparty = $direction === 'inbound' ? $from : $to;
        $lead = $this->leadByPhone($counterparty);
        $status = str_replace('call.', '', $eventType) ?: 'received';
        $occurredAt = $this->occurredAt($data['occurred_at'] ?? null);

        $activity = $this->upsertActivity(
            $lead,
            $callId,
            (string) ($data['id'] ?? $event->event_id),
            'call',
            $direction,
            $status,
            $from,
            $to,
            'Voice call '.$status,
            ['telnyx_event' => $data],
            $occurredAt,
        );

        return [
            'lead_id' => $lead?->id,
            'activity_id' => $activity?->id,
            'provider_id' => $callId,
            'direction' => $direction,
            'status' => $status,
        ];
    }

    private function upsertActivity(?object $lead, string $providerId, string $eventId, string $channel, string $direction, string $status, ?string $from, ?string $to, string $body, array $metadata, Carbon $occurredAt): ?object
    {
        if (! $lead || $providerId === '') {
            return null;
        }

        $existing = DB::table('lead_communication_activities')
            ->where('provider', 'telnyx')
            ->where('provider_sid', $providerId)
            ->latest('id')
            ->first();

        if ($existing) {
            DB::table('lead_communication_activities')->where('id', $existing->id)->update([
                'status' => $status,
                'sender' => $from,
                'recipient' => $to,
                'body_preview' => $this->activities->preview($body),
                'metadata' => json_encode($metadata, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                'updated_at' => now(),
            ]);

            return DB::table('lead_communication_activities')->where('id', $existing->id)->first();
        }

        return $this->activities->record([
            'lead_id' => $lead->id,
            'agent_id' => $lead->assigned_agent_id ?? null,
            'customer_id' => $lead->customer_id ?? null,
            'booking_id' => $lead->booking_id ?? null,
            'channel' => $channel,
            'direction' => $direction,
            'provider' => 'telnyx',
            'provider_sid' => $providerId,
            'external_event_id' => $eventId,
            'status' => $status,
            'sender' => $from,
            'recipient' => $to,
            'body' => $body,
            'metadata' => $metadata,
            'occurred_at' => $occurredAt,
        ]);
    }

    private function upsertWhatsappMessage(?object $lead, string $messageId, string $direction, string $status, string $counterparty, string $body, string $messageType, array $eventData, Carbon $occurredAt): void
    {
        $conversation = $this->conversationResolver->canonicalForPhoneLead($counterparty, $lead?->id)
            ?? WhatsappConversation::create([
                'lead_id' => $lead?->id,
                'customer_id' => $lead?->customer_id,
                'assigned_to' => $lead?->assigned_agent_id,
                'customer_name' => $lead?->name ?: $counterparty,
                'name_source' => $lead ? 'crm_lead' : 'telnyx',
                'phone' => $counterparty,
                'status' => 'Open',
                'priority' => 'Normal',
                'labels' => [],
                'unread_count' => 0,
                'last_message_at' => $occurredAt,
            ]);

        $message = WhatsappMessage::firstOrNew(['whatsapp_message_id' => $messageId]);
        $isNew = ! $message->exists;
        $message->fill([
            'conversation_id' => $conversation->id,
            'direction' => $direction,
            'message_type' => strtolower($messageType),
            'body' => $body,
            'status' => $status,
            'payload' => ['provider' => 'telnyx', 'event' => $eventData],
            'customer_number' => $counterparty,
            'sent_at' => $occurredAt,
            'whatsapp_timestamp' => $occurredAt,
        ])->save();

        $updates = ['last_message_at' => $occurredAt];
        if ($isNew && $direction === 'inbound') {
            $updates['unread_count'] = max(0, (int) $conversation->unread_count) + 1;
        }
        $conversation->forceFill($updates)->save();
    }

    private function messageDirection(array $payload, string $eventType): string
    {
        $direction = strtolower((string) ($payload['direction'] ?? ''));
        if (in_array($direction, ['inbound', 'incoming'], true) || $eventType === 'message.received') return 'inbound';
        return 'outbound';
    }

    private function voiceDirection(string $direction): string
    {
        return in_array(strtolower($direction), ['incoming', 'inbound'], true) ? 'inbound' : 'outbound';
    }

    private function messageStatus(array $payload, string $eventType): string
    {
        $status = data_get($payload, 'to.0.status') ?: ($payload['status'] ?? null);
        if ($status) return (string) $status;

        return match ($eventType) {
            'message.received' => 'received',
            'message.sent' => 'sent',
            'message.finalized' => 'finalized',
            'message.delivered' => 'delivered',
            'message.read' => 'read',
            'message.failed' => 'failed',
            default => $eventType ?: 'received',
        };
    }

    private function messageBody(array $payload): string
    {
        $text = data_get($payload, 'body.text.body')
            ?? data_get($payload, 'body.caption')
            ?? data_get($payload, 'text.body')
            ?? data_get($payload, 'whatsapp_message.text.body')
            ?? ($payload['text'] ?? '');

        if (is_array($text)) {
            $text = $text['body'] ?? '';
        }

        return trim((string) $text);
    }

    private function phoneFrom(mixed $value): ?string
    {
        if (is_array($value)) return $value['phone_number'] ?? $value['number'] ?? null;
        return is_string($value) ? $value : null;
    }

    private function phoneTo(mixed $value): ?string
    {
        if (is_array($value) && array_is_list($value)) return $value[0]['phone_number'] ?? $value[0]['number'] ?? null;
        if (is_array($value)) return $value['phone_number'] ?? $value['number'] ?? null;
        return is_string($value) ? $value : null;
    }

    private function leadByPhone(?string $phone): ?object
    {
        $digits = preg_replace('/\D+/', '', (string) $phone) ?: '';
        if ($digits === '') return null;

        return DB::table('crm_leads')
            ->where('normalized_phone', $digits)
            ->orWhereRaw("REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(phone, '+', ''), ' ', ''), '-', ''), '(', ''), ')', '') = ?", [$digits])
            ->latest('id')
            ->first();
    }

    private function occurredAt(mixed $value): Carbon
    {
        try {
            return filled($value) ? Carbon::parse((string) $value) : now();
        } catch (Throwable) {
            return now();
        }
    }
}
