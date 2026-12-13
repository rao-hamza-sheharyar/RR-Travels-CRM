<?php

namespace App\Services;

use App\Models\WhatsappConversation;
use Illuminate\Support\Facades\DB;

class WhatsappConversationResolver
{
    public function __construct(private WhatsappCustomerMatcher $matcher) {}

    public function canonicalForPhoneLead(?string $phone, ?int $leadId = null): ?WhatsappConversation
    {
        $normalized = $this->matcher->normalize((string) $phone);
        $variants = array_values(array_unique(array_filter([
            $normalized,
            ltrim($normalized, '+'),
            (string) $phone,
            ltrim((string) $phone, '+'),
        ])));

        if ($variants === []) {
            return null;
        }

        $query = WhatsappConversation::query()
            ->whereIn('phone', $variants)
            ->withCount('messages')
            ->withMax('messages', 'created_at');

        if ($leadId) {
            $query->where('lead_id', $leadId);
        }

        return $query
            ->orderByDesc('messages_count')
            ->orderByDesc('messages_max_created_at')
            ->orderByDesc('updated_at')
            ->orderBy('id')
            ->first();
    }

    public function moveDuplicateMessagesToCanonical(WhatsappConversation $canonical): int
    {
        if (! $canonical->lead_id) {
            return 0;
        }

        $duplicates = WhatsappConversation::query()
            ->where('id', '!=', $canonical->id)
            ->where('lead_id', $canonical->lead_id)
            ->where('phone', $canonical->phone)
            ->pluck('id');

        if ($duplicates->isEmpty()) {
            return 0;
        }

        return DB::table('whatsapp_messages')
            ->whereIn('conversation_id', $duplicates)
            ->update([
                'conversation_id' => $canonical->id,
                'updated_at' => now(),
            ]);
    }
}
