<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Throwable;

class WhatsappCloudApi
{
    public function isConfigured(): bool
    {
        if ($this->isTelnyx()) {
            return (bool) config(
                'services.telnyx.whatsapp_enabled',
                false
            )
                && filled(config('services.telnyx.api_key'))
                && filled(config('services.telnyx.phone_number'))
                && filled(
                    config(
                        'services.telnyx.messaging_profile_id'
                    )
                );
        }

        return filled(
            config('services.whatsapp.phone_number_id')
        ) && filled(
            config('services.whatsapp.access_token')
        );
    }

    public function canSend(): bool
    {
        return (bool) config(
            'services.whatsapp.send_enabled',
            false
        ) && $this->isConfigured();
    }

    public function sendText(
        string $to,
        string $message
    ): array {
        if ($this->isTelnyx()) {
            return $this->sendTelnyx([
                'type' => 'text',
                'text' => [
                    'body' => $message,
                    'preview_url' => false,
                ],
            ], $to);
        }

        if (! $this->isConfigured()) {
            return [
                'provider' => 'meta_direct',
                'prepared' => true,
                'sent' => false,
                'reason' =>
                    'WhatsApp Cloud API credentials are not configured.',
            ];
        }

        if (! $this->canSend()) {
            return [
                'provider' => 'meta_direct',
                'prepared' => true,
                'sent' => false,
                'reason' =>
                    'WhatsApp sending is disabled.',
            ];
        }

        try {
            $graphVersion = trim(
                (string) config(
                    'services.whatsapp.graph_version',
                    'v22.0'
                ),
                '/'
            );

            $response = Http::withToken(
                (string) config(
                    'services.whatsapp.access_token'
                )
            )
                ->acceptJson()
                ->timeout(30)
                ->post(
                    'https://graph.facebook.com/'
                    .$graphVersion.'/'
                    .config(
                        'services.whatsapp.phone_number_id'
                    ).'/messages',
                    [
                        'messaging_product' => 'whatsapp',
                        'recipient_type' => 'individual',
                        'to' => preg_replace(
                            '/\D+/',
                            '',
                            $to
                        ),
                        'type' => 'text',
                        'text' => [
                            'preview_url' => false,
                            'body' => $message,
                        ],
                    ]
                );

            return [
                'provider' => 'meta_direct',
                'prepared' => true,
                'sent' => $response->successful(),
                'status' => $response->status(),
                'response' => $response->json(),
                'to' => $to,
                'message' => $message,
            ];
        } catch (Throwable $exception) {
            return [
                'provider' => 'meta_direct',
                'prepared' => false,
                'sent' => false,
                'reason' => $exception->getMessage(),
                'exception' => $exception->getMessage(),
            ];
        }
    }

