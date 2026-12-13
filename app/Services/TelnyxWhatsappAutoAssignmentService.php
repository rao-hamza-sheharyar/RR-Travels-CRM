<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

class TelnyxWhatsappAutoAssignmentService
{
    public function __construct(private TelnyxAgentSelector $agents) {}

    public function handle(array $data, array $payload, ?object $lead): void
    {
        $eventType = strtolower((string) ($data['event_type'] ?? ''));
        $messageType = strtoupper((string) ($payload['type'] ?? ''));
        $direction = strtolower((string) ($payload['direction'] ?? ''));

        $isWhatsapp = str_contains($messageType, 'WHATSAPP')
            || filled(data_get($payload, 'whatsapp_message'));
        $isInbound = $eventType === 'message.received'
            || in_array($direction, ['incoming', 'inbound'], true);
        if (! $isWhatsapp || ! $isInbound) {
            return;
        }

        $phone = $this->phone($payload['from'] ?? null);
        $digits = preg_replace('/\D+/', '', (string) $phone) ?: '';
        if ($digits === '') {
            return;
        }

        $conversation = DB::table('whatsapp_conversations')
            ->whereRaw("REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(phone, '+', ''), ' ', ''), '-', ''), '(', ''), ')', '') = ?", [$digits])
            ->latest('id')
            ->first();
        if (! $conversation || $conversation->assigned_to) {
            return;
        }

        $agentId = $this->agents->peekAvailableUserId(
            $lead?->assigned_agent_id ? (int) $lead->assigned_agent_id : null,
        );
        if (! $agentId) {
            return;
        }

        DB::table('whatsapp_conversations')->where('id', $conversation->id)->update([
            'assigned_to' => $agentId,
            'updated_at' => now(),
        ]);
    }

    private function phone(mixed $value): ?string
    {
        if (is_array($value)) {
            return $value['phone_number'] ?? $value['number'] ?? null;
        }

        return is_string($value) ? $value : null;
    }
}
