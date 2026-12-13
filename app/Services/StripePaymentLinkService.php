<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use RuntimeException;

class StripePaymentLinkService
{
    // PAYMENT_LINK_7_DAY_VALIDITY_V1
    public function createCheckoutSession(object $request): array
    {
        $secret = $this->secret();
        $currency = strtolower((string) ($request->currency ?: config('services.stripe.currency', 'gbp')));
        $amount = (int) round(((float) $request->amount) * 100);

        if ($amount < 1) {
            throw new RuntimeException('Payment link amount must be greater than zero.');
        }

        $requestNo = (string) ($request->request_no ?: 'payment request');
        $description = trim((string) ($request->description ?: $request->agent_note ?: "RR Travels payment {$requestNo}"));
        $metadata = [
            'payment_link_request_id' => (string) $request->id,
            'booking_id' => (string) ($request->booking_id ?? ''),
            'agent_id' => (string) ($request->agent_id ?? ''),
            'customer_name' => (string) ($request->customer_name ?? ''),
            'request_no' => $requestNo,
        ];

        $payload = [
            'line_items' => [[
                'quantity' => 1,
                'price_data' => [
                    'currency' => $currency,
                    'unit_amount' => $amount,
                    'product_data' => [
                        'name' => "RR Travels {$requestNo}",
                        'description' => mb_substr($description, 0, 500),
                        // STRIPE_HOSTED_RR_BRANDING_V1_1
                        'images' => [
                            url('/images/rr-travels-logo.jpeg'),
                        ],
                    ],
                ],
            ]],
            'restrictions' => [
                'completed_sessions' => [
                    'limit' => 1,
                ],
            ],
            'after_completion' => [
                'type' => 'hosted_confirmation',
                'hosted_confirmation' => [
                    'custom_message' => 'Payment received successfully. Thank you for choosing RR Travels. For assistance, please contact us on +44 20 7078 8885.',
                ],
            ],
            'inactive_message' => 'This secure payment link is no longer active. Please contact RR Travels on +44 20 7078 8885.',
            'metadata' => $metadata,
            'payment_intent_data' => [
                'metadata' => $metadata,
            ],
        ];

        $link = $this->stripePost('https://api.stripe.com/v1/payment_links', $payload, $secret);
        $url = trim((string) ($link['url'] ?? ''));

        if ($url === '' || ! str_starts_with($url, 'https://buy.stripe.com/')) {
            throw new RuntimeException('Stripe did not return a valid short Payment Link URL.');
        }

        $separator = str_contains($url, '?') ? '&' : '?';
        $link['url'] = $url.$separator.http_build_query([
            'client_reference_id' => (string) $request->id,
        ]);
        $link['payment_status'] = 'unpaid';
        $link['expiry_hours'] = 168;

        return $link;
    }

    public function deactivatePaymentLink(?string $paymentLinkId): ?array
    {
        if (blank($paymentLinkId)) {
            return null;
        }

        return $this->stripePost(
            'https://api.stripe.com/v1/payment_links/'.rawurlencode((string) $paymentLinkId),
            ['active' => 'false'],
            $this->secret()
        );
    }

    public function expireCheckoutSession(?string $sessionId): ?array
    {
        if (blank($sessionId)) {
            return null;
        }

        if (str_starts_with((string) $sessionId, 'plink_')) {
            return $this->deactivatePaymentLink($sessionId);
        }

        return $this->stripePost('https://api.stripe.com/v1/checkout/sessions/'.rawurlencode((string) $sessionId).'/expire', [], $this->secret());
    }

    public function paymentIntentDetails(?string $paymentIntentId): array
    {
        if (blank($paymentIntentId)) {
            return [];
        }

        $secret = $this->secret();
        $intent = $this->stripeGet('https://api.stripe.com/v1/payment_intents/'.rawurlencode((string) $paymentIntentId), $secret);
        $chargeId = (string) ($intent['latest_charge'] ?? '');
        $charge = $chargeId !== '' ? $this->stripeGet('https://api.stripe.com/v1/charges/'.rawurlencode($chargeId), $secret) : [];
        $balanceId = (string) ($charge['balance_transaction'] ?? '');
        $balance = $balanceId !== '' ? $this->stripeGet('https://api.stripe.com/v1/balance_transactions/'.rawurlencode($balanceId), $secret) : [];

        return [
            'intent' => $intent,
            'charge' => $charge,
            'balance_transaction' => $balance,
            'charge_id' => $chargeId ?: null,
            'balance_transaction_id' => $balanceId ?: null,
            'gross_amount' => isset($balance['amount']) ? round(((float) $balance['amount']) / 100, 2) : null,
            'stripe_fee' => isset($balance['fee']) ? round(((float) $balance['fee']) / 100, 2) : null,
            'net_amount' => isset($balance['net']) ? round(((float) $balance['net']) / 100, 2) : null,
        ];
    }

    public function verifyWebhookSignature(string $payload, ?string $signatureHeader): bool
    {
        $secret = (string) config('services.stripe.webhook_secret');

        if ($secret === '' || blank($signatureHeader)) {
            return false;
        }

        $timestamp = null;
        $signatures = [];

        foreach (explode(',', (string) $signatureHeader) as $part) {
            [$key, $value] = array_pad(explode('=', trim($part), 2), 2, null);

            if ($key === 't') {
                $timestamp = $value;
            }

            if ($key === 'v1' && filled($value)) {
                $signatures[] = $value;
            }
        }

        if (! $timestamp || $signatures === []) {
            return false;
        }

        $expected = hash_hmac('sha256', $timestamp.'.'.$payload, $secret);

        foreach ($signatures as $signature) {
            if (hash_equals($expected, $signature)) {
                return true;
            }
        }

        return false;
    }

    private function secret(): string
    {
        $secret = (string) config('services.stripe.secret_key');

        if ($secret === '') {
            throw new RuntimeException('Stripe is not configured. Add STRIPE_SECRET_KEY in .env.');
        }

        return $secret;
    }

    private function stripePost(string $url, array $payload, string $secret): array
    {
        $response = Http::asForm()->withToken($secret)->timeout(20)->post($url, $payload);

        if (! $response->successful()) {
            throw new RuntimeException($response->json('error.message') ?: 'Stripe API request failed.');
        }

        return $response->json();
    }

    private function stripeGet(string $url, string $secret): array
    {
        $response = Http::withToken($secret)->timeout(20)->get($url);

        if (! $response->successful()) {
            throw new RuntimeException($response->json('error.message') ?: 'Stripe API request failed.');
        }

        return $response->json();
    }
}
