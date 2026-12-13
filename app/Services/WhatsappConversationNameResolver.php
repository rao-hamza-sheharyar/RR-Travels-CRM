<?php

namespace App\Services;

class WhatsappConversationNameResolver
{
    public function resolve(?object $customer, ?string $profileName, ?string $existingName, ?string $phone): ?string
    {
        $customerName = $this->clean($customer?->name ?? null);
        $webhookName = $this->clean($profileName);
        $currentName = $this->clean($existingName);
        $phoneValue = $this->clean($phone);

        if ($customerName) {
            return $customerName;
        }

        if ($webhookName && $this->shouldUseWebhookName($currentName, $phoneValue)) {
            return $webhookName;
        }

        return $currentName ?: $webhookName ?: $phoneValue;
    }

    public function shouldUseWebhookName(?string $existingName, ?string $phone): bool
    {
        $currentName = $this->clean($existingName);
        $phoneValue = $this->clean($phone);

        if (! $currentName) {
            return true;
        }

        if ($phoneValue && $this->digits($currentName) !== '' && $this->digits($currentName) === $this->digits($phoneValue)) {
            return true;
        }

        return $this->isGeneric($currentName);
    }

    private function isGeneric(string $value): bool
    {
        $normalized = strtolower(trim($value));

        return in_array($normalized, [
            'customer',
            'unknown customer',
            'whatsapp customer',
            'new customer',
        ], true);
    }

    private function clean(?string $value): ?string
    {
        $cleaned = trim((string) $value);

        return $cleaned !== '' ? $cleaned : null;
    }

    private function digits(string $value): string
    {
        return preg_replace('/\D+/', '', $value) ?? '';
    }
}
