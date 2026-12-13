<?php

namespace App\Services;

use App\Models\WhatsappConversation;
use App\Models\WhatsappMessage;
use App\Models\WhatsappWebhookEvent;
use Carbon\Carbon;
use RuntimeException;
use Throwable;

class WhatsappHistoryProcessor
{
    public function __construct(
        private WhatsappCustomerMatcher $matcher,
        private WhatsappConversationNameResolver $nameResolver,
        private WhatsappContactNameSyncer $contactNameSyncer,
        private SocketIoBroadcaster $broadcaster,
        private LeadInquiryService $leadInquiries,
        private WhatsappMessageTextResolver $messageTextResolver,
        private WhatsappInquiryLeadSyncService $whatsappInquirySync,
        private WhatsappConversationResolver $conversationResolver,
    ) {}

    public function process(array $history, array $value, bool $dryRun = false): array
    {
        $stored = [];
        $errors = [];
        $skipped = [];
        $skipBreakdown = [];
        $importBreakdown = [];
        $duplicates = 0;
        $messages = $this->extractMessages($history, $value);

        foreach ($messages as $message) {
            if ($reason = $this->skipReason($message, $value)) {
                $skipped[] = $reason;
                $skipBreakdown[$reason] = ($skipBreakdown[$reason] ?? 0) + 1;

                if (! $dryRun) {
                    $this->recordSkipped($message, $reason);
                }

                continue;
            }

            if (WhatsappMessage::query()->where('whatsapp_message_id', $this->messageId($message))->exists()) {
                $duplicates++;

                continue;
            }

            $importKind = $this->importKind($message);
            $importBreakdown[$importKind] = ($importBreakdown[$importKind] ?? 0) + 1;

            if ($dryRun) {
                continue;
            }

            try {
                $saved = $this->storeMessage($message, $value);

                if ($saved) {
                    $stored[] = $saved;
                }
            } catch (Throwable $exception) {
                $errors[] = $exception->getMessage();
                WhatsappWebhookEvent::create([
                    'event_type' => 'history_import_error',
                    'whatsapp_message_id' => $this->messageId($message) ?: null,
                    'status' => 'failed',
                    'payload' => $message,
                    'processed_at' => now(),
                ]);
            }
        }

        return [
            'messages' => $stored,
            'errors' => $errors,
            'skipped' => $skipped,
            'skip_breakdown' => $skipBreakdown,
            'import_breakdown' => $importBreakdown,
            'duplicates' => $duplicates,
            'messages_found' => count($messages),
        ];
    }

    private function extractMessages(array $history, array $value): array
    {
        $messages = [];

        foreach ($history['threads'] ?? [] as $thread) {
            if (! is_array($thread)) {
                continue;
            }

            $threadMessages = array_values(array_filter($thread['messages'] ?? [], 'is_array'));
            $threadMeta = $thread;
            unset($threadMeta['messages']);
            $threadCustomer = $this->threadCustomerNumber($thread, $value, $history);

            foreach ($threadMessages as $message) {
                $messages[] = [
                    ...$message,
                    '_thread' => $threadMeta,
                    '_history_context' => $history['history_context'] ?? null,
                    '_thread_customer_number' => $threadCustomer,
                ];
            }
        }

        if ($messages === [] && isset($history['messages']) && is_array($history['messages'])) {
            foreach ($history['messages'] as $message) {
                if (is_array($message)) {
                    $messages[] = $message;
                }
            }
        }

        if ($messages === [] && $this->looksLikeMessage($history)) {
            $messages[] = $history;
        }

        $unique = [];

        foreach ($messages as $message) {
            $key = $this->messageId($message) ?: md5(json_encode($message));
            $unique[$key] = $message;
        }

        return array_values($unique);
    }

    private function looksLikeMessage(array $node): bool
    {
        $hasIdentifier = $this->messageId($node) !== '';
        $hasContent = isset($node['text'])
            || isset($node['body'])
            || isset($node['message'])
            || isset($node['image'])
            || isset($node['video'])
            || isset($node['audio'])
            || isset($node['document'])
            || isset($node['sticker'])
            || isset($node['interactive'])
            || isset($node['template']);

        return $hasIdentifier && $hasContent;
    }

