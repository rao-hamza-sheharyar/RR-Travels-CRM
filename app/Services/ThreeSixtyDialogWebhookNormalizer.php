<?php

namespace App\Services;

use App\Models\CustomerTimelineEvent;
use App\Models\WhatsappConversation;
use App\Models\WhatsappMessage;
use App\Models\WhatsappMessageReaction;
use App\Models\WhatsappWebhookEvent;
use Illuminate\Support\Facades\DB;

class ThreeSixtyDialogWebhookNormalizer
{
    public function __construct(
        private WhatsappCustomerMatcher $matcher,
        private WhatsappConversationNameResolver $nameResolver,
        private SocketIoBroadcaster $broadcaster,
        private WhatsappConversationResolver $conversationResolver,
    ) {}

    public function process(WhatsappWebhookEvent $rawEvent): array
    {
        $payload = $rawEvent->payload ?? [];
        $storedMessages = 0;
        $statuses = 0;
        $history = 0;

        foreach (($payload['entry'] ?? []) as $entry) {
            foreach (($entry['changes'] ?? []) as $change) {
                $field = (string) ($change['field'] ?? $rawEvent->raw_event_type ?? 'unknown');
                $value = (array) ($change['value'] ?? []);

                foreach (($value['messages'] ?? []) as $message) {
                    $direction = $this->messageDirection((array) $message, $value);
                    $this->storeMessage((array) $message, $value, $direction, 'messages');
                    $storedMessages++;
                }

                foreach (($value['smb_message_echoes'] ?? []) as $message) {
                    $this->storeMessage((array) $message, $value, 'outbound_app', 'smb_message_echoes');
                    $storedMessages++;
                }

                foreach (($value['message_echoes'] ?? []) as $message) {
                    $this->storeMessage((array) $message, $value, 'outbound_app', 'message_echoes');
                    $storedMessages++;
                }

                foreach (($value['statuses'] ?? []) as $status) {
                    $this->updateMessageStatus((array) $status);
                    $statuses++;
                }

                foreach (($value['history'] ?? []) as $historyEvent) {
                    WhatsappWebhookEvent::create([
                        'provider' => '360dialog',
                        'event_type' => 'history',
                        'raw_event_type' => $field,
                        'whatsapp_message_id' => (string) ($historyEvent['id'] ?? ''),
                        'status' => (string) ($historyEvent['status'] ?? 'received'),
                        'payload' => (array) $historyEvent,
                        'processed_at' => now(),
                    ]);
                    $history++;
                }
            }
        }

        if (empty($payload['entry'])) {
            WhatsappWebhookEvent::create([
                'provider' => '360dialog',
                'event_type' => 'unmapped_payload',
                'raw_event_type' => $rawEvent->raw_event_type,
                'status' => 'received',
                'payload' => $payload,
                'processed_at' => now(),
            ]);
        }

        $rawEvent->update([
            'status' => 'processed',
            'processed_at' => now(),
            'processing_error' => null,
        ]);

        return [
            'messages' => $storedMessages,
            'statuses' => $statuses,
            'history' => $history,
        ];
    }

