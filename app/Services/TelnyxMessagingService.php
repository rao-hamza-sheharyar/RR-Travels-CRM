<?php

namespace App\Services;

use App\Models\WhatsappConversation;
use App\Models\WhatsappMessage;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class TelnyxMessagingService
{
    public function __construct(
        private OmnichannelActivityService $activities,
        private WhatsappConversationResolver $conversationResolver,
    ) {}

    public function sendSms(object $lead, object $agent, string $body): object
    {
        $this->ensureConfigured('sms');
        $to = $this->e164((string) ($lead->phone ?? ''), 'Recipient phone number');
        $from = $this->e164((string) config('telnyx.phone_number'), 'Telnyx sender number');

        $payload = [
            'from' => $from,
            'to' => $to,
            'text' => $body,
            'type' => 'SMS',
            'messaging_profile_id' => config('telnyx.messaging_profile_id'),
            'webhook_url' => $this->messagingWebhookUrl(),
        ];

        $json = $this->post('/v2/messages', $payload);
        $message = (array) ($json['data'] ?? []);
        $id = (string) ($message['id'] ?? '');
        if ($id === '') {
            throw new RuntimeException('Telnyx SMS response did not include a message ID.');
        }

        return $this->activities->record([
            'lead_id' => $lead->id,
            'agent_id' => $agent->id,
            'customer_id' => $lead->customer_id ?? null,
            'booking_id' => $lead->booking_id ?? null,
            'channel' => 'sms',
            'direction' => 'outbound',
            'provider' => 'telnyx',
            'provider_sid' => $id,
            'external_event_id' => $id.':queued',
            'status' => $this->messageStatus($message),
            'sender' => $this->fromNumber($message) ?: $from,
            'recipient' => $this->toNumber($message) ?: $to,
            'body' => $body,
            'metadata' => ['telnyx_response' => $this->safeResponse($message)],
        ]);
    }

    public function sendWhatsapp(object $lead, object $agent, string $body): object
    {
        $this->ensureConfigured('whatsapp');
        $to = $this->e164((string) ($lead->phone ?? ''), 'WhatsApp recipient number');
        $from = $this->e164((string) config('telnyx.phone_number'), 'Telnyx WhatsApp sender number');

        $payload = [
            'from' => $this->whatsappFromNumber(),
            'to' => $to,
            'whatsapp_message' => [
                'type' => 'text',
                'text' => [
                    'body' => $body,
                    'preview_url' => false,
                ],
            ],
            'webhook_url' => $this->messagingWebhookUrl(),
        ];

        $json = $this->post('/v2/messages/whatsapp', $payload);
        $message = (array) ($json['data'] ?? []);
        $id = (string) ($message['id'] ?? '');
        if ($id === '') {
            throw new RuntimeException('Telnyx WhatsApp response did not include a message ID.');
        }

        $activity = $this->activities->record([
            'lead_id' => $lead->id,
            'agent_id' => $agent->id,
            'customer_id' => $lead->customer_id ?? null,
            'booking_id' => $lead->booking_id ?? null,
            'channel' => 'whatsapp',
            'direction' => 'outbound',
            'provider' => 'telnyx',
            'provider_sid' => $id,
            'external_event_id' => $id.':queued',
            'status' => $this->messageStatus($message),
            'sender' => $this->fromNumber($message) ?: $from,
            'recipient' => $this->toNumber($message) ?: $to,
            'body' => $body,
            'metadata' => ['telnyx_response' => $this->safeResponse($message)],
        ]);

        $this->storeWhatsappMessage($lead, $agent, $id, $to, $body, $message);

        return $activity;
    }

    // TELNYX_WHATSAPP_AUDIO_SEND_V2
    public function sendWhatsappAudio(
        object $lead,
        object $agent,
        string $mediaUrl,
        string $localPath,
        string $mimeType = 'audio/ogg',
        string $filename = 'voice-note.ogg'
    ): object {
        $this->ensureConfigured('whatsapp');

        $to = $this->e164(
            (string) ($lead->phone ?? ''),
            'WhatsApp recipient number'
        );

        $from = $this->e164(
            (string) config('telnyx.phone_number'),
            'Telnyx WhatsApp sender number'
        );

        $mediaUrl = trim($mediaUrl);

        if (
            ! filter_var(
                $mediaUrl,
                FILTER_VALIDATE_URL
            )
            || ! str_starts_with(
                strtolower($mediaUrl),
                'https://'
            )
        ) {
            throw new RuntimeException(
                'WhatsApp audio URL must be a public HTTPS URL.'
            );
        }

        $payload = [
            'from' => $this->whatsappFromNumber(),
            'to' => $to,

            'whatsapp_message' => [
                'type' => 'audio',

                'audio' => [
                    'link' => $mediaUrl,
                ],
            ],

            'webhook_url' => $this->messagingWebhookUrl(),
        ];

        $json = $this->post(
            '/v2/messages/whatsapp',
            $payload
        );

        $message = (array) ($json['data'] ?? []);
        $id = (string) ($message['id'] ?? '');

        if ($id === '') {
            throw new RuntimeException(
                'Telnyx WhatsApp audio response did '
                .'not include a message ID.'
            );
        }

        $activity = $this->activities->record([
            'lead_id' => $lead->id,
            'agent_id' => $agent->id,

            'customer_id' =>
                $lead->customer_id ?? null,

            'booking_id' =>
                $lead->booking_id ?? null,

            'channel' => 'whatsapp',
            'direction' => 'outbound',
            'provider' => 'telnyx',
            'provider_sid' => $id,
            'external_event_id' => $id.':queued',

            'status' =>
                $this->messageStatus($message),

            'sender' =>
                $this->fromNumber($message)
                ?: $from,

            'recipient' =>
                $this->toNumber($message)
                ?: $to,

            'body' => '[Voice message]',

            'metadata' => [
                'message_type' => 'audio',
                'media_url' => $mediaUrl,
                'local_path' => $localPath,
                'mime_type' => $mimeType,
                'filename' => $filename,

                'telnyx_response' =>
                    $this->safeResponse($message),
            ],
        ]);

        $this->storeWhatsappAudioMessage(
            $lead,
            $agent,
            $id,
            $to,
            $mediaUrl,
            $localPath,
            $mimeType,
            $filename,
            $message
        );

        return $activity;
    }

    public function isConfigured(): bool
    {
        return (bool) config('telnyx.enabled')
            && filled(config('telnyx.api_key'))
            && filled(config('telnyx.phone_number'));
    }

    private function ensureConfigured(string $channel): void
    {
        if (! $this->isConfigured()) {
            throw new RuntimeException('Telnyx is not enabled or credentials are incomplete.');
        }

        $enabled = match ($channel) {
            'sms' => (bool) config('telnyx.sms_enabled', true),
            'whatsapp' => (bool) config('telnyx.whatsapp_enabled', false),
            default => false,
        };
        if (! $enabled) {
            throw new RuntimeException('Telnyx '.strtoupper($channel).' sending is disabled.');
        }
    }

    private function post(string $path, array $payload): array
    {
        // TELNYX_WHATSAPP_SENDER_FIX_V1
        // Always bind WhatsApp outbound messages to the current
        // Telnyx WhatsApp number and Messaging Profile.
        if (
            str_contains(
                strtolower($path),
                'messages/whatsapp'
            )
        ) {
            $payload['from'] = '+442046206160';
            $payload['messaging_profile_id'] = (string) (
                config('services.telnyx.messaging_profile_id')
                ?: env('TELNYX_MESSAGING_PROFILE_ID')
            );

            if ($payload['messaging_profile_id'] === '') {
                throw new \RuntimeException(
                    'TELNYX_MESSAGING_PROFILE_ID is missing.'
                );
            }
        }

        // TELNYX_WHATSAPP_FROM_GUARD_V1
        if (
            str_contains(
                (string) $path,
                'messages/whatsapp'
            )
        ) {
            $payload['from'] = '+442046206160';
            $payload['messaging_profile_id'] = '40019f8f-8ecb-4f49-8606-92ab2c3bf2da';

            if (
                isset($payload['to'])
                && is_string($payload['to'])
            ) {
                $recipientDigits = preg_replace(
                    '/\D+/',
                    '',
                    $payload['to']
                ) ?: '';

                $payload['to'] = $recipientDigits === ''
                    ? ''
                    : '+'.$recipientDigits;
            }
        }


        $response = Http::acceptJson()
            ->asJson()
            ->withToken((string) config('telnyx.api_key'))
            ->timeout((int) config('telnyx.request_timeout', 10))
            ->post('https://api.telnyx.com'.$path, array_filter($payload, fn ($value) => $value !== null && $value !== ''));

        if (! $response->successful()) {
            $message = (string) data_get($response->json(), 'errors.0.detail', 'Telnyx message could not be queued.');
            throw new RuntimeException($message);
        }

        return (array) $response->json();
    }

    private function storeWhatsappMessage(object $lead, object $agent, string $messageId, string $to, string $body, array $providerResponse): void
    {
        $conversation = $this->conversationResolver->canonicalForPhoneLead($to, (int) $lead->id)
            ?? WhatsappConversation::create([
                'lead_id' => $lead->id,
                'customer_id' => $lead->customer_id ?? null,
                'assigned_to' => $lead->assigned_agent_id ?? $agent->id,
                'customer_name' => $lead->name ?? $to,
                'name_source' => 'crm_lead',
                'phone' => $to,
                'status' => 'Open',
                'priority' => 'Normal',
                'labels' => [],
                'unread_count' => 0,
                'last_message_at' => now(),
            ]);

        WhatsappMessage::firstOrCreate(
            ['whatsapp_message_id' => $messageId],
            [
                'conversation_id' => $conversation->id,
                'direction' => 'outbound',
                'message_type' => 'text',
                'body' => $body,
                'status' => $this->messageStatus($providerResponse),
                'payload' => ['provider' => 'telnyx', 'response' => $this->safeResponse($providerResponse)],
                'created_by' => $agent->id,
                'sent_by_name' => $agent->name ?? null,
                'customer_number' => $to,
                'sent_at' => now(),
                'whatsapp_timestamp' => now(),
            ]
        );

        $conversation->forceFill(['last_message_at' => now()])->save();
    }

    private function storeWhatsappAudioMessage(
        object $lead,
        object $agent,
        string $messageId,
        string $to,
        string $mediaUrl,
        string $localPath,
        string $mimeType,
        string $filename,
        array $providerResponse
    ): void {
        $conversation =
            $this->conversationResolver
                ->canonicalForPhoneLead(
                    $to,
                    (int) $lead->id
                )
            ?? WhatsappConversation::create([
                'lead_id' => $lead->id,

                'customer_id' =>
                    $lead->customer_id ?? null,

                'assigned_to' =>
                    $lead->assigned_agent_id
                    ?? $agent->id,

                'customer_name' =>
                    $lead->name ?? $to,

                'name_source' => 'crm_lead',
                'phone' => $to,
                'status' => 'Open',
                'priority' => 'Normal',
                'labels' => [],
                'unread_count' => 0,
                'last_message_at' => now(),
            ]);

        WhatsappMessage::firstOrCreate(
            [
                'whatsapp_message_id' =>
                    $messageId,
            ],
            [
                'conversation_id' =>
                    $conversation->id,

                'direction' => 'outbound',

                // TELNYX_AUDIO_OUTER_TYPE_V1
                // Keep the Telnyx channel outer type as WhatsApp.
                // The CRM renderer detects audio using mime_type,
                // filename and media_url.
                'message_type' => 'whatsapp',
                'body' => '[Voice message]',

                'status' =>
                    $this->messageStatus(
                        $providerResponse
                    ),

                'payload' => [
                    'provider' => 'telnyx',
                    'message_type' => 'audio',

                    'response' =>
                        $this->safeResponse(
                            $providerResponse
                        ),
                ],

                'created_by' => $agent->id,

                'sent_by_name' =>
                    $agent->name ?? null,

                'customer_number' => $to,
                'media_url' => $mediaUrl,
                'media_id' => null,
                'filename' => $filename,
                'mime_type' => $mimeType,
                'caption' => null,
                'local_path' => $localPath,
                'sent_at' => now(),
                'whatsapp_timestamp' => now(),
            ]
        );

        $conversation->forceFill([
            'last_message_at' => now(),
        ])->save();
    }

    private function messagingWebhookUrl(): string
    {
        return trim((string) config('telnyx.messaging_webhook_url'))
            ?: url('/webhooks/telnyx/messaging');
    }

    private function messageStatus(array $message): string
    {
        return (string) (data_get($message, 'to.0.status') ?: ($message['status'] ?? 'queued'));
    }

    private function fromNumber(array $message): ?string
    {
        $from = $message['from'] ?? null;
        return is_array($from) ? ($from['phone_number'] ?? null) : (is_string($from) ? $from : null);
    }

    private function toNumber(array $message): ?string
    {
        $to = $message['to'] ?? null;
        if (is_array($to) && array_is_list($to)) return $to[0]['phone_number'] ?? null;
        if (is_array($to)) return $to['phone_number'] ?? null;
        return is_string($to) ? $to : null;
    }

    private function safeResponse(array $message): array
    {
        return collect($message)->only([
            'id', 'record_type', 'direction', 'type', 'from', 'to', 'messaging_profile_id', 'errors',
        ])->all();
    }

    private function e164(string $phone, string $label): string
    {
        $digits = preg_replace('/\D+/', '', trim($phone)) ?: '';
        if (str_starts_with($digits, '00')) $digits = substr($digits, 2);
        if ($digits === '' || str_starts_with($digits, '0')) {
            throw new RuntimeException($label.' must be in E.164 format.');
        }
        $normalized = '+'.$digits;
        if (! preg_match('/^\+[1-9]\d{7,14}$/', $normalized)) {
            throw new RuntimeException($label.' must be in E.164 format.');
        }

        return $normalized;
    }

    private function whatsappFromNumber(): string
    {
        $configured = trim((string) (
            config('services.telnyx.phone_number')
            ?: env('TELNYX_PHONE_NUMBER')
        ));

        $digits = preg_replace('/\D+/', '', $configured) ?: '';

        if ($digits === '') {
            throw new \RuntimeException(
                'TELNYX_PHONE_NUMBER is missing or invalid.'
            );
        }

        $number = '+'.$digits;

        if ($number !== '+442046206160') {
            throw new \RuntimeException(
                'Unexpected Telnyx WhatsApp sender number: '.$number
            );
        }

        return $number;
    }


}