    private function storeMessage(array $historyMessage, array $value): ?WhatsappMessage
    {
        $messageId = $this->messageId($historyMessage);

        if ($messageId !== '' && WhatsappMessage::query()->where('whatsapp_message_id', $messageId)->exists()) {
            return null;
        }

        $direction = $this->direction($historyMessage, $value);
        $customerNumber = $this->customerNumber($historyMessage, $value, $direction);

        if ($customerNumber === '') {
            throw new RuntimeException('Unable to identify customer number in WhatsApp history payload.');
        }

        $phone = $this->matcher->normalize($customerNumber);
        $customer = $this->matcher->match($phone);
        $contact = collect($value['contacts'] ?? [])->first(function ($candidate) use ($phone): bool {
            return $this->matcher->normalize((string) ($candidate['wa_id'] ?? '')) === $phone;
        });
        $conversation = $this->conversationResolver->canonicalForPhoneLead($phone)
            ?: WhatsappConversation::query()
            ->where('phone', $phone)
            ->orWhere('phone', ltrim($phone, '+'))
            ->first();

        if (! $conversation) {
            $conversation = WhatsappConversation::create([
                'customer_id' => $customer?->id,
                'customer_name' => $this->nameResolver->resolve($customer, data_get($contact, 'profile.name'), null, $phone),
                'phone' => $phone,
                'status' => 'Open',
                'priority' => 'Normal',
                'unread_count' => 0,
            ]);
        }

        $resolvedName = $this->nameResolver->resolve($customer, data_get($contact, 'profile.name'), $conversation->customer_name, $phone);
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
            'message' => $historyMessage,
        ], 'meta_history');

        $messageTime = $this->messageTime($historyMessage);
        $messageType = $this->messageType($historyMessage);
        $messagePayload = $this->messagePayload($historyMessage);
        $messageBody = $this->messageTextResolver->resolve(
            $messagePayload,
            null,
            $historyMessage['caption'] ?? null,
            $messageType,
        );
        $message = WhatsappMessage::create([
            'conversation_id' => $conversation->id,
            'whatsapp_message_id' => $messageId ?: null,
            'direction' => $direction,
            'message_type' => $messageType,
            'body' => $messageBody,
            'status' => (string) ($historyMessage['status'] ?? ($direction === 'inbound' ? 'received' : 'sent')),
            'payload' => $messagePayload,
            'sent_by_name' => $direction === 'outbound_app' ? 'WhatsApp Business App' : null,
            'customer_number' => $phone,
            'media_url' => $this->mediaReference($historyMessage),
            'whatsapp_timestamp' => $messageTime,
            'sent_at' => $direction !== 'inbound' ? $messageTime : null,
            'template_name' => data_get($historyMessage, 'template.name'),
        ]);

        if ($messageTime) {
            $message->forceFill(['created_at' => $messageTime, 'updated_at' => $messageTime])->saveQuietly();
        }

        $latestMessageAt = $message->created_at ?: now();
        if (! $conversation->last_message_at || $latestMessageAt->greaterThan($conversation->last_message_at)) {
            $conversation->update(['last_message_at' => $latestMessageAt]);
        }

        if ($direction === 'inbound') {
            $this->whatsappInquirySync->syncConversation($conversation->fresh());
        } elseif ($direction === 'outbound_app') {
            $this->leadInquiries->markAppReply($conversation->fresh());
            $this->whatsappInquirySync->syncConversation($conversation->fresh());
        }

        WhatsappWebhookEvent::create([
            'event_type' => 'history_message_imported',
            'whatsapp_message_id' => $messageId ?: null,
            'conversation_id' => $conversation->id,
            'status' => $message->status,
            'payload' => $historyMessage,
            'processed_at' => now(),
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

    private function messageId(array $message): string
    {
        return trim((string) ($message['id'] ?? $message['message_id'] ?? data_get($message, 'key.id', '')));
    }

    private function skipReason(array $message, array $value): ?string
    {
        if ($this->messageId($message) === '') {
            return 'missing_message_id';
        }

        if ($this->isErrorMessage($message)) {
            return 'errors';
        }

        $direction = $this->direction($message, $value);
        if ($this->customerNumber($message, $value, $direction) === '') {
            return 'no_customer_number';
        }

        if (! $this->messageTime($message)) {
            return 'missing_or_invalid_timestamp';
        }

        if (! $this->hasBodyOrMedia($message)) {
            return 'no_body_or_media';
        }

        return null;
    }

    private function recordSkipped(array $message, string $reason): void
    {
        WhatsappWebhookEvent::create([
            'event_type' => 'history_import_skipped',
            'whatsapp_message_id' => $this->messageId($message) ?: null,
            'status' => $reason,
            'payload' => [
                'reason' => $reason,
                'message' => $message,
            ],
            'processed_at' => now(),
        ]);
    }

    private function direction(array $message, array $value): string
    {
        $source = strtolower((string) ($message['source'] ?? $message['send_source'] ?? ''));
        if (in_array($source, ['crm_admin', 'outbound_admin'], true) || ! empty($message['created_by'])) {
            return 'outbound_admin';
        }

        $fromMe = $message['from_me'] ?? $message['fromMe'] ?? data_get($message, 'key.fromMe');
        $explicit = strtolower((string) ($message['direction'] ?? ''));
        $from = $this->matcher->normalize($this->messageFrom($message));
        $businessNumbers = $this->businessNumbers($value);

        if ($fromMe === true || $fromMe === 1 || $fromMe === 'true' || in_array($explicit, ['outbound', 'outgoing', 'sent'], true)) {
            return 'outbound_app';
        }

        return $from !== '' && in_array($from, $businessNumbers, true) ? 'outbound_app' : 'inbound';
    }

    private function customerNumber(array $message, array $value, string $direction): string
    {
        $remoteJid = (string) data_get($message, 'key.remoteJid', '');
        $remotePhone = preg_replace('/@.+$/', '', $remoteJid) ?: '';
        $contacts = collect($value['contacts'] ?? [])->pluck('wa_id')->all();
        $contextCandidates = $this->phoneCandidatesFromNode([
            'context' => $message['context'] ?? null,
            'history_context' => $message['history_context'] ?? null,
            '_history_context' => $message['_history_context'] ?? null,
            'thread' => $message['_thread'] ?? null,
        ]);

        $candidates = $direction === 'inbound'
            ? [$this->messageFrom($message), $remotePhone, $message['_thread_customer_number'] ?? null, ...$contextCandidates, ...$contacts]
            : [$message['to'] ?? null, $message['recipient_id'] ?? null, data_get($message, 'customer.wa_id'), $remotePhone, $message['_thread_customer_number'] ?? null, ...$contextCandidates, ...$contacts, $this->messageFrom($message)];

        $businessNumbers = $this->businessNumbers($value);

        foreach ($candidates as $candidate) {
            $normalized = $this->matcher->normalize((string) $candidate);
            if ($normalized !== '' && ! in_array($normalized, $businessNumbers, true)) {
                return $normalized;
            }
        }

        return '';
    }

    private function messageType(array $message): string
    {
        $editedType = data_get($message, 'edit.message.type');
        if (is_string($editedType) && trim($editedType) !== '') {
            return trim($editedType);
        }

        if (! empty($message['type'])) {
            return (string) $message['type'];
        }

        foreach (['text', 'image', 'video', 'audio', 'document', 'sticker', 'location', 'contacts', 'interactive', 'template'] as $type) {
            if (array_key_exists($type, $message)) {
                return $type;
            }
        }

        return 'text';
    }

    private function importKind(array $message): string
    {
        return match ($this->messageType($message)) {
            'edit' => 'edit',
            'image', 'video', 'audio', 'voice', 'document', 'sticker', 'location', 'contacts', 'contact', 'media_placeholder' => 'media_placeholder',
            default => 'text',
        };
    }

    private function mediaReference(array $message): ?string
    {
        foreach (['image', 'video', 'audio', 'document', 'sticker'] as $type) {
            $reference = data_get($message, $type.'.url') ?? data_get($message, $type.'.link') ?? data_get($message, $type.'.id');
            if ($reference) {
                return (string) $reference;
            }
        }

        return null;
    }

    private function messagePayload(array $message): array
    {
        $payloadMessage = $message;
        $thread = $payloadMessage['_thread'] ?? null;
        $threadCustomer = $payloadMessage['_thread_customer_number'] ?? null;
        unset($payloadMessage['_thread'], $payloadMessage['_thread_customer_number']);

        if (is_array(data_get($payloadMessage, 'edit.message'))) {
            $edited = data_get($payloadMessage, 'edit.message');
            $payloadMessage = [
                ...$payloadMessage,
                ...$edited,
                'edit' => $payloadMessage['edit'],
                'type' => data_get($edited, 'type', $payloadMessage['type'] ?? 'text'),
            ];
        }

        return [
            'source' => 'history',
            'message' => $payloadMessage,
            'thread' => $thread,
            'thread_customer_number' => $threadCustomer,
            'history_context' => $payloadMessage['history_context'] ?? $payloadMessage['_history_context'] ?? null,
        ];
    }

    private function messageTime(array $message): ?Carbon
    {
        $timestamp = $message['timestamp'] ?? $message['message_timestamp'] ?? data_get($message, 'key.timestamp');

        if (is_numeric($timestamp)) {
            return Carbon::createFromTimestamp((int) $timestamp);
        }

        if (is_string($timestamp) && $timestamp !== '') {
            try {
                return Carbon::parse($timestamp);
            } catch (Throwable) {
                return null;
            }
        }

        return null;
    }

    private function messageFrom(array $message): string
    {
        return trim((string) (
            $message['from']
            ?? $message['sender']
            ?? data_get($message, 'customer.wa_id')
            ?? data_get($message, 'customer.phone')
            ?? data_get($message, 'context.from')
            ?? $message['_thread_customer_number']
            ?? ''
        ));
    }

    private function threadCustomerNumber(array $thread, array $value, array $history = []): string
    {
        $businessNumbers = $this->businessNumbers($value);

        $explicitCandidates = [
            $thread['customer_number'] ?? null,
            $thread['phone'] ?? null,
            $thread['wa_id'] ?? null,
            $thread['from'] ?? null,
            data_get($thread, 'customer.wa_id'),
            data_get($thread, 'customer.phone'),
            data_get($thread, 'contact.wa_id'),
            data_get($thread, 'profile.wa_id'),
            data_get($thread, 'participant.wa_id'),
            data_get($thread, 'participant.phone'),
            data_get($thread, 'metadata.customer_number'),
            data_get($thread, 'metadata.customer.wa_id'),
            data_get($thread, 'metadata.contact.wa_id'),
            ...$this->phoneCandidatesFromNode($thread),
            ...$this->phoneCandidatesFromNode($history['history_context'] ?? []),
            ...$this->phoneCandidatesFromNode($history['context'] ?? []),
        ];

        foreach ($explicitCandidates as $candidate) {
            $normalized = $this->matcher->normalize((string) $candidate);
            if ($normalized !== '' && ! in_array($normalized, $businessNumbers, true)) {
                return $normalized;
            }
        }

        foreach ($thread['messages'] ?? [] as $message) {
            if (! is_array($message)) {
                continue;
            }

            $normalized = $this->matcher->normalize((string) ($message['from'] ?? $message['sender'] ?? ''));
            if ($normalized !== '' && ! in_array($normalized, $businessNumbers, true)) {
                return $normalized;
            }
        }

        foreach ($value['contacts'] ?? [] as $contact) {
            $normalized = $this->matcher->normalize((string) ($contact['wa_id'] ?? ''));
            if ($normalized !== '' && ! in_array($normalized, $businessNumbers, true)) {
                return $normalized;
            }
        }

        return '';
    }

    private function businessNumbers(array $value): array
    {
        $candidates = [
            data_get($value, 'metadata.display_phone_number'),
            data_get($value, 'metadata.phone_number_id'),
            config('services.whatsapp.expected_phone'),
            config('services.whatsapp.phone_number_id'),
        ];

        return array_values(array_unique(array_filter(array_map(
            fn (mixed $candidate): string => $this->matcher->normalize((string) $candidate),
            $candidates,
        ))));
    }

    private function hasBodyOrMedia(array $message): bool
    {
        if ($this->isErrorMessage($message)) {
            return false;
        }

        if (filled(data_get($message, 'text.body')) || filled($message['text'] ?? null) || filled($message['body'] ?? null) || filled(data_get($message, 'edit.message.text.body')) || filled(data_get($message, 'edit.message.body'))) {
            return true;
        }

        foreach (['image', 'video', 'audio', 'voice', 'document', 'sticker', 'location', 'contacts', 'contact', 'interactive', 'media_placeholder'] as $type) {
            if (($message['type'] ?? null) === $type || array_key_exists($type, $message)) {
                return true;
            }
        }

        return false;
    }

    private function isErrorMessage(array $message): bool
    {
        return ($message['type'] ?? null) === 'errors' || ! empty($message['errors']);
    }

    private function phoneCandidatesFromNode(mixed $node): array
    {
        $candidates = [];
        $walk = function (mixed $value, string $key = '') use (&$walk, &$candidates): void {
            if (is_array($value)) {
                foreach ($value as $childKey => $childValue) {
                    if ($childKey === 'messages') {
                        continue;
                    }

                    $walk($childValue, (string) $childKey);
                }

                return;
            }

            if (! is_scalar($value)) {
                return;
            }

            $text = trim((string) $value);
            if ($text === '' || str_starts_with($text, 'wamid.')) {
                return;
            }

            $digits = preg_replace('/\D+/', '', $text) ?? '';
            if (strlen($digits) < 8 || strlen($digits) > 16) {
                return;
            }

            $key = strtolower($key);
            $hasPhoneHint = str_contains($key, 'phone')
                || str_contains($key, 'wa')
                || str_contains($key, 'customer')
                || str_contains($key, 'recipient')
                || str_contains($key, 'contact')
                || in_array($key, ['to', 'from', 'sender'], true);

            if ($hasPhoneHint) {
                $candidates[] = $text;
            }
        };

        $walk($node);

        return array_values(array_unique($candidates));
    }
}