    private function storeMessage(array $message, array $value, string $direction, string $sourceEvent): WhatsappMessage
    {
        $customerNumber = $this->customerNumber($message, $value, $direction);
        $normalizedPhone = $this->matcher->normalize($customerNumber);
        $contact = collect($value['contacts'] ?? [])->firstWhere('wa_id', $customerNumber)
            ?: collect($value['contacts'] ?? [])->firstWhere('wa_id', (string) ($message['from'] ?? ''));
        $customer = $this->matcher->match($normalizedPhone);
        $messageId = (string) ($message['id'] ?? '');
        $body = $this->messageBody($message);

        $conversation = $this->conversationResolver->canonicalForPhoneLead($normalizedPhone)
            ?: WhatsappConversation::query()
            ->where('phone', $normalizedPhone)
            ->orWhere('phone', $customerNumber)
            ->orderByDesc('updated_at')
            ->first();

        if (! $conversation) {
            $conversation = WhatsappConversation::create([
                'customer_id' => $customer?->id,
                'customer_name' => $this->nameResolver->resolve($customer, data_get($contact, 'profile.name'), null, $normalizedPhone),
                'phone' => $normalizedPhone,
                'status' => 'Open',
                'priority' => 'Normal',
                'unread_count' => 0,
            ]);
        }

        $resolvedName = $this->nameResolver->resolve($customer, data_get($contact, 'profile.name'), $conversation->customer_name, $normalizedPhone);
        $conversationUpdates = [];

        if ($customer && $conversation->customer_id !== $customer->id) {
            $conversationUpdates['customer_id'] = $customer->id;
        }

        if ($resolvedName && $resolvedName !== $conversation->customer_name) {
            $conversationUpdates['customer_name'] = $resolvedName;
        }

        if ($conversationUpdates !== []) {
            $conversation->update($conversationUpdates);
        }

        if (($message['type'] ?? null) === 'reaction') {
            $emoji = trim((string) data_get($message, 'reaction.emoji', ''));
            $targetMessageId = trim((string) data_get($message, 'reaction.message_id', ''));
            $target = $targetMessageId !== ''
                ? WhatsappMessage::query()->where('whatsapp_message_id', $targetMessageId)->first()
                : null;

            WhatsappWebhookEvent::create([
                'provider' => '360dialog',
                'event_type' => 'message_reaction',
                'raw_event_type' => $sourceEvent,
                'whatsapp_message_id' => $messageId ?: ($targetMessageId ?: null),
                'conversation_id' => $conversation->id,
                'status' => $emoji === '' ? 'ignored' : 'received',
                'payload' => $message,
                'processed_at' => now(),
            ]);

            if ($emoji !== '' && $target) {
                WhatsappMessageReaction::updateOrCreate([
                    'conversation_id' => $conversation->id,
                    'target_whatsapp_message_id' => $targetMessageId,
                    'customer_number' => $normalizedPhone,
                    'emoji' => $emoji,
                ], [
                    'message_id' => $target->id,
                    'payload' => [
                        'provider' => '360dialog',
                        'source_event' => $sourceEvent,
                        'message' => $message,
                        'metadata' => $value['metadata'] ?? [],
                        'contact' => $contact,
                    ],
                ]);

                $target->load('reactions');
                $freshConversation = $conversation->fresh();
                $this->broadcaster->broadcast('message-created', [
                    ...$target->toArray(),
                    'canonical_order_at' => WhatsappMessageOrdering::at($target)?->toDateTimeString(),
                    'reactions' => $target->reactions->map(fn (WhatsappMessageReaction $reaction): array => [
                        'id' => $reaction->id,
                        'emoji' => $reaction->emoji,
                        'customer_number' => $reaction->customer_number,
                        'created_at' => $reaction->created_at,
                    ])->values(),
                    'conversation' => $freshConversation->toArray(),
                ], 'conversation:'.$conversation->id);
                $this->broadcaster->broadcast('conversation-updated', $freshConversation->toArray());

                return $target;
            }

            $body = $emoji !== '' ? 'Customer reacted '.$emoji : '[Reaction]';
        }

        $messageData = [
            'conversation_id' => $conversation->id,
            'direction' => $direction,
            'message_type' => (string) ($message['type'] ?? 'text'),
            'body' => $body,
            'status' => $direction === 'inbound' ? 'received' : 'sent',
            'payload' => [
                'provider' => '360dialog',
                'source_event' => $sourceEvent,
                'message' => $message,
                'metadata' => $value['metadata'] ?? [],
                'contact' => $contact,
            ],
            'sent_by_name' => $direction === 'outbound_app' ? 'WhatsApp Business App' : null,
            'customer_number' => $normalizedPhone,
            'media_url' => $this->mediaId($message),
            'template_name' => $message['template']['name'] ?? null,
        ];

        $saved = $messageId
            ? WhatsappMessage::updateOrCreate(['whatsapp_message_id' => $messageId], $messageData)
            : WhatsappMessage::create($messageData);

        WhatsappWebhookEvent::create([
            'provider' => '360dialog',
            'event_type' => match ($direction) {
                'outbound_app' => 'message_outbound_app',
                'outbound_admin' => 'message_outbound_api',
                default => 'message_inbound',
            },
            'raw_event_type' => $sourceEvent,
            'whatsapp_message_id' => $messageId ?: null,
            'conversation_id' => $conversation->id,
            'status' => $saved->status,
            'payload' => $message,
            'processed_at' => now(),
        ]);

        if ($saved->wasRecentlyCreated) {
            $update = [
                'last_message_at' => now(),
                'status' => $conversation->status === 'Closed' ? 'Open' : $conversation->status,
            ];

            if ($direction === 'inbound') {
                $update['unread_count'] = DB::raw('unread_count + 1');
            }

            $conversation->update($update);

            CustomerTimelineEvent::create([
                'customer_id' => $conversation->customer_id,
                'lead_id' => $conversation->lead_id,
                'event_type' => 'whatsapp_message',
                'title' => $direction === 'inbound' ? 'WhatsApp message received via 360dialog' : 'WhatsApp message synced via 360dialog',
                'description' => $body,
                'metadata' => [
                    'provider' => '360dialog',
                    'source_event' => $sourceEvent,
                    'conversation_id' => $conversation->id,
                    'message_id' => $saved->id,
                    'direction' => $direction,
                ],
            ]);
        }

        $freshConversation = $conversation->fresh();
        $freshMessage = $saved->fresh();
        $payload = [
            ...$freshMessage->toArray(),
            'canonical_order_at' => WhatsappMessageOrdering::at($freshMessage)?->toDateTimeString(),
            'conversation' => $freshConversation->toArray(),
        ];

        $this->broadcaster->broadcast('message-created', $payload, 'conversation:'.$conversation->id);
        $this->broadcaster->broadcast('conversation-updated', $freshConversation->toArray());

        return $saved;
    }

