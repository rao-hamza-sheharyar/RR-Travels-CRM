<?php

namespace App\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class LeadPhoneDedupeService
{
    public function normalize(?string $phone): string
    {
        $value = strtolower(trim((string) $phone));
        $value = preg_replace('/^p\s*:\s*/', '', $value) ?? $value;

        return preg_replace('/\D+/', '', $value) ?: '';
    }

    public function groups(?string $phone = null): Collection
    {
        $rows = DB::table('crm_leads')
            ->where(function ($query): void {
                $query->whereNull('merged_into_lead_id')->orWhere('merged_into_lead_id', 0);
            })
            ->get();

        if ($phone) {
            $target = $this->normalize($phone);
            $rows = $rows->filter(fn ($lead) => $this->leadPhone($lead) === $target);
        }

        return $rows
            ->groupBy(fn ($lead) => $this->leadPhone($lead) ?: 'lead:'.$lead->id)
            ->filter(fn ($group, $key) => $key !== '' && $group->count() > 1)
            ->values();
    }

    public function reconcile(?string $phone = null, bool $apply = false): array
    {
        $groups = $this->groups($phone);
        $summary = [
            'groups' => $groups->count(),
            'duplicates' => 0,
            'merged' => 0,
            'samples' => [],
        ];

        foreach ($groups as $group) {
            $canonical = $this->canonical($group);
            $duplicates = $group->where('id', '!=', $canonical->id)->values();
            $summary['duplicates'] += $duplicates->count();
            $summary['samples'][] = [
                'phone' => $this->leadPhone($canonical),
                'canonical_id' => (int) $canonical->id,
                'duplicate_ids' => $duplicates->pluck('id')->map(fn ($id) => (int) $id)->all(),
                'sources' => $group->pluck('source')->filter()->unique()->values()->all(),
            ];

            if (! $apply) {
                continue;
            }

            DB::transaction(function () use ($canonical, $duplicates): void {
                $freshCanonical = DB::table('crm_leads')->where('id', $canonical->id)->first();
                foreach ($duplicates as $duplicate) {
                    $this->mergeLead($freshCanonical, $duplicate);
                    $freshCanonical = DB::table('crm_leads')->where('id', $canonical->id)->first();
                }
            });
            $summary['merged'] += $duplicates->count();
        }

        return $summary;
    }

    private function mergeLead(object $canonical, object $duplicate): void
    {
        $canonicalId = (int) $canonical->id;
        $duplicateId = (int) $duplicate->id;
        $updates = [
            'updated_at' => now(),
        ];

        $firstInquiry = $this->earliest($canonical->first_inquiry_at ?? null, $duplicate->first_inquiry_at ?? null, $canonical->created_at ?? null, $duplicate->created_at ?? null);
        if ($firstInquiry) {
            $updates['first_inquiry_at'] = $firstInquiry;
        }
        $leadReceived = $this->earliest($canonical->lead_received_at ?? null, $duplicate->lead_received_at ?? null);
        if ($leadReceived) {
            $this->addIfColumn($updates, 'lead_received_at', $leadReceived);
        }
        $latestAt = $this->latest($canonical->last_message_at ?? null, $duplicate->last_message_at ?? null, $canonical->updated_at ?? null, $duplicate->updated_at ?? null);
        if ($latestAt) {
            $updates['last_message_at'] = $latestAt;
        }

        foreach (['assigned_agent_id', 'handled_by', 'customer_id', 'booking_id', 'whatsapp_conversation_id'] as $field) {
            if (blank($canonical->{$field} ?? null) && filled($duplicate->{$field} ?? null)) {
                $updates[$field] = $duplicate->{$field};
            }
        }
        foreach (['latest_message', 'interest', 'destination', 'owner', 'stage', 'inquiry_status', 'follow_up_status'] as $field) {
            if (blank($canonical->{$field} ?? null) && filled($duplicate->{$field} ?? null)) {
                $updates[$field] = $duplicate->{$field};
            }
        }

        $badges = $this->sourceBadges($canonical, $duplicate);
        $this->addIfColumn($updates, 'source_badges', json_encode($badges, JSON_UNESCAPED_SLASHES));
        if (filled($duplicate->notes ?? null)) {
            $updates['notes'] = trim((string) ($canonical->notes ?? '')."\n\nMerged lead #{$duplicateId}: ".(string) $duplicate->notes);
        }

        DB::table('crm_leads')->where('id', $canonicalId)->update($updates);
        if (Schema::hasTable('whatsapp_conversations')) {
            DB::table('whatsapp_conversations')->where('lead_id', $duplicateId)->update(['lead_id' => $canonicalId, 'updated_at' => now()]);
            $phone = $this->leadPhone($canonical) ?: $this->leadPhone($duplicate);
            if ($phone !== '') {
                DB::table('whatsapp_conversations')
                    ->whereRaw("REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(LOWER(phone), 'p:', ''), '+', ''), ' ', ''), '-', ''), '(', ''), ')', '') = ?", [$phone])
                    ->where(function ($query) use ($canonicalId, $duplicateId): void {
                        $query->whereNull('lead_id')->orWhere('lead_id', $duplicateId);
                    })
                    ->update(['lead_id' => $canonicalId, 'updated_at' => now()]);
            }
        }

        $duplicateUpdates = [
            'inquiry_status' => 'duplicate',
            'stage' => 'draft',
            'updated_at' => now(),
        ];
        $this->addIfColumn($duplicateUpdates, 'merged_into_lead_id', $canonicalId);
        $this->addIfColumn($duplicateUpdates, 'merged_at', now());
        $this->addIfColumn($duplicateUpdates, 'merge_note', 'Merged into lead #'.$canonicalId.' by phone dedupe.');
        DB::table('crm_leads')->where('id', $duplicateId)->update($duplicateUpdates);
    }

    private function canonical(Collection $group): object
    {
        return $group->sortBy(fn ($lead) => sprintf(
            '%s-%010d',
            $lead->first_inquiry_at ?? $lead->lead_received_at ?? $lead->created_at ?? '9999-12-31 23:59:59',
            (int) $lead->id
        ))->first();
    }

    private function sourceBadges(object ...$leads): array
    {
        $sources = [];
        foreach ($leads as $lead) {
            if (filled($lead->source ?? null)) {
                $sources[] = (string) $lead->source;
            }
            if (filled($lead->source_badges ?? null)) {
                $decoded = json_decode((string) $lead->source_badges, true);
                if (is_array($decoded)) {
                    $sources = array_merge($sources, array_map('strval', $decoded));
                }
            }
        }

        return array_values(array_unique(array_filter($sources)));
    }

    private function leadPhone(object $lead): string
    {
        return $this->normalize((string) ($lead->normalized_phone ?: $lead->phone ?: ''));
    }

    private function earliest(mixed ...$values): ?string
    {
        return collect($values)->filter()->sort()->first();
    }

    private function latest(mixed ...$values): ?string
    {
        return collect($values)->filter()->sortDesc()->first();
    }

    private function addIfColumn(array &$updates, string $column, mixed $value): void
    {
        if (Schema::hasColumn('crm_leads', $column)) {
            $updates[$column] = $value;
        }
    }
}
