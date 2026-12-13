<?php

namespace App\Http\Controllers;

use App\Models\ConversationSummary;
use App\Models\CustomerTimelineEvent;
use App\Models\RealtimeNotification;
use App\Models\WhatsappConversation;
use App\Models\WhatsappMessage;
use App\Services\AiTravelAssistant;
use App\Services\AuditLogger;
use App\Services\SocketIoBroadcaster;
use App\Services\WhatsappMessageTextResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

class AiTravelAssistantController extends Controller
{
    public function __construct(
        private AiTravelAssistant $assistant,
        private WhatsappMessageTextResolver $textResolver,
        private AuditLogger $audit,
        private SocketIoBroadcaster $broadcaster,
    ) {}

    public function show(int $conversationId): JsonResponse
    {
        $conversation = WhatsappConversation::findOrFail(
            $conversationId
        );

        $liveMessages = $this->currentLiveCustomerMessages(
            $conversation
        );

        if ($liveMessages->isEmpty()) {
            return response()->json(null);
        }

        $summary = ConversationSummary::query()
            ->where('conversation_id', $conversationId)
            ->orderByDesc('generated_at')
            ->orderByDesc('created_at')
            ->first();

        if (! $summary) {
            return response()->json(null);
        }

        $keyPoints = $this->summaryKeyPoints($summary);
        $latestMessage = $liveMessages->last();

        $summaryIsCurrent =
            (int) ($keyPoints['latest_message_id'] ?? 0)
                === (int) $latestMessage->id
            && (int) ($keyPoints['live_message_count'] ?? 0)
                === $liveMessages->count()
            && ($keyPoints['source'] ?? null)
                === 'verified_rules';

        if (! $summaryIsCurrent) {
            return response()->json(null);
        }

        return response()->json(
            $this->formatSummary($summary)
        );
    }

    public function summarize(
        Request $request,
        int $conversationId
    ): JsonResponse {
        $conversation = WhatsappConversation::findOrFail(
            $conversationId
        );

        $liveMessages = $this->currentLiveCustomerMessages(
            $conversation
        );

        if ($liveMessages->isEmpty()) {
            return response()->json([
                'message' =>
                    'No current Telnyx customer messages are available '
                    .'for verified analysis.',
                'code' => 'no_live_telnyx_messages',
            ], 422);
        }

        $latestMessage = $liveMessages->last();

        $existing = ConversationSummary::query()
            ->where('conversation_id', $conversation->id)
            ->orderByDesc('generated_at')
            ->orderByDesc('created_at')
            ->first();

        if ($existing) {
            $existingPoints = $this->summaryKeyPoints($existing);

            $existingIsCurrent =
                (int) ($existingPoints['latest_message_id'] ?? 0)
                    === (int) $latestMessage->id
                && (int) (
                    $existingPoints['live_message_count'] ?? 0
                ) === $liveMessages->count()
                && ($existingPoints['source'] ?? null)
                    === 'verified_rules';

            if ($existingIsCurrent) {
                return response()->json(
                    $this->formatSummary($existing)
                );
            }
        }

        $messages = $liveMessages
            ->map(function (WhatsappMessage $message): array {
                return [
                    'id' => $message->id,
                    'direction' => $message->direction,
                    'message_type' => $message->message_type,
                    'body' => $this->textResolver->forModel(
                        $message
                    ),
                    'created_at' => $message->created_at,
                ];
            })
            ->values()
            ->all();

        $analysis = $this->assistant->analyze(
            $conversation,
            $messages
        );

        $keyPoints = [
            'intent' => $analysis['intent'],
            'travel_dates' => $analysis['travel_dates'],
            'destinations' => $analysis['destinations'],
            'passenger_count' =>
                $analysis['passenger_count'],
            'lead_score' => $analysis['lead_score'],
            'budget' => $analysis['budget'],
            'follow_up_tasks' =>
                $analysis['follow_up_tasks'],
            'reply_draft' => $analysis['reply_draft'],
            'follow_up_draft' =>
                $analysis['follow_up_draft'],
            'confidence' => $analysis['confidence'],
            'source' => 'verified_rules',
            'latest_message_id' => $latestMessage->id,
            'latest_message_at' =>
                $latestMessage->canonical_order_at
                ?? $latestMessage->whatsapp_timestamp
                ?? $latestMessage->sent_at
                ?? $latestMessage->created_at,
            'live_message_count' => $liveMessages->count(),
        ];

        $summary = ConversationSummary::create([
            'conversation_id' => $conversation->id,
            'summary' => $analysis['summary'],
            'key_points' => $keyPoints,
            'next_action' =>
                $analysis['follow_up_tasks'][0]['title']
                ?? null,
            'sentiment' => $analysis['sentiment'],
            'generated_at' => now(),
        ]);

        CustomerTimelineEvent::create([
            'customer_id' => $conversation->customer_id,
            'lead_id' => $conversation->lead_id,
            'user_id' => $request->user()?->id,
            'event_type' => 'ai_summary',
            'title' =>
                'Verified live WhatsApp intelligence generated',
            'description' => $analysis['summary'],
            'metadata' => [
                ...$analysis,
                'latest_message_id' => $latestMessage->id,
                'live_message_count' =>
                    $liveMessages->count(),
                'provider' => 'telnyx',
                'historical_messages_used' => false,
                'tasks_automatically_created' => false,
            ],
        ]);

        $notification = RealtimeNotification::create([
            'role' => 'Manager',
            'type' => 'system',
            'title' =>
                'Verified WhatsApp intelligence ready',
            'body' =>
                $conversation->customer_name
                ?: $conversation->phone,
            'link' => 'whatsapp',
        ]);

        $formatted = $this->formatSummary($summary);

        $this->audit->log(
            $request,
            'ai.travel_assistant.verified_live_generated',
            ConversationSummary::class,
            $summary->id,
            null,
            $formatted
        );

        $this->broadcaster->broadcast(
            'notification',
            $notification->toArray(),
            'role:Manager'
        );

        $this->broadcaster->broadcast(
            'conversation-updated',
            $conversation->fresh()->toArray()
        );

        return response()->json($formatted, 201);
    }

