<?php

namespace App\Services;

use App\Models\CustomerTimelineEvent;
use App\Models\WhatsappConversation;
use App\Models\WhatsappMessage;
use App\Models\WhatsappWebhookEvent;
use Carbon\Carbon;
use Throwable;

class SmbMessageEchoProcessor
{
    public function __construct(
        private WhatsappCustomerMatcher $matcher,
        private WhatsappConversationNameResolver $nameResolver,
        private WhatsappContactNameSyncer $contactNameSyncer,
        private SocketIoBroadcaster $broadcaster,
        private WhatsappMessageTextResolver $messageTextResolver,
        private LeadInquiryService $leadInquiries,
        private WhatsappInquiryLeadSyncService $whatsappInquirySync,
        private WhatsappConversationResolver $conversationResolver,
    ) {}

    public function processPayload(array $payload, ?WhatsappWebhookEvent $rawEvent = null): array
    {
        $stored = [];
        $errors = [];

        foreach ($this->extractEchoes($payload) as $echo) {
            try {
                $message = $this->storeEcho($echo['message'], $echo['value']);

                if ($message) {
                    $stored[] = $message;
                }
            } catch (Throwable $exception) {
                $errors[] = $exception->getMessage();
            }
        }

        if ($rawEvent) {
            $rawEvent->update([
                'processing_error' => $errors === [] ? null : implode(' | ', array_unique($errors)),
                'processed_at' => now(),
            ]);
        }

        foreach ($errors as $error) {
            WhatsappWebhookEvent::create([
                'provider' => 'meta_direct',
                'event_type' => 'webhook_parse_error',
                'raw_event_type' => 'smb_message_echoes',
                'status' => 'failed',
                'payload' => $payload,
                'processing_error' => $error,
                'processed_at' => now(),
            ]);
        }

        return [
            'messages' => $stored,
            'errors' => $errors,
            'echoes_found' => count($this->extractEchoes($payload)),
        ];
    }

    public function hasEchoes(array $payload): bool
    {
        return $this->extractEchoes($payload) !== [];
    }

    private function extractEchoes(array $payload): array
    {
        $echoes = [];

        foreach (($payload['entry'] ?? []) as $entry) {
            foreach (($entry['changes'] ?? []) as $change) {
                $field = strtolower((string) ($change['field'] ?? ''));
                $value = (array) ($change['value'] ?? []);
                $isEchoField = in_array($field, ['smb_message_echoes', 'message_echoes'], true);

                $candidates = [
                    $value['smb_message_echoes'] ?? [],
                    $value['message_echoes'] ?? [],
                    data_get($value, 'data.smb_message_echoes', []),
                    data_get($value, 'data.message_echoes', []),
                ];

                if ($isEchoField) {
                    $candidates[] = $value['messages'] ?? [];
                    $candidates[] = data_get($value, 'data.messages', []);

                    if (array_is_list($value)) {
                        $candidates[] = $value;
                    }
                }

                foreach ($candidates as $messages) {
                    foreach ($this->messageList($messages) as $message) {
                        $echoes[] = ['message' => $message, 'value' => $value];
                    }
                }
            }
        }

        foreach (['smb_message_echoes', 'message_echoes'] as $key) {
            foreach ($this->messageList($payload[$key] ?? []) as $message) {
                $echoes[] = ['message' => $message, 'value' => $payload];
            }
        }

        $unique = [];

        foreach ($echoes as $echo) {
            $message = $echo['message'];
            $key = (string) ($message['id'] ?? $message['message_id'] ?? md5(json_encode($message)));
            $unique[$key] = $echo;
        }

        return array_values($unique);
    }

    private function messageList(mixed $messages): array
    {
        if (! is_array($messages) || $messages === []) {
            return [];
        }

        if (! array_is_list($messages)) {
            return isset($messages['id']) || isset($messages['message_id']) ? [$messages] : [];
        }

        return array_values(array_filter($messages, 'is_array'));
    }

