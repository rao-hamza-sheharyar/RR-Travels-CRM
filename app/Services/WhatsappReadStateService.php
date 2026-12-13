<?php

namespace App\Services;

use App\Models\WhatsappConversation;
use App\Models\WhatsappMessage;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class WhatsappReadStateService
{
    public function markConversationRead(WhatsappConversation $conversation): array
    {
        $now = now();
        $previousUnread = max(0, (int) $conversation->unread_count);
        $messagesMarkedRead = 0;

        if (Schema::hasColumn('whatsapp_messages', 'read_at')) {
            $updates = ['read_at' => $now, 'updated_at' => $now];
            if (Schema::hasColumn('whatsapp_messages', 'seen_at')) {
                $updates['seen_at'] = $now;
            }

            $messagesMarkedRead = WhatsappMessage::query()
                ->where('conversation_id', $conversation->id)
                ->where('direction', 'inbound')
                ->whereNull('read_at')
                ->update($updates);
        }

        $conversation->forceFill([
            'unread_count' => 0,
            'updated_at' => $now,
        ])->save();

        return [
            'previous_unread_count' => $previousUnread,
            'messages_marked_read' => $messagesMarkedRead,
            'conversation' => $conversation->fresh(),
            'dashboard' => $this->dashboardStats(),
        ];
    }

    public function repairConversation(WhatsappConversation $conversation, bool $dryRun = false): array
    {
        $currentUnread = max(0, (int) $conversation->unread_count);
        $isHistoryOnly = $this->isHistoryOnlyConversation($conversation->id);
        $desiredUnread = $currentUnread;
        $markRead = false;

        if ($isHistoryOnly) {
            $desiredUnread = 0;
            $markRead = true;
        } elseif ($currentUnread === 0) {
            $desiredUnread = 0;
            $markRead = true;
        } elseif (Schema::hasColumn('whatsapp_messages', 'read_at')) {
            $candidateUnread = $this->unreadInboundMessageCount($conversation->id);
            $desiredUnread = $candidateUnread > 0 ? min($currentUnread, $candidateUnread) : $currentUnread;
        }

        $changed = $desiredUnread !== $currentUnread;
        $historyMarkedRead = 0;

        if (! $dryRun) {
            if ($changed) {
                $conversation->forceFill(['unread_count' => $desiredUnread])->save();
            }
            if ($markRead && Schema::hasColumn('whatsapp_messages', 'read_at')) {
                $updates = ['read_at' => now(), 'updated_at' => now()];
                if (Schema::hasColumn('whatsapp_messages', 'seen_at')) {
                    $updates['seen_at'] = now();
                }

                $query = WhatsappMessage::query()
                    ->where('conversation_id', $conversation->id)
                    ->where('direction', 'inbound')
                    ->whereNull('read_at');

                if ($isHistoryOnly) {
                    $query->where('payload->source', 'history');
                }

                $historyMarkedRead = $query->update($updates);
            }
        }

        return [
            'changed' => $changed,
            'history_only' => $isHistoryOnly,
            'history_marked_read' => $historyMarkedRead,
            'before_unread' => $currentUnread,
            'after_unread' => $desiredUnread,
        ];
    }

    public function dashboardStats(int $sampleLimit = 10): array
    {
        $live = $this->liveConversationQuery();
        $liveCount = (clone $live)->count();
        $totalConversationCount = DB::table('whatsapp_conversations')->count();

        $openChats = (clone $live)
            ->whereRaw('LOWER(COALESCE(status, "")) = ?', ['open'])
            ->count();

        $pendingQuery = $this->pendingConversationQuery($this->liveConversationQuery());
        $pendingChats = (clone $pendingQuery)->count();
        $unreadConversations = (clone $this->liveConversationQuery())
            ->where('unread_count', '>', 0)
            ->count();

        $samples = (clone $pendingQuery)
            ->select('id', 'phone', 'unread_count')
            ->orderByDesc('last_message_at')
            ->limit($sampleLimit)
            ->get()
            ->map(fn (object $row): array => [
                'id' => (int) $row->id,
                'phone' => $row->phone,
                'unread_count' => (int) $row->unread_count,
                'reason' => 'latest_customer_message_after_agent_reply',
            ])
            ->values()
            ->all();

        return [
            'open_chats' => $openChats,
            'pending_chats' => $pendingChats,
            'unread_conversations' => $unreadConversations,
            'imported_history_conversations_excluded' => max(
                0,
                $totalConversationCount - $liveCount
            ),
            'live_conversations_count' => $liveCount,
            'sample_pending_conversation_ids' => $samples,
        ];
    }

    public function liveConversationQuery(): Builder
    {
        return DB::table('whatsapp_conversations')
            ->whereExists(function (Builder $live): void {
                $live->selectRaw('1')
                    ->from('whatsapp_messages as telnyx_live_messages')
                    ->whereColumn(
                        'telnyx_live_messages.conversation_id',
                        'whatsapp_conversations.id'
                    )
                    ->where(
                        'telnyx_live_messages.message_type',
                        'whatsapp'
                    )
                    ->whereRaw(
                        "JSON_UNQUOTE(JSON_EXTRACT(telnyx_live_messages.payload, '$.provider')) = ?",
                        ['telnyx']
                    );
            });
    }

    public function historyOnlyConversationQuery(): Builder
    {
        $query = DB::table('whatsapp_conversations');
        $this->applyHistoryOnlyPredicate($query);

        return $query;
    }

    public function isHistoryOnlyConversation(int $conversationId): bool
    {
        return $this->historyOnlyConversationQuery()
            ->where('whatsapp_conversations.id', $conversationId)
            ->exists();
    }

    // STRICT_WHATSAPP_WAITING_V1
    // A conversation is waiting only when the
    // latest customer message is newer than the
    // latest agent reply. Unread counters remain
    // a separate reporting metric.
    private function pendingConversationQuery(
        Builder $query
    ): Builder {
        return $query
            ->whereRaw(
                'LOWER(COALESCE('
                .'status, ""'
                .')) = ?',
                ['open']
            )
            ->whereRaw(
                $this->latestInboundSql()
                .' > COALESCE('
                .$this->latestOutboundSql()
                .', "1970-01-01 00:00:00"'
                .')'
            );
    }
    private function unreadInboundMessageCount(int $conversationId): int
    {
        if (! Schema::hasColumn('whatsapp_messages', 'read_at')) {
            return 0;
        }

        return WhatsappMessage::query()
            ->where('conversation_id', $conversationId)
            ->where('direction', 'inbound')
            ->whereNull('read_at')
            ->where(function ($query): void {
                $query->whereNull('payload->source')
                    ->orWhere('payload->source', '!=', 'history');
            })
            ->count();
    }

    private function applyHistoryOnlyPredicate(Builder $query): void
    {
        $query->whereExists(function (Builder $history): void {
            $history->selectRaw('1')
                ->from('whatsapp_messages as history_messages')
                ->whereColumn('history_messages.conversation_id', 'whatsapp_conversations.id')
                ->where('history_messages.payload->source', 'history');
        })->whereNotExists(function (Builder $live): void {
            $live->selectRaw('1')
                ->from('whatsapp_messages as live_messages')
                ->whereColumn('live_messages.conversation_id', 'whatsapp_conversations.id')
                ->where(function (Builder $source): void {
                    $source->whereNull('live_messages.payload->source')
                        ->orWhere('live_messages.payload->source', '!=', 'history');
                });
        });
    }

    private function latestInboundSql(): string
    {
        return '(select max(coalesce(whatsapp_timestamp, sent_at, created_at)) from whatsapp_messages where whatsapp_messages.conversation_id = whatsapp_conversations.id and whatsapp_messages.direction = "inbound" and whatsapp_messages.message_type = "whatsapp" and JSON_UNQUOTE(JSON_EXTRACT(whatsapp_messages.payload, "$.provider")) = "telnyx")';
    }

    private function latestOutboundSql(): string
    {
        return '(select max(coalesce(whatsapp_timestamp, sent_at, created_at)) from whatsapp_messages where whatsapp_messages.conversation_id = whatsapp_conversations.id and whatsapp_messages.direction like "outbound%" and whatsapp_messages.message_type = "whatsapp" and JSON_UNQUOTE(JSON_EXTRACT(whatsapp_messages.payload, "$.provider")) = "telnyx")';
    }
}
