<?php

namespace App\Services;

use App\Models\WhatsappConversation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class WhatsappContactNameSyncer
{
    public function __construct(private WhatsappCustomerMatcher $matcher) {}

    public function syncConversation(WhatsappConversation $conversation, mixed $payload, string $source = 'whatsapp_profile'): bool
    {
        $name = $this->bestName($payload);

        if (! $name) {
            return false;
        }

        $updated = false;
        $phone = $conversation->phone;
        $updates = [];

        if ($this->shouldUseIncomingName($conversation->customer_name, $phone, $name, $conversation->name_source ?? null)) {
            $updates['customer_name'] = $name;
            $updates['name_source'] = $source;
            $updates['name_synced_at'] = now();
        }

        if ($updates !== []) {
            $conversation->update($updates);
            $updated = true;
        }

        if ($conversation->lead_id) {
            $updated = $this->syncTableName('crm_leads', (int) $conversation->lead_id, $name, $phone, $source) || $updated;
        }

        if ($conversation->customer_id) {
            $updated = $this->syncTableName('crm_customers', (int) $conversation->customer_id, $name, $phone, $source) || $updated;
        }

        return $updated;
    }

    public function syncByPhone(string $phone, mixed $payload, string $source = 'whatsapp_profile'): int
    {
        $normalized = $this->matcher->normalize($phone);
        $digits = $this->digits($normalized);

        if ($digits === '') {
            return 0;
        }

        $updates = 0;
        $conversations = WhatsappConversation::query()
            ->where('phone', $normalized)
            ->orWhere('phone', ltrim($normalized, '+'))
            ->orWhere('phone', 'like', '%'.substr($digits, -8).'%')
            ->get();

        foreach ($conversations as $conversation) {
            if ($this->syncConversation($conversation, $payload, $source)) {
                $updates++;
            }
        }

        return $updates;
    }

    public function bestName(mixed $payload): ?string
    {
        if (is_string($payload)) {
            return $this->usableName($payload);
        }

        if (! is_array($payload)) {
            return null;
        }

        $direct = [
            data_get($payload, 'contacts.0.profile.name'),
            data_get($payload, 'profile.name'),
            data_get($payload, 'contact.profile.name'),
            data_get($payload, 'customer.profile.name'),
            $payload['wa_name'] ?? null,
            $payload['push_name'] ?? null,
            $payload['display_name'] ?? null,
            $payload['contact_name'] ?? null,
            $payload['name'] ?? null,
        ];

        foreach ($direct as $candidate) {
            $name = $this->usableName($candidate);
            if ($name) {
                return $name;
            }
        }

        foreach ($this->recursiveNameCandidates($payload) as $candidate) {
            $name = $this->usableName($candidate);
            if ($name) {
                return $name;
            }
        }

        return null;
    }

    public function shouldUseIncomingName(?string $existingName, ?string $phone, ?string $incomingName, ?string $source = null): bool
    {
        $incoming = $this->usableName($incomingName);

        if (! $incoming || strtolower(trim((string) $source)) === 'manual') {
            return false;
        }

        return $this->isWeakName($existingName, $phone);
    }

    private function syncTableName(string $table, int $id, string $name, ?string $phone, string $source): bool
    {
        if (! Schema::hasTable($table)) {
            return false;
        }

        $row = DB::table($table)->where('id', $id)->first(['id', 'name', 'phone', 'name_source']);
        if (! $row || ! $this->shouldUseIncomingName($row->name ?? null, $phone ?: ($row->phone ?? null), $name, $row->name_source ?? null)) {
            return false;
        }

        DB::table($table)->where('id', $id)->update([
            'name' => $name,
            'name_source' => $source,
            'name_synced_at' => now(),
            'updated_at' => now(),
        ]);

        return true;
    }

    private function recursiveNameCandidates(array $payload): array
    {
        $names = [];
        $keys = ['wa_name', 'push_name', 'display_name', 'contact_name'];

        $walk = function (array $node) use (&$walk, &$names, $keys): void {
            foreach ($node as $key => $value) {
                if (is_array($value)) {
                    if ($key === 'profile' && isset($value['name'])) {
                        $names[] = $value['name'];
                    }
                    $walk($value);
                    continue;
                }

                if (in_array((string) $key, $keys, true)) {
                    $names[] = $value;
                }
            }
        };

        $walk($payload);

        return $names;
    }

    private function usableName(mixed $value): ?string
    {
        $name = trim(preg_replace('/\s+/', ' ', (string) $value) ?? '');

        if ($name === '' || $this->isGeneric($name) || $this->digits($name) !== '') {
            return null;
        }

        return mb_substr($name, 0, 120);
    }

    private function isWeakName(?string $value, ?string $phone): bool
    {
        $name = trim((string) $value);

        if ($name === '' || $this->isGeneric($name)) {
            return true;
        }

        $nameDigits = $this->digits($name);
        $phoneDigits = $this->digits((string) $phone);

        return $nameDigits !== '' && $phoneDigits !== '' && (
            $nameDigits === $phoneDigits
            || str_ends_with($nameDigits, substr($phoneDigits, -8))
            || str_ends_with($phoneDigits, substr($nameDigits, -8))
        );
    }

    private function isGeneric(string $value): bool
    {
        return in_array(strtolower(trim($value)), [
            'customer',
            'unknown customer',
            'whatsapp customer',
            'new customer',
            'lead',
            'unknown',
            'n/a',
        ], true);
    }

    private function digits(string $value): string
    {
        return preg_replace('/\D+/', '', $value) ?? '';
    }
}