    public function sendTemplate(
        string $to,
        string $templateName,
        string $language,
        ?string $bodyParameter = null
    ): array {
        if ($this->isTelnyx()) {
            $components = [];

            if (filled($bodyParameter)) {
                $components[] = [
                    'type' => 'body',
                    'parameters' => [
                        [
                            'type' => 'text',
                            'text' => $bodyParameter,
                        ],
                    ],
                ];
            }

            return $this->sendTelnyx([
                'type' => 'template',
                'template' => [
                    'name' => $templateName,
                    'language' => [
                        'policy' => 'deterministic',
                        'code' => $language,
                    ],
                    'components' => $components,
                ],
            ], $to);
        }

        if (! $this->canSend()) {
            return [
                'provider' => 'meta_direct',
                'sent' => false,
                'reason' =>
                    'WhatsApp template sending is unavailable.',
            ];
        }

        try {
            $response = Http::withToken(
                (string) config(
                    'services.whatsapp.access_token'
                )
            )
                ->acceptJson()
                ->timeout(30)
                ->post(
                    $this->graphUrl(
                        '/'
                        .config(
                            'services.whatsapp.phone_number_id'
                        )
                        .'/messages'
                    ),
                    [
                        'messaging_product' => 'whatsapp',
                        'recipient_type' => 'individual',
                        'to' => preg_replace(
                            '/\D+/',
                            '',
                            $to
                        ),
                        'type' => 'template',
                        'template' => [
                            'name' => $templateName,
                            'language' => [
                                'code' => $language,
                            ],
                            'components' => [
                                [
                                    'type' => 'body',
                                    'parameters' => [
                                        [
                                            'type' => 'text',
                                            'text' =>
                                                $bodyParameter
                                                ?: 'there',
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ]
                );

            return [
                'provider' => 'meta_direct',
                'sent' => $response->successful(),
                'status' => $response->status(),
                'response' => $response->json(),
                'to' => $to,
            ];
        } catch (Throwable $exception) {
            return [
                'provider' => 'meta_direct',
                'sent' => false,
                'reason' => $exception->getMessage(),
                'exception' => $exception->getMessage(),
            ];
        }
    }

    public function uploadMedia(
        UploadedFile $file
    ): array {
        if (! $this->canSend()) {
            return [
                'uploaded' => false,
                'reason' =>
                    'WhatsApp media sending is unavailable.',
            ];
        }

        if ($this->isTelnyx()) {
            try {
                $localPath = $file->store(
                    'whatsapp-media/outbound/'
                    .now()->format('Y/m'),
                    'public'
                );

                $relativeUrl = Storage::disk('public')
                    ->url($localPath);

                $absoluteUrl = str_starts_with(
                    $relativeUrl,
                    'http'
                )
                    ? $relativeUrl
                    : rtrim(
                        (string) config('app.url'),
                        '/'
                    ).'/'.ltrim($relativeUrl, '/');

                return [
                    'provider' => 'telnyx',
                    'uploaded' => true,
                    'media_id' => $absoluteUrl,
                    'media_url' => $absoluteUrl,
                    'local_path' => $localPath,
                ];
            } catch (Throwable $exception) {
                return [
                    'provider' => 'telnyx',
                    'uploaded' => false,
                    'reason' => $exception->getMessage(),
                ];
            }
        }

        try {
            $response = Http::withToken(
                (string) config(
                    'services.whatsapp.access_token'
                )
            )
                ->attach(
                    'file',
                    fopen($file->getRealPath(), 'r'),
                    $file->getClientOriginalName(),
                    [
                        'Content-Type' =>
                            $file->getMimeType()
                            ?: 'application/octet-stream',
                    ]
                )
                ->timeout(45)
                ->post(
                    $this->graphUrl(
                        '/'
                        .config(
                            'services.whatsapp.phone_number_id'
                        )
                        .'/media'
                    ),
                    [
                        'messaging_product' => 'whatsapp',
                    ]
                );

            return [
                'provider' => 'meta_direct',
                'uploaded' =>
                    $response->successful()
                    && filled($response->json('id')),
                'status' => $response->status(),
                'response' => $response->json(),
                'media_id' => $response->json('id'),
            ];
        } catch (Throwable $exception) {
            return [
                'provider' => 'meta_direct',
                'uploaded' => false,
                'reason' => $exception->getMessage(),
            ];
        }
    }

    public function sendMedia(
        string $to,
        string $type,
        string $mediaId,
        ?string $caption = null,
        ?string $filename = null
    ): array {
        if ($this->isTelnyx()) {
            $media = ['link' => $mediaId];

            if (
                filled($caption)
                && ! in_array(
                    $type,
                    ['audio', 'sticker'],
                    true
                )
            ) {
                $media['caption'] = $caption;
            }

            if ($type === 'document' && filled($filename)) {
                $media['filename'] = $filename;
            }

            return $this->sendTelnyx([
                'type' => $type,
                $type => $media,
            ], $to);
        }

        if (! $this->canSend()) {
            return [
                'provider' => 'meta_direct',
                'sent' => false,
                'reason' =>
                    'WhatsApp media sending is unavailable.',
            ];
        }

        try {
            $media = ['id' => $mediaId];

            if (
                filled($caption)
                && $type !== 'audio'
            ) {
                $media['caption'] = $caption;
            }

            if ($type === 'document' && filled($filename)) {
                $media['filename'] = $filename;
            }

            $response = Http::withToken(
                (string) config(
                    'services.whatsapp.access_token'
                )
            )
                ->acceptJson()
                ->timeout(30)
                ->post(
                    $this->graphUrl(
                        '/'
                        .config(
                            'services.whatsapp.phone_number_id'
                        )
                        .'/messages'
                    ),
                    [
                        'messaging_product' => 'whatsapp',
                        'recipient_type' => 'individual',
                        'to' => preg_replace(
                            '/\D+/',
                            '',
                            $to
                        ),
                        'type' => $type,
                        $type => $media,
                    ]
                );

            return [
                'provider' => 'meta_direct',
                'sent' => $response->successful(),
                'status' => $response->status(),
                'response' => $response->json(),
                'to' => $to,
                'media_id' => $mediaId,
                'type' => $type,
            ];
        } catch (Throwable $exception) {
            return [
                'provider' => 'meta_direct',
                'sent' => false,
                'reason' => $exception->getMessage(),
                'exception' => $exception->getMessage(),
            ];
        }
    }

    private function sendTelnyx(
        array $whatsappMessage,
        string $to
    ): array {
        if (! $this->isConfigured()) {
            return [
                'provider' => 'telnyx',
                'prepared' => false,
                'sent' => false,
                'reason' =>
                    'Telnyx WhatsApp configuration is incomplete.',
            ];
        }

        if (! $this->canSend()) {
            return [
                'provider' => 'telnyx',
                'prepared' => true,
                'sent' => false,
                'reason' =>
                    'WhatsApp sending is disabled.',
            ];
        }

        $payload = [
            'from' => $this->e164(
                (string) config(
                    'services.telnyx.phone_number'
                )
            ),
            'to' => $this->e164($to),
            'messaging_profile_id' => (string) config(
                'services.telnyx.messaging_profile_id'
            ),
            'whatsapp_message' => $whatsappMessage,
        ];

        $webhookUrl = trim(
            (string) config(
                'services.telnyx.messaging_webhook_url'
            )
        );

        if ($webhookUrl !== '') {
            $payload['webhook_url'] = $webhookUrl;
        }

        try {
            $baseUrl = rtrim(
                (string) config(
                    'services.telnyx.api_base_url',
                    'https://api.telnyx.com/v2'
                ),
                '/'
            );

            $response = Http::withToken(
                (string) config(
                    'services.telnyx.api_key'
                )
            )
                ->acceptJson()
                ->timeout(45)
                ->post(
                    $baseUrl.'/messages/whatsapp',
                    $payload
                );

            $messageId = $response->json('data.id');

            return [
                'provider' => 'telnyx',
                'prepared' => true,
                'sent' =>
                    $response->successful()
                    && filled($messageId),
                'status' => $response->status(),
                'response' => $response->json(),
                'to' => $to,
                'message_id' => $messageId,
            ];
        } catch (Throwable $exception) {
            return [
                'provider' => 'telnyx',
                'prepared' => false,
                'sent' => false,
                'reason' => $exception->getMessage(),
                'exception' => $exception->getMessage(),
            ];
        }
    }

    private function provider(): string
    {
        return strtolower(
            trim(
                (string) config(
                    'services.whatsapp.provider',
                    'meta_direct'
                )
            )
        );
    }

    private function isTelnyx(): bool
    {
        return $this->provider() === 'telnyx';
    }

    private function e164(string $phone): string
    {
        $digits = preg_replace(
            '/\D+/',
            '',
            $phone
        ) ?: '';

        return $digits === '' ? '' : '+'.$digits;
    }

    private function graphUrl(string $path): string
    {
        $version = trim(
            (string) config(
                'services.whatsapp.graph_version',
                'v22.0'
            ),
            '/'
        );

        return 'https://graph.facebook.com/'
            .$version.$path;
    }
}