    private function currentLiveCustomerMessages(
        WhatsappConversation $conversation
    ): Collection {
        return WhatsappMessage::query()
            ->where(
                'conversation_id',
                $conversation->id
            )
            ->where('direction', 'inbound')
            ->whereRaw(
                "JSON_UNQUOTE("
                ."JSON_EXTRACT(payload, '$.provider')"
                .") = ?",
                ['telnyx']
            )
            ->orderBy('id')
            ->get();
    }

    private function summaryKeyPoints(
        ConversationSummary $summary
    ): array {
        $keyPoints = $summary->key_points;

        if (is_string($keyPoints)) {
            $decoded = json_decode($keyPoints, true);
            $keyPoints = is_array($decoded) ? $decoded : [];
        }

        return is_array($keyPoints) ? $keyPoints : [];
    }

    private function formatSummary(
        ConversationSummary $summary
    ): array {
        $keyPoints = $this->summaryKeyPoints($summary);

        return [
            'id' => $summary->id,
            'conversation_id' => $summary->conversation_id,
            'summary' => $summary->summary,
            'intent' =>
                $keyPoints['intent']
                ?? 'Not detected yet',
            'travel_dates' =>
                $keyPoints['travel_dates'] ?? [],
            'destinations' =>
                $keyPoints['destinations'] ?? [],
            'passenger_count' =>
                $keyPoints['passenger_count'] ?? null,
            'lead_score' =>
                $keyPoints['lead_score'] ?? 'Low',
            'budget' => $keyPoints['budget'] ?? '',
            'follow_up_tasks' =>
                $keyPoints['follow_up_tasks'] ?? [],
            'reply_draft' =>
                $keyPoints['reply_draft'] ?? '',
            'follow_up_draft' =>
                $keyPoints['follow_up_draft'] ?? '',
            'sentiment' => $summary->sentiment,
            'confidence' =>
                $keyPoints['confidence'] ?? 'Low',
            'source' =>
                $keyPoints['source']
                ?? 'verified_rules',
            'next_action' => $summary->next_action,
            'latest_message_id' =>
                $keyPoints['latest_message_id'] ?? null,
            'latest_message_at' =>
                $keyPoints['latest_message_at'] ?? null,
            'live_message_count' =>
                $keyPoints['live_message_count'] ?? 0,
            'historical_messages_used' => false,
            'is_current' => true,
            'generated_at' => $summary->generated_at,
        ];
    }
}
