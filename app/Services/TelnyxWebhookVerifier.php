<?php

namespace App\Services;

use Illuminate\Http\Request;
use RuntimeException;

class TelnyxWebhookVerifier
{
    public function verify(Request $request): void
    {
        $signature = trim((string) $request->header('telnyx-signature-ed25519'));
        $timestamp = trim((string) $request->header('telnyx-timestamp'));
        $publicKey = trim((string) config('telnyx.public_key'));

        if ($publicKey === '') {
            if (app()->environment('production')) {
                throw new RuntimeException('Telnyx public key is not configured.');
            }
            return;
        }

        if ($signature === '' || $timestamp === '') {
            throw new RuntimeException('Missing Telnyx webhook signature headers.');
        }
        if (! ctype_digit($timestamp)) {
            throw new RuntimeException('Invalid Telnyx webhook timestamp.');
        }

        $tolerance = max(30, (int) config('telnyx.webhook_tolerance_seconds', 300));
        if (abs(now()->timestamp - (int) $timestamp) > $tolerance) {
            throw new RuntimeException('Expired Telnyx webhook timestamp.');
        }
        if (! function_exists('sodium_crypto_sign_verify_detached')) {
            throw new RuntimeException('Ed25519 verification is unavailable on this server.');
        }

        $decodedSignature = base64_decode($signature, true);
        $decodedKey = $this->decodePublicKey($publicKey);
        if ($decodedSignature === false || strlen($decodedSignature) !== SODIUM_CRYPTO_SIGN_BYTES) {
            throw new RuntimeException('Invalid Telnyx webhook signature encoding.');
        }
        if (strlen($decodedKey) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            throw new RuntimeException('Invalid Telnyx public key encoding.');
        }

        $signedPayload = $timestamp.'|'.$request->getContent();
        if (! sodium_crypto_sign_verify_detached($decodedSignature, $signedPayload, $decodedKey)) {
            throw new RuntimeException('Invalid Telnyx webhook signature.');
        }
    }

    private function decodePublicKey(string $publicKey): string
    {
        $publicKey = preg_replace('/\s+/', '', $publicKey) ?: '';
        $decoded = base64_decode($publicKey, true);
        if ($decoded !== false && strlen($decoded) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            return $decoded;
        }
        if (ctype_xdigit($publicKey) && strlen($publicKey) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES * 2) {
            return hex2bin($publicKey) ?: '';
        }

        return $publicKey;
    }
}
