<?php

namespace App\Services;

use App\Models\WhatsappConversation;
use App\Models\WhatsappMessage;
use Illuminate\Support\Collection;

class WhatsappConversationIndexRebuilder
{
    public function rebuild(?int $fromConversationId = null, ?array $conversationIds = null): array
    {
        $stats = [
            'total_conversations' => 0,
            'history_conversations' => 0,
            'live_conversations' => 0,
            'conversations_scanned' => 0,
            'summaries_created' => 0,
            'summaries_updated' => 0,
            'conversations_without_messages' => 0,
            'latest_message_fields_updated' => 0,
            'search_index_ready' => 1,
        ];

        $query = WhatsappConversation::query()
            ->when($fromConversationId, fn ($builder) => $builder->where('id', '>=', $fromConversationId))
            ->when($conversationIds !== null, fn ($builder) => $builder->whereIn('id', array_values(array_unique($conversationIds))))
            ->orderBy('id');

        $query->chunkById(500, function (Collection $conversations) use (&$stats): void {
            $latestMessages = WhatsappMessage::query()
                ->whereIn('conversation_id', $conversations->pluck('id'))
                ->tap(fn ($query) => WhatsappMessageOrdering::applyDescending($query))
                ->get()
                ->groupBy('conversation_id')
                ->map->first();
            $historyConversationIds = WhatsappMessage::query()
                ->whereIn('conversation_id', $conversations->pluck('id'))
                ->where('payload->source', 'history')
                ->distinct()
                ->pluck('conversation_id')
                ->flip();

            foreach ($conversations as $conversation) {
                $stats['conversations_scanned']++;
                $stats['total_conversations']++;
                if ($historyConversationIds->has($conversation->id)) {
                    $stats['history_conversations']++;
                } else {
                    $stats['live_conversations']++;
                }
                $latest = $latestMessages->get($conversation->id);

                if (! $latest) {
                    $stats['conversations_without_messages']++;
                    continue;
                }

                $latestAt = WhatsappMessageOrdering::at($latest);
                $currentAt = $conversation->last_message_at;

                if (! $currentAt || ! $latestAt || ! $currentAt->equalTo($latestAt)) {
                    $conversation->forceFill([
                        'last_message_at' => $latestAt,
                        'updated_at' => now(),
                    ])->save();
                    $stats['latest_message_fields_updated']++;
                }
            }
        });

        return $stats;
    }
}