    private function updateMessageStatus(array $status): void
    {
        $messageId = (string) ($status['id'] ?? '');
        $message = $messageId ? WhatsappMessage::query()->where('whatsapp_message_id', $messageId)->first() : null;

        WhatsappWebhookEvent::create([
            'provider' => '360dialog',
            'event_type' => 'message_status',
            'raw_event_type' => 'statuses',
            'whatsapp_message_id' => $messageId ?: null,
            'conversation_id' => $message?->conversation_id,
            'status' => (string) ($status['status'] ?? 'updated'),
            'payload' => $status,
            'processed_at' => now(),
        ]);

        if (! $message) {
            return;
        }

        $payload = $message->payload ?? [];
        $payload['latest_360dialog_status'] = $status;
        $message->update([
            'status' => (string) ($status['status'] ?? 'updated'),
            'payload' => $payload,
        ]);
    }

    private function messageDirection(array $message, array $value): string
    {
        if (($message['from_me'] ?? false) === true || ($message['direction'] ?? null) === 'outbound') {
            return 'outbound_admin';
        }

        $from = $this->matcher->normalize((string) ($message['from'] ?? ''));
        $displayPhone = $this->matcher->normalize((string) data_get($value, 'metadata.display_phone_number', ''));

        return $from !== '' && $displayPhone !== '' && $from === $displayPhone ? 'outbound_admin' : 'inbound';
    }

    private function customerNumber(array $message, array $value, string $direction): string
    {
        if ($direction !== 'inbound') {
            return (string) (
                $message['to']
                ?? $message['recipient_id']
                ?? data_get(collect($value['contacts'] ?? [])->first(), 'wa_id')
                ?? $message['from']
                ?? ''
            );
        }

        return (string) ($message['from'] ?? '');
    }

    private function messageBody(array $message): string
    {
        return (string) (
            data_get($message, 'text.body')
            ?? data_get($message, 'button.text')
            ?? data_get($message, 'interactive.button_reply.title')
            ?? data_get($message, 'interactive.list_reply.title')
            ?? data_get($message, 'image.caption')
            ?? data_get($message, 'document.caption')
            ?? data_get($message, 'template.name')
            ?? '['.($message['type'] ?? 'message').']'
        );
    }

    private function mediaId(array $message): ?string
    {
        foreach (['image', 'video', 'audio', 'document', 'sticker'] as $type) {
            if (! empty($message[$type]['id'])) {
                return (string) $message[$type]['id'];
            }
        }

        return null;
    }
}
