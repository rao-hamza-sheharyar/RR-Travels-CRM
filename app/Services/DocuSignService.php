<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class DocuSignService
{
    public function enabled(): bool
    {
        return (bool) config('services.docusign.enabled');
    }

    public function configured(): bool
    {
        return $this->enabled()
            && filled(config('services.docusign.base_url'))
            && filled(config('services.docusign.account_id'))
            && filled(config('services.docusign.integration_key'))
            && filled(config('services.docusign.user_id'))
            && filled($this->privateKey());
    }

    public function configurationStatus(): array
    {
        return [
            'enabled' => $this->enabled(),
            'configured' => $this->configured(),
            'base_url' => config('services.docusign.base_url'),
            'account_id_present' => filled(config('services.docusign.account_id')),
            'integration_key_present' => filled(config('services.docusign.integration_key')),
            'user_id_present' => filled(config('services.docusign.user_id')),
            'private_key_present' => filled($this->privateKey()),
        ];
    }

    public function createAndSendEnvelope(string $pdfPath, array $recipient, string $documentName): array
    {
        $this->ensureConfigured();
        abort_unless(Storage::disk('local')->exists($pdfPath), 404, 'Source PDF is not available.');

        $response = Http::withToken($this->accessToken())
            ->acceptJson()
            ->post($this->endpoint('/envelopes'), [
                'emailSubject' => 'Please sign your RR Travels document',
                'status' => 'sent',
                'documents' => [[
                    'documentBase64' => base64_encode(Storage::disk('local')->get($pdfPath)),
                    'name' => $documentName,
                    'fileExtension' => 'pdf',
                    'documentId' => '1',
                ]],
                'recipients' => [
                    'signers' => [[
                        'email' => $recipient['email'],
                        'name' => $recipient['name'],
                        'recipientId' => '1',
                        'routingOrder' => '1',
                        'tabs' => $this->tabs(),
                    ]],
                ],
            ]);

        if (! $response->successful()) {
            throw new RuntimeException($this->safeError('DocuSign envelope could not be sent.', $response->json()));
        }

        return $response->json();
    }

    public function status(string $envelopeId): array
    {
        $this->ensureConfigured();
        $response = Http::withToken($this->accessToken())->acceptJson()->get($this->endpoint('/envelopes/'.$envelopeId));

        if (! $response->successful()) {
            throw new RuntimeException($this->safeError('DocuSign status could not be fetched.', $response->json()));
        }

        return $response->json();
    }

    public function void(string $envelopeId, string $reason): array
    {
        $this->ensureConfigured();
        $response = Http::withToken($this->accessToken())->acceptJson()->put($this->endpoint('/envelopes/'.$envelopeId), [
            'status' => 'voided',
            'voidedReason' => $reason,
        ]);

        if (! $response->successful()) {
            throw new RuntimeException($this->safeError('DocuSign envelope could not be voided.', $response->json()));
        }

        return $response->json();
    }

    public function downloadCompletedPdf(string $envelopeId, string $targetPath): string
    {
        $this->ensureConfigured();
        $response = Http::withToken($this->accessToken())->get($this->endpoint('/envelopes/'.$envelopeId.'/documents/combined'));

        if (! $response->successful()) {
            throw new RuntimeException('DocuSign signed PDF could not be downloaded.');
        }

        Storage::disk('local')->put($targetPath, $response->body());

        return $targetPath;
    }

    private function accessToken(): string
    {
        $assertion = $this->jwtAssertion();
        $response = Http::asForm()->post(rtrim((string) config('services.docusign.oauth_base_url'), '/').'/oauth/token', [
            'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
            'assertion' => $assertion,
        ]);

        if (! $response->successful() || blank($response->json('access_token'))) {
            throw new RuntimeException($this->safeError('DocuSign authentication failed.', $response->json()));
        }

        return (string) $response->json('access_token');
    }

    private function jwtAssertion(): string
    {
        $header = $this->base64Url(json_encode(['alg' => 'RS256', 'typ' => 'JWT']) ?: '');
        $payload = $this->base64Url(json_encode([
            'iss' => config('services.docusign.integration_key'),
            'sub' => config('services.docusign.user_id'),
            'aud' => parse_url((string) config('services.docusign.oauth_base_url'), PHP_URL_HOST) ?: 'account-d.docusign.com',
            'iat' => time(),
            'exp' => time() + 3600,
            'scope' => 'signature impersonation',
        ]) ?: '');
        $data = $header.'.'.$payload;
        $signature = '';

        if (! openssl_sign($data, $signature, $this->privateKey(), OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException('DocuSign private key could not sign the JWT assertion.');
        }

        return $data.'.'.$this->base64Url($signature);
    }

    private function endpoint(string $path): string
    {
        return rtrim((string) config('services.docusign.base_url'), '/').'/v2.1/accounts/'.config('services.docusign.account_id').$path;
    }

    private function privateKey(): ?string
    {
        $inline = config('services.docusign.private_key');
        if (filled($inline)) {
            return str_replace('\n', "\n", (string) $inline);
        }

        $path = config('services.docusign.private_key_path');
        if (filled($path) && is_file((string) $path)) {
            return (string) file_get_contents((string) $path);
        }

        return null;
    }

    private function ensureConfigured(): void
    {
        if (! $this->enabled()) {
            throw new RuntimeException('DocuSign is disabled. Ask Super Admin to enable it in environment settings.');
        }

        if (! $this->configured()) {
            throw new RuntimeException('DocuSign credentials are incomplete. Check .env settings without exposing secrets.');
        }
    }

    private function tabs(): array
    {
        return [
            'fullNameTabs' => [['documentId' => '1', 'pageNumber' => '1', 'xPosition' => '150', 'yPosition' => '650']],
            'signHereTabs' => [['documentId' => '1', 'pageNumber' => '1', 'xPosition' => '150', 'yPosition' => '700']],
            'dateSignedTabs' => [['documentId' => '1', 'pageNumber' => '1', 'xPosition' => '150', 'yPosition' => '750']],
            'initialHereTabs' => [['documentId' => '1', 'pageNumber' => '1', 'xPosition' => '150', 'yPosition' => '790']],
        ];
    }

    private function base64Url(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private function safeError(string $message, mixed $payload): string
    {
        $detail = data_get($payload, 'message') ?: data_get($payload, 'error') ?: data_get($payload, 'error_description');

        return $detail ? $message.' '.$detail : $message;
    }
}
