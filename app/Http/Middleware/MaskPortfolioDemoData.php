<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MaskPortfolioDemoData
{
    private array $nameKeys = ['name', 'customer_name', 'full_name', 'passenger_name', 'recipient_name', 'lead_name', 'effective_customer_name', 'raw_customer_name'];
    private array $emailKeys = ['email', 'customer_email', 'recipient_email', 'lead_email'];
    private array $phoneKeys = ['phone', 'customer_phone', 'phone_no', 'mobile', 'whatsapp', 'normalized_phone', 'customer_number'];
    private array $messageKeys = ['body', 'message', 'latest_message', 'first_message', 'last_message_preview', 'matching_message_preview', 'notes', 'agent_note', 'finance_note', 'description'];
    private array $bookingKeys = ['pnr', 'supplier_reference', 'airline_confirmation', 'passport_number', 'address', 'customer_address', 'postal_code'];

    public function handle(Request $request, Closure $next)
    {
        $response = $next($request);

        if (! config('portfolio.demo_mode') || ! $response instanceof JsonResponse) {
            return $response;
        }

        $data = $response->getData(true);
        $response->setData($this->mask($data));

        return $response;
    }

    private function mask(mixed $value, ?string $key = null, int $depth = 0): mixed
    {
        if ($depth > 20) {
            return $value;
        }

        if (is_array($value)) {
            $masked = [];
            foreach ($value as $itemKey => $itemValue) {
                $masked[$itemKey] = $this->mask($itemValue, is_string($itemKey) ? $itemKey : $key, $depth + 1);
            }
            return $masked;
        }

        if (! is_string($key) || $value === null || is_bool($value) || is_int($value) || is_float($value)) {
            return $value;
        }

        $normalized = strtolower($key);
        $text = (string) $value;

        if ($this->matches($normalized, $this->emailKeys)) {
            return 'demo.customer@example.com';
        }

        if ($this->matches($normalized, $this->phoneKeys)) {
            return '+44 7700 900123';
        }

        if ($this->matches($normalized, $this->nameKeys)) {
            return $this->demoName($text);
        }

        if ($this->matches($normalized, $this->bookingKeys)) {
            return 'DEMO-'.substr(hash('crc32b', $text ?: $normalized), 0, 6);
        }

        if ($this->matches($normalized, $this->messageKeys)) {
            return $this->demoMessage($text);
        }

        if (str_contains($normalized, 'card_number') || str_contains($normalized, 'cvc') || str_contains($normalized, 'cvv')) {
            return null;
        }

        return $value;
    }

    private function matches(string $key, array $needles): bool
    {
        foreach ($needles as $needle) {
            if ($key === $needle || str_contains($key, $needle)) {
                return true;
            }
        }
        return false;
    }

    private function demoName(string $seed): string
    {
        $names = ['Aisha Khan', 'Daniel Carter', 'Maya Williams', 'Omar Ahmed', 'Sofia Malik', 'James Wilson'];
        return $names[abs(crc32($seed ?: 'demo')) % count($names)];
    }

    private function demoMessage(string $seed): string
    {
        $messages = [
            'Customer is asking for flight options and flexible travel dates.',
            'Interested in a family trip and waiting for package details.',
            'Requested fare confirmation and payment instructions.',
            'Needs visa guidance and document checklist.',
        ];
        return $messages[abs(crc32($seed ?: 'message')) % count($messages)];
    }
}
