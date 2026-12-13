<?php

namespace App\Services;

use App\Models\WhatsappConversation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class CrmContactBookService
{
    public function __construct(
        private WhatsappCustomerMatcher $matcher,
        private WhatsappContactNameSyncer $nameSyncer,
    ) {}

    public function normalizePhone(?string $phone): string
    {
        return preg_replace('/\D+/', '', $this->matcher->normalize((string) $phone)) ?: '';
    }

    public function findByPhone(?string $phone): ?object
    {
        if (! Schema::hasTable('crm_contact_book')) {
            return null;
        }

        $normalized = $this->normalizePhone($phone);
        if ($normalized === '') {
            return null;
        }

        return DB::table('crm_contact_book')
            ->where('normalized_phone', $normalized)
            ->orWhere('normalized_phone', ltrim($normalized, '+'))
            ->orWhereRaw("REPLACE(REPLACE(REPLACE(REPLACE(phone, '+', ''), ' ', ''), '-', ''), '(', '') like ?", ['%'.substr($normalized, -8)])
            ->latest('id')
            ->first();
    }

    public function findByName(?string $name): ?object
    {
        if (! Schema::hasTable('crm_contact_book')) {
            return null;
        }

        $name = trim(preg_replace('/\s+/', ' ', (string) $name) ?? '');
        if ($name === '') {
            return null;
        }

        return DB::table('crm_contact_book')
            ->whereRaw('LOWER(name) = ?', [strtolower($name)])
            ->orWhereRaw('LOWER(name) like ?', ['%'.strtolower($name).'%'])
            ->orderByRaw('CASE WHEN LOWER(name) = ? THEN 0 ELSE 1 END', [strtolower($name)])
            ->latest('id')
            ->first();
    }

    public function applyToConversation(WhatsappConversation $conversation, ?string $phone = null): bool
    {
        $contact = $this->findByPhone($phone ?: $conversation->phone);
        if (! $contact || ! filled($contact->name ?? null)) {
            return false;
        }

        if (! $this->nameSyncer->shouldUseIncomingName($conversation->customer_name, $conversation->phone, $contact->name, $conversation->name_source ?? null)) {
            return false;
        }

        $updates = [
            'customer_name' => $contact->name,
            'updated_at' => now(),
        ];

        if (Schema::hasColumn('whatsapp_conversations', 'name_source')) {
            $updates['name_source'] = 'contact_book';
        }
        if (Schema::hasColumn('whatsapp_conversations', 'name_synced_at')) {
            $updates['name_synced_at'] = now();
        }

        DB::table('whatsapp_conversations')->where('id', $conversation->id)->update($updates);
        return true;
    }

    public function upsert(string $name, string $phone, string $source): bool
    {
        if (! Schema::hasTable('crm_contact_book')) {
            return false;
        }

        $normalized = $this->normalizePhone($phone);
        $name = trim(preg_replace('/\s+/', ' ', $name) ?? '');
        $phone = trim($phone);

        if ($normalized === '' || $phone === '' || $name === '') {
            return false;
        }

        DB::table('crm_contact_book')->updateOrInsert(
            ['normalized_phone' => $normalized],
            [
                'name' => mb_substr($name, 0, 120),
                'phone' => mb_substr($phone, 0, 40),
                'source' => mb_substr($source, 0, 40),
                'updated_at' => now(),
                'created_at' => now(),
            ],
        );

        return true;
    }
}