    private function storeEcho(array $echo, array $value): ?WhatsappMessage
    {
        $messageId = trim((string) ($echo['id'] ?? $echo['message_id'] ?? ''));

        if ($messageId !== '') {
            $existing = WhatsappMessage::query()->where('whatsapp_message_id', $messageId)->first();

            if ($existing) {
                return null;
            }
        }

        $customerNumber = $this->customerNumber($echo, $value);

        if ($customerNumber === '') {
            throw new \RuntimeException('Unable to identify customer number in smb_message_echoes payload.');
        }

        $normalizedPhone = $this->matcher->normalize($customerNumber);
        $customer = $this->matcher->match($normalizedPhone);
        $contact = collect($value['contacts'] ?? [])->first(function ($candidate) use ($normalizedPhone): bool {
            return $this->matcher->normalize((string) ($candidate['wa_id'] ?? '')) === $normalizedPhone;
        });

        $conversation = $this->conversationResolver->canonicalForPhoneLead($normalizedPhone)
            ?: WhatsappConversation::query()
            ->where('phone', $normalizedPhone)
            ->orWhere('phone', ltrim($normalizedPhone, '+'))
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

        $this->contactNameSyncer->syncConversation($conversation->fresh(), [
            'contact' => $contact,
            'contacts' => $value['contacts'] ?? [],
            'message' => $echo,
        ], 'whatsapp_profile');

        $messageTime = ! empty($echo['timestamp']) && is_numeric($echo['timestamp'])
            ? Carbon::createFromTimestamp((int) $echo['timestamp'])
            : now();
        $message = WhatsappMessage::create([
            'conversation_id' => $conversation->id,
            'whatsapp_message_id' => $messageId !== '' ? $messageId : null,
            'direction' => 'outbound_app',
            'message_type' => $this->messageType($echo),
            'body' => $this->messageTextResolver->resolve(
                $echo,
                null,
                $echo['caption'] ?? null,
                $this->messageType($echo),
            ),
            'status' => (string) ($echo['status'] ?? 'sent'),
            'payload' => $echo,
            'sent_by_name' => 'WhatsApp Business App',
            'customer_number' => $normalizedPhone,
            'media_url' => $this->mediaReference($echo),
            'whatsapp_timestamp' => $messageTime,
            'sent_at' => $messageTime,
            'template_name' => data_get($echo, 'template.name'),
        ]);

        if (! empty($echo['timestamp']) && is_numeric($echo['timestamp'])) {
            $message->forceFill(['created_at' => $messageTime])->saveQuietly();
        }

        $conversation->update([
            'last_message_at' => $message->created_at ?: now(),
            'status' => $conversation->status === 'Closed' ? 'Open' : $conversation->status,
        ]);
        $this->whatsappInquirySync->syncConversation($conversation->fresh());
        $this->leadInquiries->markAppReply($conversation->fresh(), (string) ($message->body ?? ''), $messageTime);

        WhatsappWebhookEvent::create([
            'provider' => 'meta_direct',
            'event_type' => 'message_outbound_app',
            'raw_event_type' => 'smb_message_echoes',
            'whatsapp_message_id' => $messageId !== '' ? $messageId : null,
            'conversation_id' => $conversation->id,
            'status' => $message->status,
            'payload' => $echo,
            'processed_at' => now(),
        ]);

        CustomerTimelineEvent::create([
            'customer_id' => $conversation->customer_id,
            'lead_id' => $conversation->lead_id,
            'event_type' => 'whatsapp_message',
            'title' => 'WhatsApp Business App message sent',
            'description' => $message->body,
            'metadata' => [
                'conversation_id' => $conversation->id,
                'message_id' => $message->id,
                'direction' => 'outbound_app',
                'source_event' => 'smb_message_echoes',
            ],
        ]);

        $freshConversation = $conversation->fresh();
        $freshMessage = $message->fresh();
        $broadcastPayload = [
            ...$freshMessage->toArray(),
            'canonical_order_at' => WhatsappMessageOrdering::at($freshMessage)?->toDateTimeString(),
            'conversation' => $freshConversation->toArray(),
        ];

        $this->broadcaster->broadcast('message-created', $broadcastPayload, 'conversation:'.$conversation->id);
        $this->broadcaster->broadcast('conversation-updated', $freshConversation->toArray());

        return $message;
    }

    private function customerNumber(array $echo, array $value): string
    {
        $businessNumbers = array_filter([
            $this->matcher->normalize((string) data_get($value, 'metadata.display_phone_number', '')),
            $this->matcher->normalize((string) config('services.whatsapp.expected_phone', '')),
        ]);
        $contacts = collect($value['contacts'] ?? [])->pluck('wa_id')->all();
        $candidates = [
            data_get($echo, 'customer.wa_id'),
            $echo['customer_number'] ?? null,
            $echo['recipient_id'] ?? null,
            $echo['to'] ?? null,
            data_get($echo, 'context.from'),
            ...$contacts,
            $echo['from'] ?? null,
        ];

        foreach ($candidates as $candidate) {
            $normalized = $this->matcher->normalize((string) $candidate);

            if ($normalized !== '' && ! in_array($normalized, $businessNumbers, true)) {
                return $normalized;
            }
        }

        return '';
    }

    private function messageType(array $echo): string
    {
        if (! empty($echo['type'])) {
            return (string) $echo['type'];
        }

        foreach (['text', 'image', 'video', 'audio', 'document', 'sticker', 'location', 'contacts', 'interactive', 'template'] as $type) {
            if (array_key_exists($type, $echo)) {
                return $type;
            }
        }

        return 'text';
    }

    private function mediaReference(array $echo): ?string
    {
        foreach (['image', 'video', 'audio', 'document', 'sticker'] as $type) {
            $reference = data_get($echo, $type.'.url') ?? data_get($echo, $type.'.link') ?? data_get($echo, $type.'.id');

            if ($reference) {
                return (string) $reference;
            }
        }

        return null;
    }
}
